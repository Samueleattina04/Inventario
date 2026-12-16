<?php

namespace App\Services;

use App\Models\Area;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Excel export / import of warehouses and their areas.
 *
 * One row per area; the warehouse columns repeat on each of its rows.
 * A warehouse without areas has one row with the area columns empty.
 * Import only creates and updates: nothing missing from the file is deleted.
 */
class WarehouseImportService
{
    public const HEADERS = [
        'Magazzino', 'Codice magazzino', 'Codice Esolver', 'Magazzino attivo',
        'Area', 'Codice area', 'Area attiva',
    ];

    private const WAREHOUSE_LABELS = ['name' => 'Nome', 'mag_code' => 'Codice Esolver', 'active' => 'Attivo'];
    private const AREA_LABELS      = ['name' => 'Nome', 'active' => 'Attiva'];

    // ---------------------------------------------------------------- export

    public function buildSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Magazzini e aree');
        $sheet->fromArray(self::HEADERS, null, 'A1');

        $yn  = fn(bool $v) => $v ? 'SI' : 'NO';
        $row = 2;
        $warehouses = Warehouse::with(['areas' => fn($q) => $q->orderBy('name')])->orderBy('name')->get();

        foreach ($warehouses as $wh) {
            $areas = $wh->areas->isEmpty() ? [null] : $wh->areas;
            foreach ($areas as $area) {
                $values = [
                    $wh->name, $wh->code, $wh->mag_code ?? '', $yn($wh->active),
                    $area?->name ?? '', $area?->code ?? '',
                    $area ? $yn($area->active) : '',
                ];
                foreach ($values as $i => $value) {
                    // As text, so codes like "01" keep their leading zero
                    $sheet->setCellValueExplicit([$i + 1, $row], (string) $value, DataType::TYPE_STRING);
                }
                $row++;
            }
        }

