<?php

namespace App\Console\Commands;

use App\Services\OfflineDataService;
use Illuminate\Console\Command;

/**
 * Refresh the copy of Esolver / OmniTrack data used by phones offline.
 * Run it every 15-30 minutes with Windows Task Scheduler.
 */
class OfflineDataBuild extends Command
{
    protected $signature = 'inventario:offline-data {--quiet-ok : print only errors}';

    protected $description = 'Aggiorna la copia dei dati Esolver/OmniTrack usata dai telefoni senza rete';

    public function handle(OfflineDataService $service): int
    {
        $start = microtime(true);
        $quiet = $this->option('quiet-ok');

        $manifest = $service->build(function ($section, $rows) use ($quiet) {
            if (! $quiet) {
                $this->output->write("\r  " . str_pad(OfflineDataService::SECTIONS[$section], 45) . number_format($rows, 0, ',', '.') . ' righe   ');
            }
        });

        if (! $quiet) {
            $this->newLine();
            $this->table(['Dati', 'Righe'], collect($manifest['counts'])->map(
                fn($n, $s) => [OfflineDataService::SECTIONS[$s], number_format($n, 0, ',', '.')]
            )->values()->all());
            if (! empty($manifest['unchanged'])) {
                $this->info(sprintf('Dati invariati: i telefoni tengono la copia %s (%.1f secondi).', $manifest['version'], microtime(true) - $start));
            } elseif ($manifest['published']) {
                $this->info(sprintf(
                    'Copia offline aggiornata: versione %s, %s MB da scaricare, %.1f secondi.',
                    $manifest['version'], number_format($manifest['bytes'] / 1048576, 2, ',', '.'), microtime(true) - $start
                ));
            }
        }

        foreach ($manifest['errors'] as $section => $error) {
            $this->error(OfflineDataService::SECTIONS[$section] . ': ' . $error);
        }
        if ($manifest['errors'] && ! $manifest['published']) {
            $this->warn('Copia NON aggiornata: i telefoni continuano a usare la precedente, completa.');
        }

        return $manifest['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
