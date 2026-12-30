<?php

namespace App\Console\Commands;

use App\Models\InventoryRecord;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Read-only: compares the codes scanned (QR lookups written in storage/logs/laravel*.log)
 * with the saved records, to find scans that never became a record.
 */
class UnsavedScans extends Command
{
    protected $signature = 'inventario:scansioni-senza-registrazione
        {--dal= : Dal giorno (es. 28/12/2026)}
        {--al= : Al giorno compreso (es. 29/12/2026)}
        {--csv= : Salva l\'elenco anche in questo file CSV}';

    protected $description = 'Elenca i lotti scansionati (dal log) per cui non esiste nessuna registrazione, senza modificare niente';

    public function handle(): int
    {
        $from = $this->day($this->option('dal'))?->startOfDay();
        $to   = $this->day($this->option('al') ?: $this->option('dal'))?->endOfDay();
        if (! $from || ! $to) {
            $this->error('Indica --dal (e facoltativo --al), es. --dal=28/12/2026');
            return self::FAILURE;
        }

        // 1. Scans read from the log files
        $scans = [];
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        foreach ($files as $file) {
            $fh = fopen($file, 'r');
            while (($line = fgets($fh)) !== false) {
                if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.INFO: (QR lookup|OmniTrack QR lookup) (\{.*\})/', $line, $m)) {
                    continue;
                }
                $at = Carbon::parse($m[1], config('app.timezone'));
                if ($at->lt($from) || $at->gt($to)) {
                    continue;
                }
                $data = json_decode($m[3], true) ?: [];
                $lot = trim((string) ($m[2] === 'QR lookup' ? ($data['esolver_lot'] ?? '') : ($data['lot'] ?? '')));
                if ($lot === '') {
                    continue;
                }
                $key = mb_strtolower($lot);
                $scans[$key] ??= ['lot' => $lot, 'code' => $data['cod_gestionale'] ?? '', 'first' => $at, 'last' => $at, 'times' => 0, 'users' => []];
                $scans[$key]['times']++;
                $scans[$key]['last'] = $at;
                if (! empty($data['user'])) {
                    $scans[$key]['users'][$data['user']] = true;
                }
            }
            fclose($fh);
        }
        if (! $scans) {
            $this->warn('Nessuna scansione trovata nel log per questi giorni.');
            return self::SUCCESS;
        }

        // 2. Lots saved in any inventory, hidden ones included
        $saved = [];
        InventoryRecord::withoutGlobalScope('inventory')
            ->where('created_at', '>=', $from->copy()->subDays(2))
            ->select(['id', 'lot', 'esolver_lot'])
            ->chunkById(2000, function ($rows) use (&$saved) {
                foreach ($rows as $r) {
                    foreach ([$r->lot, $r->esolver_lot] as $v) {
                        if ($v !== null && trim($v) !== '') {
                            $saved[mb_strtolower(trim($v))] = true;
                        }
                    }
                }
            });

        $missing = collect($scans)->filter(function ($s, $key) use ($saved) {
            if (isset($saved[$key])) {
                return false;
            }
            foreach ($saved as $lot => $_) {   // lot saved with a prefix/suffix
                if (str_contains($lot, $key)) {
                    return false;
                }
            }
            return true;
        })->sortBy('first');

        $this->info('Lotti diversi scansionati: ' . count($scans) . ' — senza nessuna registrazione: ' . $missing->count());
        if ($missing->isNotEmpty()) {
            $this->table(['Prima scansione', 'Ultima', 'Volte', 'Articolo (QR)', 'Lotto', 'Operatore'], $missing->map(fn($s) => [
                $s['first']->format('d/m H:i:s'), $s['last']->format('d/m H:i:s'), $s['times'], $s['code'], $s['lot'],
                implode(', ', array_keys($s['users'])) ?: '(non registrato nel log)',
            ])->all());
        }

        if ($csv = $this->option('csv')) {
            $fh = fopen($csv, 'w');
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, ['Prima scansione', 'Ultima', 'Volte', 'Articolo (QR)', 'Lotto', 'Operatore'], ';');
            foreach ($missing as $s) {
                fputcsv($fh, [$s['first']->format('d/m/Y H:i:s'), $s['last']->format('d/m/Y H:i:s'), $s['times'], $s['code'], $s['lot'], implode(', ', array_keys($s['users']))], ';');
            }
            fclose($fh);
            $this->info("Elenco salvato in {$csv}");
        }
        return self::SUCCESS;
    }

    private function day(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, trim($value), config('app.timezone'));
            } catch (\Throwable) {
            }
        }
        return null;
    }
}
