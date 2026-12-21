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
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $rows = null;
        $map  = null;
        // The lot table is not always the active sheet (the file also has a "Riepilogo" sheet)
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetRows = $sheet->toArray(null, true, false, false);
            foreach (array_slice($sheetRows, 0, 5, true) as $i => $row) {
                $found = $this->mapHeader($row);
                if (isset($found['lot'])) {
                    $map  = $found;
                    $rows = array_slice($sheetRows, $i + 1);
                    break 2;
                }
            }
        }
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if ($rows === null) {
            throw new RuntimeException('Nel file non è stata trovata la colonna "Lotto".');
        }

        $lots = [];
        foreach ($rows as $row) {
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
        }

        return $lots;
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
        uksort($counts, function ($a, $b) {
            $ia = array_search($a, self::SAFETY_ORDER, true);
            $ib = array_search($b, self::SAFETY_ORDER, true);
            return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib) ?: strcmp($a, $b);
        });
        return $counts;
    }
}