        $last = $row - 1;
        $sheet->getStyle("A2:G" . max($last, 2))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('A1:G1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1A2E4A']],
        ]);
        $sheet->getStyle('E1:G1')->getFill()->getStartColor()->setRGB('0D6EFD');
        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:G{$last}");

        return $spreadsheet;
    }

    // ---------------------------------------------------------------- import: preview

    /**
     * Read the file and compare it with the database.
     * Returns ['changes' => [...], 'errors' => [...], 'warnings' => [...], 'unchanged' => [...], 'missing' => [...]]
     */
    public function preview(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();

        $errors = $warnings = [];
        $fileWarehouses = []; // code => ['data' => [...], 'line' => n]
        $fileAreas      = []; // whCode => [areaCode => ['data' => [...], 'line' => n]]

        $existing = Warehouse::with('areas')->get()->keyBy(fn($w) => strtoupper($w->code));

        // Columns by header name, so files exported before (with "Calcolatore peso") still work
        $columns = array_flip(array_map('mb_strtolower', self::HEADERS));
        if ($rows && strcasecmp(trim((string) ($rows[0][0] ?? '')), 'Magazzino') === 0) {
            $found = [];
            foreach ($rows[0] as $i => $h) {
                $h = mb_strtolower(trim((string) $h));
                if (isset($columns[$h]) && ! isset($found[$h])) {
                    $found[$h] = $i;
                }
            }
            $columns = $found + $columns;
        }
        $cell = fn(array $row, string $header) => trim((string) ($row[$columns[mb_strtolower($header)]] ?? ''));

        foreach ($rows as $index => $row) {
            $line = $index + 1;
            if (implode('', array_map(fn($v) => trim((string) $v), $row)) === '') {
                continue;
            }
            if ($index === 0 && strcasecmp(trim((string) ($row[0] ?? '')), 'Magazzino') === 0) {
                continue; // header
            }

            [$whName, $whCode, $magCode, $whActive, $areaName, $areaCode, $areaActive] =
                array_map(fn($h) => $cell($row, $h), self::HEADERS);
            $whCode   = strtoupper($whCode);
            $areaCode = strtoupper($areaCode);

            // Warehouse: identified by its code; without a code, by its name
            if ($whCode === '' && $whName !== '') {
                $match  = $existing->first(fn($w) => strcasecmp($w->name, $whName) === 0);
                $whCode = $match ? strtoupper($match->code) : '';
            }
            if ($whCode === '') {
                $errors[] = "Riga {$line}: manca il codice magazzino.";
                continue;
            }

            $whData = [
                'name'     => $whName,
                'mag_code' => $magCode,
                'active'   => $this->parseBool($whActive, $line, 'Magazzino attivo', $errors),
            ];
            if (! isset($fileWarehouses[$whCode])) {
                $fileWarehouses[$whCode] = ['data' => $whData, 'line' => $line];
            } else {
                if ($this->conflicts($fileWarehouses[$whCode]['data'], $whData)) {
                    $first = $fileWarehouses[$whCode]['line'];
                    $warnings[] = "Riga {$line}: i dati del magazzino {$whCode} sono diversi da quelli della riga {$first}. Uso quelli della riga {$first}.";
                }
                // Cells left empty on the first row are taken from the later rows
                foreach ($whData as $k => $v) {
                    $current = $fileWarehouses[$whCode]['data'][$k];
                    if (($current === '' || $current === null) && $v !== '' && $v !== null) {
                        $fileWarehouses[$whCode]['data'][$k] = $v;
                    }
                }
            }

            if ($areaName === '' && $areaCode === '' && $areaActive === '') {
                continue; // warehouse without areas
            }

            // Area: identified by warehouse + area code; without a code, by its name in that warehouse
            if ($areaCode === '' && $areaName !== '' && $existing->has($whCode)) {
                $match    = $existing[$whCode]->areas->first(fn($a) => strcasecmp($a->name, $areaName) === 0);
                $areaCode = $match ? strtoupper($match->code) : '';
            }
            if ($areaCode === '') {
                $errors[] = "Riga {$line}: manca il codice dell'area \"{$areaName}\".";
                continue;
            }

            $areaData = [
                'name'                  => $areaName,
                'active'                => $this->parseBool($areaActive, $line, 'Area attiva', $errors),
            ];
            if (isset($fileAreas[$whCode][$areaCode])) {
                $first = $fileAreas[$whCode][$areaCode]['line'];
                $warnings[] = "Riga {$line}: l'area {$areaCode} del magazzino {$whCode} è già alla riga {$first}. Uso quella della riga {$first}.";
                continue;
            }
            $fileAreas[$whCode][$areaCode] = ['data' => $areaData, 'line' => $line];
        }

        $changes   = [];
        $unchanged = ['warehouses' => 0, 'areas' => 0];

        foreach ($fileWarehouses as $code => $entry) {
            $data  = $entry['data'];
            $whId  = 'w:' . $code;
            $model = $existing->get($code);

            if (! $model) {
                if ($data['name'] === '') {
                    $errors[] = "Riga {$entry['line']}: il nuovo magazzino {$code} non ha un nome.";
                    unset($fileAreas[$code]);
                    continue;
                }
                $changes[] = [
                    'id' => $whId, 'type' => 'create_warehouse', 'code' => $code, 'line' => $entry['line'],
                    'warehouse' => $data['name'],
                    'before' => null,
                    'after'  => [
                        'name' => $data['name'], 'mag_code' => $data['mag_code'] ?: null, 'active' => $data['active'] ?? true,
                    ],
                ];
            } else {
                // Empty cells leave the current value as it is
                $before = ['name' => $model->name, 'mag_code' => $model->mag_code, 'active' => (bool) $model->active];
                $after  = [
                    'name'     => $data['name'] !== '' ? $data['name'] : $model->name,
                    'mag_code' => $data['mag_code'] !== '' ? $data['mag_code'] : $model->mag_code,
                    'active'   => $data['active'] ?? (bool) $model->active,
                ];
                if ($diff = $this->diff($before, $after, self::WAREHOUSE_LABELS)) {
                    $changes[] = [
                        'id' => $whId, 'type' => 'update_warehouse', 'code' => $code, 'line' => $entry['line'],
                        'warehouse' => $model->name, 'before' => $before, 'after' => $after, 'fields' => $diff,
                    ];
                } else {
                    $unchanged['warehouses']++;
                }
            }

            $existingAreas = $model ? $model->areas->keyBy(fn($a) => strtoupper($a->code)) : collect();
            foreach ($fileAreas[$code] ?? [] as $areaCode => $areaEntry) {
                $data = $areaEntry['data'];
                $area = $existingAreas->get($areaCode);
                $base = [
                    'id' => 'a:' . $code . ':' . $areaCode, 'code' => $areaCode, 'warehouse_code' => $code,
                    'warehouse' => $model?->name ?? $fileWarehouses[$code]['data']['name'], 'line' => $areaEntry['line'],
                    'parent' => $model ? null : $whId,
                ];

                if (! $area) {
                    if ($data['name'] === '') {
                        $errors[] = "Riga {$areaEntry['line']}: la nuova area {$areaCode} non ha un nome.";
                        continue;
                    }
                    $changes[] = $base + [
                        'type' => 'create_area', 'before' => null,
                        'after' => [
                            'name' => $data['name'],
                            'active' => $data['active'] ?? true,
                        ],
                    ];
                } else {
                    $before = ['name' => $area->name, 'active' => (bool) $area->active];
                    $after  = [
                        'name' => $data['name'] !== '' ? $data['name'] : $area->name,
                        'active' => $data['active'] ?? $before['active'],
                    ];
                    if ($diff = $this->diff($before, $after, self::AREA_LABELS)) {
                        $changes[] = $base + ['type' => 'update_area', 'before' => $before, 'after' => $after, 'fields' => $diff];
                    } else {
                        $unchanged['areas']++;
                    }
                }
            }
        }

        // In the database but not in the file: left as they are
        $missing = [];
        foreach ($existing as $code => $wh) {
            if (! isset($fileWarehouses[$code])) {
                $missing[] = "Magazzino {$wh->name} ({$wh->code})";
                continue;
            }
            foreach ($wh->areas as $area) {
                if (! isset($fileAreas[$code][strtoupper($area->code)])) {
                    $missing[] = "Area {$area->name} ({$area->code}) di {$wh->name}";
                }
            }
        }

        return compact('changes', 'errors', 'warnings', 'unchanged', 'missing');
    }

    // ---------------------------------------------------------------- import: apply

    /**
     * Apply the selected changes of a preview. Returns counts per change type.
     * An area of a new warehouse is skipped when that warehouse is not selected.
     */
    public function apply(array $changes, array $selectedIds): array
    {
        $selected = array_flip($selectedIds);
        $done     = ['create_warehouse' => 0, 'update_warehouse' => 0, 'create_area' => 0, 'update_area' => 0, 'skipped' => 0];

        DB::transaction(function () use ($changes, $selected, &$done) {
            // Warehouses first, so new areas find their warehouse
            $ordered = array_merge(
                array_filter($changes, fn($c) => str_ends_with($c['type'], 'warehouse')),
                array_filter($changes, fn($c) => str_ends_with($c['type'], 'area')),
            );

            foreach ($ordered as $change) {
                if (! isset($selected[$change['id']])) {
                    continue;
                }
                if (! empty($change['parent']) && ! isset($selected[$change['parent']])) {
                    $done['skipped']++;
                    continue;
                }

                switch ($change['type']) {
                    case 'create_warehouse':
                    case 'update_warehouse':
                        Warehouse::updateOrCreate(['code' => $change['code']], $change['after']);
                        break;

                    case 'create_area':
                    case 'update_area':
                        $warehouse = Warehouse::where('code', $change['warehouse_code'])->first();
                        if (! $warehouse) {
                            $done['skipped']++;
                            continue 2;
                        }
                        Area::updateOrCreate(
                            ['warehouse_id' => $warehouse->id, 'code' => $change['code']],
                            $change['after']
                        );
                        break;
                }
                $done[$change['type']]++;
            }
        });

        return $done;
    }

    // ---------------------------------------------------------------- helpers

    /** SI/NO cell → bool; empty → null (default / unchanged) */
    private function parseBool(string $value, int $line, string $column, array &$errors): ?bool
    {
        $v = mb_strtoupper(trim($value));
        if ($v === '') {
            return null;
        }
        if (in_array($v, ['SI', 'SÌ', 'S', 'YES', 'Y', 'X', '1', 'VERO', 'TRUE'], true)) {
            return true;
        }
        if (in_array($v, ['NO', 'N', '0', 'FALSO', 'FALSE'], true)) {
            return false;
        }
        $errors[] = "Riga {$line}: valore \"{$value}\" non valido in \"{$column}\" (usa SI o NO). Il valore non viene cambiato.";
        return null;
    }

    private function conflicts(array $a, array $b): bool
    {
        foreach ($a as $k => $v) {
            if ($v !== '' && $v !== null && $b[$k] !== '' && $b[$k] !== null && $v !== $b[$k]) {
                return true;
            }
        }
        return false;
    }

    /** Changed fields as label => [before, after] */
    private function diff(array $before, array $after, array $labels): array
    {
        $out = [];
        foreach ($labels as $key => $label) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                $out[$key] = $label;
            }
        }
        return $out;
    }
}
