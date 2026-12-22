<?php

namespace App\Services;

use App\Models\Area;
use App\Models\Position;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Excel export / import of warehouses, their areas and the positions (shelves, rows…) of each area.
 *
 * One row per position; the warehouse and area columns repeat on each of its rows.
 * An area without positions has one row with the position columns empty,
 * a warehouse without areas one row with the area columns empty.
 * Areas and positions without a code are matched by name; new ones get an automatic code.
 * Import only creates and updates: nothing missing from the file is deleted.
 */
class WarehouseImportService
{
    public const HEADERS = [
        'Magazzino', 'Codice magazzino', 'Codice Esolver', 'Magazzino attivo',
        'Area', 'Codice area', 'Area attiva',
        'Postazione', 'Codice postazione', 'Postazione attiva', 'Lati postazione', 'Lati area',
    ];

    private const WAREHOUSE_LABELS = ['name' => 'Nome', 'mag_code' => 'Codice Esolver', 'active' => 'Attivo'];
    private const AREA_LABELS      = ['name' => 'Nome', 'active' => 'Attiva', 'sides' => 'Lati'];
    private const POSITION_LABELS  = ['name' => 'Nome', 'active' => 'Attiva', 'sides' => 'Lati'];

    // ---------------------------------------------------------------- export

    public function buildSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setCreator('Samuele Attinà')->setCompany('Inventario — creata e sviluppata da Samuele Attinà');
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Magazzini aree postazioni');
        $sheet->fromArray(self::HEADERS, null, 'A1');

        $yn  = fn(bool $v) => $v ? 'SI' : 'NO';
        $row = 2;
        $warehouses = Warehouse::with([
            'areas' => fn($q) => $q->orderBy('name'),
            'areas.positions' => fn($q) => $q->orderBy('name'),
        ])->orderBy('name')->get();

        foreach ($warehouses as $wh) {
            $areas = $wh->areas->isEmpty() ? [null] : $wh->areas;
            foreach ($areas as $area) {
                $positions = ($area && $area->positions->isNotEmpty()) ? $area->positions : [null];
                foreach ($positions as $position) {
                    $values = [
                        $wh->name, $wh->code, $wh->mag_code ?? '', $yn($wh->active),
                        $area?->name ?? '', $area?->code ?? '', $area ? $yn($area->active) : '',
                        $position?->name ?? '', $position?->code ?? '', $position ? $yn($position->active) : '',
                        $position?->sides ?? '', $area?->sides ?? '',
                    ];
                    foreach ($values as $i => $value) {
                        // As text, so codes like "01" keep their leading zero
                        $sheet->setCellValueExplicit([$i + 1, $row], (string) $value, DataType::TYPE_STRING);
                    }
                    $row++;
                }
            }
        }

