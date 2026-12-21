<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryRecord;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Quality check: compares the lots of a quality Excel file (e.g. "Safety per Unit",
 * one row per logistic unit, column "Lotto") with the lots recorded in an inventory.
 *
 * A record matches a file lot when its Esolver lot or its OMNI lot equals it
 * (case and spaces ignored). Hidden records and records without a lot are left out.
 */
class QualityLotCheckService
{
    /** Header (lowercase) => field. Only "Lotto" is required. */
    private const COLUMNS = [
        'lotto'              => 'lot',
        'unità logistica'    => 'unit',
        'unita logistica'    => 'unit',
        'safety'             => 'safety',
        'giudizio'           => 'judgement',
        'articolo'           => 'article',
        'descrizione'        => 'description',
        'magazzino'          => 'mag',
        'saldomag lotto kg'  => 'kg',
    ];

    /** Columns shown first in the detail of each logistic unit (lowercase header), in this order */
    public const DETAIL_FIRST = [
        'unità logistica', 'unita logistica', 'safety', 'esito', 'motivo sintetico', 'motivo safety (valori e fonti)',
        'giudizio', 'nota giudizio', 'extra/normal',
    ];

    /** Worst first */
    public const SAFETY_ORDER = ['Bloccata', 'Sospetta', 'Da analizzare', 'Conforme'];