        $last = $row - 1;
        $sheet->getStyle("A2:L" . max($last, 2))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('A1:L1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1A2E4A']],
        ]);
        $sheet->getStyle('E1:G1')->getFill()->getStartColor()->setRGB('0D6EFD');
        $sheet->getStyle('H1:K1')->getFill()->getStartColor()->setRGB('198754');
        $sheet->getStyle('L1')->getFill()->getStartColor()->setRGB('0D6EFD');
        foreach (range('A', 'L') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:L{$last}");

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
        $fileWarehouses = []; // whCode => ['data' => [...], 'line' => n]
        $fileAreas      = []; // whCode => [areaKey => ['code' => ?, 'data' => [...], 'line' => n]]
        $filePositions  = []; // whCode => [areaKey => [posKey => ['code' => ?, 'data' => [...], 'line' => n]]]

        $existing = Warehouse::with('areas.positions')->get()->keyBy(fn($w) => strtoupper($w->code));

        // Columns by header name, so older files (without positions, or with "Calcolatore peso") still work
        $columns = array_flip(array_map('mb_strtolower', self::HEADERS));
        if ($rows && strcasecmp(trim((string) ($rows[0][0] ?? '')), 'Magazzino') === 0) {
            $found = [];
            foreach ($rows[0] as $i => $h) {
                $h = mb_strtolower(trim((string) $h));
                if (isset($columns[$h]) && ! isset($found[$h])) {
                    $found[$h] = $i;
                }
            }
            // Headers missing from the file point to no column
            $columns = $found + array_map(fn() => -1, $columns);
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

            [$whName, $whCode, $magCode, $whActive, $areaName, $areaCode, $areaActive, $posName, $posCode, $posActive, $posSides, $areaSides] =
                array_map(fn($h) => $cell($row, $h), self::HEADERS);
            $whCode   = strtoupper($whCode);
            $areaCode = strtoupper($areaCode);
            $posCode  = strtoupper($posCode);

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
                $this->merge($fileWarehouses[$whCode], $whData, $line, $warnings, "del magazzino {$whCode}");
            }

            $hasPosition = $posName !== '' || $posCode !== '' || $posActive !== '';
            if ($areaName === '' && $areaCode === '' && $areaActive === '') {
                if ($hasPosition) {
                    $errors[] = "Riga {$line}: la postazione \"{$posName}\" non ha un'area.";
                }
                continue; // warehouse without areas
            }

            // Area: by code; without a code, by name (in the database, then earlier in the file)
            $whModel = $existing->get($whCode);
            $areaModel = null;
            if ($areaCode !== '') {
                $areaModel = $whModel?->areas->first(fn($a) => strtoupper($a->code) === $areaCode);
                $areaKey = 'C:' . $areaCode;
            } elseif ($areaName !== '') {
                $areaModel = $whModel?->areas->first(fn($a) => strcasecmp($a->name, $areaName) === 0);
                $areaKey = $areaModel ? 'C:' . strtoupper($areaModel->code) : 'N:' . mb_strtolower($areaName);
                $areaCode = $areaModel ? strtoupper($areaModel->code) : '';
            } else {
                $errors[] = "Riga {$line}: l'area ha il codice e il nome vuoti.";
                continue;
            }
            // The same area may appear once with its code and once by name only
            if (str_starts_with($areaKey, 'C:') && $areaName !== '' && isset($fileAreas[$whCode]['N:' . mb_strtolower($areaName)])) {
                $areaKey = 'N:' . mb_strtolower($areaName);
            }

            $areaData = [
                'name'   => $areaName,
                'active' => $this->parseBool($areaActive, $line, 'Area attiva', $errors),
                'sides'  => $this->parseSides($areaSides, $line, $errors, 'Lati area'),
            ];
            if (! isset($fileAreas[$whCode][$areaKey])) {
                $fileAreas[$whCode][$areaKey] = ['code' => $areaCode ?: null, 'model' => $areaModel?->id, 'data' => $areaData, 'line' => $line];
            } else {
                $this->merge($fileAreas[$whCode][$areaKey], $areaData, $line, $warnings, "dell'area " . ($areaCode ?: $areaName));
            }

            if (! $hasPosition) {
                continue; // area without positions
            }

            // Position: by code; without a code, by name inside its area
            $posModel = null;
            $areaPositions = $areaModel?->positions ?? collect();
            if ($posCode !== '') {
                $posModel = $areaPositions->first(fn($p) => strtoupper($p->code) === $posCode);
                $posKey = 'C:' . $posCode;
            } elseif ($posName !== '') {
                $posModel = $areaPositions->first(fn($p) => strcasecmp($p->name, $posName) === 0);
                $posKey = $posModel ? 'C:' . strtoupper($posModel->code) : 'N:' . mb_strtolower($posName);
                $posCode = $posModel ? strtoupper($posModel->code) : '';
            } else {
                $errors[] = "Riga {$line}: la postazione ha il codice e il nome vuoti.";
                continue;
            }
            if (isset($filePositions[$whCode][$areaKey][$posKey])) {
                $first = $filePositions[$whCode][$areaKey][$posKey]['line'];
                $warnings[] = "Riga {$line}: la postazione \"" . ($posName ?: $posCode) . "\" è già alla riga {$first}. Uso quella della riga {$first}.";
                continue;
            }
            $filePositions[$whCode][$areaKey][$posKey] = [
                'code'  => $posCode ?: null,
                'model' => $posModel?->id,
                'data'  => ['name' => $posName, 'active' => $this->parseBool($posActive, $line, 'Postazione attiva', $errors),
                            'sides' => $this->parseSides($posSides, $line, $errors, 'Lati postazione')],
                'line'  => $line,
            ];
        }

        $changes   = [];
        $unchanged = ['warehouses' => 0, 'areas' => 0, 'positions' => 0];

        foreach ($fileWarehouses as $code => $entry) {
            $data  = $entry['data'];
            $whId  = 'w:' . $code;
            $model = $existing->get($code);
            $whName = $model?->name ?? $data['name'];

            if (! $model) {
                if ($data['name'] === '') {
                    $errors[] = "Riga {$entry['line']}: il nuovo magazzino {$code} non ha un nome.";
                    continue;
                }
                $changes[] = [
                    'id' => $whId, 'type' => 'create_warehouse', 'code' => $code, 'line' => $entry['line'],
                    'warehouse' => $data['name'], 'before' => null,
                    'after' => ['name' => $data['name'], 'mag_code' => $data['mag_code'] ?: null, 'active' => $data['active'] ?? true],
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

            // Automatic codes for new areas: <warehouse code>-01, -02, … after the highest one in use
            $usedAreaCodes = array_merge(
                $model ? $model->areas->map(fn($a) => strtoupper($a->code))->all() : [],
                array_filter(array_column($fileAreas[$code] ?? [], 'code'))
            );
            $newAreas = count(array_filter($fileAreas[$code] ?? [], fn($a) => ! $a['code']));
            $nextArea = $this->codeGenerator($code . '-', $usedAreaCodes, $newAreas, 2);

            foreach ($fileAreas[$code] ?? [] as $areaKey => $areaEntry) {
                $data = $areaEntry['data'];
                $area = $areaEntry['model'] ? $model->areas->firstWhere('id', $areaEntry['model']) : null;
                if (! $area && $areaEntry['code'] && $model) {
                    $area = $model->areas->first(fn($a) => strtoupper($a->code) === $areaEntry['code']);
                }
                $areaCode = $area ? strtoupper($area->code) : ($areaEntry['code'] ?: $nextArea());
                $areaId   = 'a:' . $code . ':' . $areaCode;
                $base = [
                    'id' => $areaId, 'code' => $areaCode, 'warehouse_code' => $code, 'warehouse' => $whName,
                    'line' => $areaEntry['line'], 'parent' => $model ? null : $whId,
                ];

                if (! $area) {
                    if ($data['name'] === '') {
                        $errors[] = "Riga {$areaEntry['line']}: la nuova area {$areaCode} non ha un nome.";
                        continue;
                    }
                    $after = ['name' => $data['name'], 'active' => $data['active'] ?? true];
                    if ($data['sides'] !== null && $data['sides'] !== '') {
                        $after['sides'] = $data['sides'];
                    }
                    $changes[] = $base + ['type' => 'create_area', 'before' => null, 'after' => $after];
                } else {
                    $before = ['name' => $area->name, 'active' => (bool) $area->active, 'sides' => $area->sides ?: null];
                    $after  = ['name' => $data['name'] !== '' ? $data['name'] : $area->name, 'active' => $data['active'] ?? $before['active'],
                               // Empty cell: sides unchanged; "NO": sides removed
                               'sides' => $data['sides'] === null ? $before['sides'] : ($data['sides'] ?: null)];
                    if ($diff = $this->diff($before, $after, self::AREA_LABELS)) {
                        $changes[] = $base + ['type' => 'update_area', 'before' => $before, 'after' => $after, 'fields' => $diff];
                    } else {
                        $unchanged['areas']++;
                    }
                }
                $areaName = $area?->name ?? $data['name'];

                // Automatic codes for new positions: 001, 002, … after the highest one in the area
                $positions = $filePositions[$code][$areaKey] ?? [];
                $usedPosCodes = array_merge(
                    $area ? $area->positions->map(fn($p) => strtoupper($p->code))->all() : [],
                    array_filter(array_column($positions, 'code'))
                );
                $nextPos = $this->codeGenerator('', $usedPosCodes, count(array_filter($positions, fn($p) => ! $p['code'])), 3);

                foreach ($positions as $posEntry) {
                    $pdata = $posEntry['data'];
                    $pos = $area ? ($posEntry['model']
                        ? $area->positions->firstWhere('id', $posEntry['model'])
                        : ($posEntry['code'] ? $area->positions->first(fn($p) => strtoupper($p->code) === $posEntry['code']) : null)) : null;
                    $posCode = $pos ? strtoupper($pos->code) : ($posEntry['code'] ?: $nextPos());
                    $pbase = [
                        'id' => 'p:' . $code . ':' . $areaCode . ':' . $posCode, 'code' => $posCode,
                        'warehouse_code' => $code, 'warehouse' => $whName, 'area_code' => $areaCode, 'area' => $areaName,
                        'line' => $posEntry['line'], 'parent' => $area ? null : $areaId,
                    ];
                    if (! $pos) {
                        if ($pdata['name'] === '') {
                            $errors[] = "Riga {$posEntry['line']}: la nuova postazione {$posCode} non ha un nome.";
                            continue;
                        }
                        $after = ['name' => $pdata['name'], 'active' => $pdata['active'] ?? true];
                        if ($pdata['sides'] !== null && $pdata['sides'] !== '') {
                            $after['sides'] = $pdata['sides'];
                        }
                        $changes[] = $pbase + ['type' => 'create_position', 'before' => null, 'after' => $after];
                    } else {
                        $before = ['name' => $pos->name, 'active' => (bool) $pos->active, 'sides' => $pos->sides ?: null];
                        $after  = ['name' => $pdata['name'] !== '' ? $pdata['name'] : $pos->name, 'active' => $pdata['active'] ?? $before['active'],
                                   // Empty cell: sides unchanged; "NO": sides removed
                                   'sides' => $pdata['sides'] === null ? $before['sides'] : ($pdata['sides'] ?: null)];
                        if ($diff = $this->diff($before, $after, self::POSITION_LABELS)) {
                            $changes[] = $pbase + ['type' => 'update_position', 'before' => $before, 'after' => $after, 'fields' => $diff];
                        } else {
                            $unchanged['positions']++;
                        }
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
            $inFile = collect($fileAreas[$code] ?? []);
            foreach ($wh->areas as $area) {
                $entryKey = $inFile->search(fn($e) => $e['model'] === $area->id || $e['code'] === strtoupper($area->code));
                if ($entryKey === false) {
                    $missing[] = "Area {$area->name} ({$area->code}) di {$wh->name}";
                    continue;
                }
                $filePos = collect($filePositions[$code][$entryKey] ?? []);
                if ($filePos->isEmpty()) {
                    continue; // area row without positions: its positions are left alone
                }
                foreach ($area->positions as $pos) {
                    if (! $filePos->contains(fn($e) => $e['model'] === $pos->id || $e['code'] === strtoupper($pos->code))) {
                        $missing[] = "Postazione {$pos->name} ({$pos->code}) di {$area->name}";
                    }
                }
            }
        }

        return compact('changes', 'errors', 'warnings', 'unchanged', 'missing');
    }

    // ---------------------------------------------------------------- import: apply

    /**
     * Apply the selected changes of a preview. Returns counts per change type.
     * A change whose new parent (warehouse or area) is not selected is skipped.
     */
    public function apply(array $changes, array $selectedIds): array
    {
        $selected = array_flip($selectedIds);
        $done = ['create_warehouse' => 0, 'update_warehouse' => 0, 'create_area' => 0, 'update_area' => 0,
                 'create_position' => 0, 'update_position' => 0, 'skipped' => 0];
        $applied = [];

        DB::transaction(function () use ($changes, $selected, &$done, &$applied) {
            // Warehouses first, then areas, then positions, so each finds its parent
            $level = fn($c) => str_ends_with($c['type'], 'warehouse') ? 0 : (str_ends_with($c['type'], 'area') ? 1 : 2);
            usort($changes, fn($a, $b) => $level($a) <=> $level($b));

            foreach ($changes as $change) {
                if (! isset($selected[$change['id']])) {
                    continue;
                }
                if (! empty($change['parent']) && ! isset($applied[$change['parent']])) {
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
                        Area::updateOrCreate(['warehouse_id' => $warehouse->id, 'code' => $change['code']], $change['after']);
                        break;

                    case 'create_position':
                    case 'update_position':
                        $area = Area::where('code', $change['area_code'])
                            ->whereHas('warehouse', fn($q) => $q->where('code', $change['warehouse_code']))
                            ->first();
                        if (! $area) {
                            $done['skipped']++;
                            continue 2;
                        }
                        Position::updateOrCreate(['area_id' => $area->id, 'code' => $change['code']], $change['after']);
                        break;
                }
                $applied[$change['id']] = true;
                $done[$change['type']]++;
            }
        });

        return $done;
    }

    // ---------------------------------------------------------------- helpers

    /** Later rows of the same warehouse/area: warn about different values, fill cells left empty before */
    private function merge(array &$entry, array $data, int $line, array &$warnings, string $what): void
    {
        if ($this->conflicts($entry['data'], $data)) {
            $warnings[] = "Riga {$line}: i dati {$what} sono diversi da quelli della riga {$entry['line']}. Uso quelli della riga {$entry['line']}.";
        }
        foreach ($data as $k => $v) {
            $current = $entry['data'][$k];
            if (($current === '' || $current === null) && $v !== '' && $v !== null) {
                $entry['data'][$k] = $v;
            }
        }
    }

    /**
     * Returns a function giving the next free code "<prefix><n>" after the highest number in use,
     * zero-padded to at least $minDigits (more when the numbers need it).
     */
    private function codeGenerator(string $prefix, array $used, int $needed, int $minDigits): \Closure
    {
        $used = array_flip($used);
        $max = 0;
        foreach (array_keys($used) as $c) {
            $c = (string) $c;
            if ($prefix === '' || str_starts_with($c, $prefix)) {
                $rest = substr($c, strlen($prefix));
                if ($rest !== '' && ctype_digit($rest)) {
                    $max = max($max, (int) $rest);
                }
            }
        }
        $digits = max($minDigits, strlen((string) ($max + $needed)));
        $n = $max;
        return function () use ($prefix, &$used, &$n, $digits) {
            do {
                $code = $prefix . str_pad((string) ++$n, $digits, '0', STR_PAD_LEFT);
            } while (isset($used[$code]));
            $used[$code] = true;
            return $code;
        };
    }

    /** "SX,CN,DX" cell → normalized sides; empty → null (unchanged); "NO" → '' (no sides) */
    private function parseSides(string $value, int $line, array &$errors, string $column): ?string
    {
        $v = trim($value);
        if ($v === '') {
            return null;
        }
        if (in_array(mb_strtoupper($v), ['NO', 'N', '-', 'NESSUNO'], true)) {
            return '';
        }
        if ($bad = Position::invalidSides($v)) {
            $errors[] = "Riga {$line}: lato \"" . implode(', ', $bad) . "\" non valido in \"{$column}\" (usa SX, CN, DX).";
        }
        // Only invalid values: leave the sides as they are
        return Position::normalizeSides($v) ?? ($bad ? null : '');
    }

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