    public static function normalizeLot(mixed $value): string
    {
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $value)));
    }

    /**
     * Reads the file and groups its rows by lot.
     *
     * @return array<string, array> normalized lot => lot info
     * @throws RuntimeException when no sheet has a "Lotto" column
     */
    public function readFile(string $path): array
    {
        return $this->readWithDetails($path)['lots'];
    }

    /**
     * Like readFile, and each lot also gets 'details': one entry per logistic unit (row of the file)
     * with every non-empty column, as shown in Excel.
     *
     * @return array{lots: array<string, array>, sheet: string, headers: string[]}
     */
    public function readWithDetails(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $rows = null;
        $map  = null;
        $shown = [];
        $headers = [];
        $sheetName = '';
        // The lot table is not always the active sheet (the file also has a "Riepilogo" sheet)
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetRows = $sheet->toArray(null, true, false, false);
            foreach (array_slice($sheetRows, 0, 5, true) as $i => $row) {
                $found = $this->mapHeader($row);
                if (isset($found['lot'])) {
                    $map  = $found;
                    $rows = array_slice($sheetRows, $i + 1);
                    $headers = array_map(fn ($h) => trim(preg_replace('/\s+/u', ' ', (string) $h)), $row);
                    // The same rows as Excel shows them (dates, decimals), for the details
                    $shown = array_slice($sheet->toArray(null, true, true, false), $i + 1);
                    $sheetName = $sheet->getTitle();
                    break 2;
                }
            }
        }
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if ($rows === null) {
            throw new RuntimeException('Nel file non è stata trovata la colonna "Lotto".');
        }

        // Detail columns: the known ones first, then the others as they are in the file
        $order = [];
        foreach (self::DETAIL_FIRST as $name) {
            foreach ($headers as $i => $h) {
                if ($h !== '' && mb_strtolower($h) === $name && ! in_array($i, $order, true)) {
                    $order[] = $i;
                }
            }
        }
        foreach ($headers as $i => $h) {
            if ($h !== '' && $i !== $map['lot'] && ! in_array($i, $order, true)) {
                $order[] = $i;
            }
        }

        $lots = [];
        foreach ($rows as $index => $row) {
            $get = fn (string $field) => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';

            $key = self::normalizeLot($row[$map['lot']] ?? '');
            if ($key === '') {
                continue;
            }

            $lot = $lots[$key] ??= [
                'lot'         => $get('lot'),
                'units'       => 0,
                'articles'    => [],
                'description' => '',
                'mags'        => [],
                'safety'      => [],
                'judgements'  => [],
                'kg'          => null,
                'details'     => [],
            ];

            $fields = [];
            foreach ($order as $i) {
                $value = trim((string) ($shown[$index][$i] ?? $row[$i] ?? ''));
                if ($value !== '') {
                    $fields[$headers[$i]] = $value;
                }
            }
            $lot['details'][] = [
                'unit'      => $get('unit'),
                'safety'    => $get('safety'),
                'judgement' => $get('judgement'),
                'fields'    => $fields,
            ];

            $lot['units']++;
            if (($a = $get('article')) !== '')   $lot['articles'][$a] = true;
            if ($lot['description'] === '')       $lot['description'] = $get('description');
            foreach (preg_split('/\s*,\s*/', $get('mag'), -1, PREG_SPLIT_NO_EMPTY) as $m) {
                $lot['mags'][$m] = true;
            }
            if (($s = $get('safety')) !== '')    $lot['safety'][$s] = ($lot['safety'][$s] ?? 0) + 1;
            if (($g = $get('judgement')) !== '') $lot['judgements'][$g] = true;
            $kg = isset($map['kg']) ? ($row[$map['kg']] ?? null) : null;
            if (is_numeric($kg)) {
                // Stock of the whole lot, repeated on every unit row
                $lot['kg'] = max((float) $lot['kg'], (float) $kg);
            }

            $lots[$key] = $lot;
        }

        foreach ($lots as &$lot) {
            $lot['articles']   = array_keys($lot['articles']);
            $lot['mags']       = array_keys($lot['mags']);
            $lot['judgements'] = array_keys($lot['judgements']);
            $lot['safety']     = $this->sortSafety($lot['safety']);
            $lot['worst']      = array_key_first($lot['safety']);
            // Worst units first
            usort($lot['details'], fn ($a, $b) => self::safetyRank($a['safety']) <=> self::safetyRank($b['safety']));
        }
        unset($lot);

        return ['lots' => $lots, 'sheet' => $sheetName, 'headers' => array_values(array_filter($headers))];
    }

    /** 0 = worst. Accepts names ("Bloccata") and codes ("4", "4 - Bloccata"). */
    public static function safetyRank(?string $value): int
    {
        $v = mb_strtolower(trim((string) $value));
        return match (true) {
            $v === ''                                           => 9,
            str_contains($v, 'blocc') || preg_match('/^4\b/', $v) === 1 => 0,
            str_contains($v, 'sospett') || preg_match('/^3\b/', $v) === 1 => 1,
            str_contains($v, 'analizz') || preg_match('/^1\b/', $v) === 1 => 2,
            str_contains($v, 'conform') || preg_match('/^2\b/', $v) === 1 => 3,
            default                                             => 4,
        };
    }

    /** Bootstrap badge classes of a safety / judgement value */
    public static function badgeClass(?string $value): string
    {
        return match (self::safetyRank($value)) {
            0       => 'bg-danger',
            1       => 'bg-warning text-dark',
            2       => 'bg-secondary',
            3       => 'bg-success',
            default => 'bg-light text-dark border',
        };
    }

    /**
     * @return array{in_both: array, only_file: array, only_inventory: array}
     */
    public function compare(array $fileLots, Inventory $inventory): array
    {
        $records = InventoryRecord::withoutGlobalScope('inventory')
            ->with(['warehouse:id,name'])
            ->where('inventory_id', $inventory->id)
            ->where('hidden', false)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('lot')->where('lot', '!=', ''))
                                 ->orWhere(fn ($q) => $q->whereNotNull('esolver_lot')->where('esolver_lot', '!=', '')))
            ->get(['id', 'warehouse_id', 'article_code', 'description', 'um', 'lot', 'esolver_lot', 'quantity']);

        $matched  = []; // file lot key => inventory info
        $unmatched = []; // inventory lot key => inventory info

        foreach ($records as $r) {
            $keys = array_values(array_unique(array_filter([
                self::normalizeLot($r->esolver_lot),
                self::normalizeLot($r->lot),
            ])));

            $hits = array_values(array_filter($keys, fn ($k) => isset($fileLots[$k])));
            if ($hits) {
                foreach ($hits as $k) {
                    $matched[$k] = $this->addRecord($matched[$k] ?? null, $r);
                }
            } else {
                $k = $keys[0]; // Esolver lot when present, else OMNI lot
                $unmatched[$k] = $this->addRecord($unmatched[$k] ?? null, $r);
            }
        }

        $inBoth = $onlyFile = [];
        foreach ($fileLots as $k => $lot) {
            if (isset($matched[$k])) {
                $inBoth[] = $lot + ['inventory' => $this->finish($matched[$k])];
            } else {
                $onlyFile[] = $lot;
            }
        }

        $onlyInventory = array_map(fn ($info) => $this->finish($info), array_values($unmatched));

        $byLot = fn ($a, $b) => strnatcasecmp($a['lot'], $b['lot']);
        usort($inBoth, $byLot);
        usort($onlyFile, $byLot);
        usort($onlyInventory, $byLot);

        return ['in_both' => $inBoth, 'only_file' => $onlyFile, 'only_inventory' => $onlyInventory];
    }

    private function addRecord(?array $info, InventoryRecord $r): array
    {
        $info ??= [
            'lot' => $r->esolver_lot ?: $r->lot, 'records' => 0, 'qty' => [],
            'articles' => [], 'description' => '', 'warehouses' => [], 'omni_lots' => [],
        ];
        $info['records']++;
        $um = mb_strtoupper(trim((string) $r->um)) ?: '—';
        $info['qty'][$um] = ($info['qty'][$um] ?? 0) + (float) $r->quantity;
        $info['articles'][$r->article_code] = true;
        if ($info['description'] === '') $info['description'] = (string) $r->description;
        if ($r->warehouse) $info['warehouses'][$r->warehouse->name] = true;
        if ($r->esolver_lot && $r->lot && $r->lot !== $r->esolver_lot) $info['omni_lots'][$r->lot] = true;
        return $info;
    }

    private function finish(array $info): array
    {
        $info['articles']   = array_keys($info['articles']);
        $info['warehouses'] = array_keys($info['warehouses']);
        $info['omni_lots']  = array_keys($info['omni_lots']);
        return $info;
    }

    private function mapHeader(array $row): array
    {
        $map = [];
        foreach ($row as $i => $h) {
            $h = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $h)));
            if (isset(self::COLUMNS[$h]) && ! isset($map[self::COLUMNS[$h]])) {
                $map[self::COLUMNS[$h]] = $i;
            }
        }
        return $map;
    }

    private function sortSafety(array $counts): array
    {
        uksort($counts, fn ($a, $b) => self::safetyRank($a) <=> self::safetyRank($b) ?: strcmp($a, $b));
        return $counts;
    }

    // ---------------------------------------------------------------- last uploaded file

    private function dir(): string
    {
        return storage_path('app/quality');
    }

    /** Read the file and keep it as the current one: the page analyses it until a new one is uploaded */
    public function storeLatest(string $path, string $originalName, string $uploadedBy): array
    {
        $data = $this->readWithDetails($path) + [
            'file_name'   => $originalName,
            'uploaded_at' => now()->toIso8601String(),
            'uploaded_by' => $uploadedBy,
        ];
        if (! $data['lots']) {
            throw new RuntimeException('Il file non contiene lotti.');
        }

        if (! is_dir($this->dir())) {
            mkdir($this->dir(), 0775, true);
        }
        $tmp = $this->dir() . '/latest.json.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        // Windows: rename over an existing file can fail while it is being read
        for ($try = 0; $try < 10 && ! @rename($tmp, $this->dir() . '/latest.json'); $try++) {
            @unlink($this->dir() . '/latest.json');
            usleep(100000);
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'xls' ? 'xls' : 'xlsx';
        foreach (['xlsx', 'xls'] as $old) {
            @unlink($this->dir() . "/latest.$old");
        }
        @copy($path, $this->dir() . "/latest.$ext");

        return $data;
    }

    /** The last uploaded file, already read; null when none was uploaded yet */
    public function latest(): ?array
    {
        $file = $this->dir() . '/latest.json';
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) && ! empty($data['lots']) ? $data : null;
    }

    public function latestOriginalPath(): ?string
    {
        foreach (['xlsx', 'xls'] as $ext) {
            if (is_file($p = $this->dir() . "/latest.$ext")) {
                return $p;
            }
        }
        return null;
    }
}
