<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;
use Throwable;

/** Read-only: prints the columns and a few rows of an Access (OmniTrack) table */
class AccessTableInfo extends Command
{
    protected $signature = 'inventory:access-table
                            {table : Nome della tabella Access, es. T_linkfattlotti}
                            {--rows=5 : Quante righe di esempio mostrare}
                            {--where= : Filtro opzionale, es. "[Codice lotto fornitore] = \'ABC\'"}';

    protected $description = 'Mostra colonne e righe di esempio di una tabella Access (sola lettura)';

    public function handle(): int
    {
        $table = $this->argument('table');
        if (!preg_match('/^[A-Za-z0-9_ ]+$/', $table)) {
            $this->error('Nome tabella non valido.');
            return self::FAILURE;
        }

        try {
            $pdo = new PDO(
                'odbc:' . config('database.access_odbc.dsn', ''),
                config('database.access_odbc.username', '') ?: null,
                config('database.access_odbc.password', '') ?: null
            );
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $rows  = max(1, (int) $this->option('rows'));
            $where = $this->option('where') ? ' WHERE ' . $this->option('where') : '';
            $stmt  = $pdo->query("SELECT TOP {$rows} * FROM [{$table}]{$where}");

            $columns = [];
            for ($i = 0; $i < $stmt->columnCount(); $i++) {
                $meta      = $stmt->getColumnMeta($i);
                $columns[] = [$i + 1, $meta['name'] ?? '?', $meta['native_type'] ?? ($meta['odbc:type'] ?? '')];
            }

            $this->info("Colonne di [{$table}]:");
            $this->table(['#', 'Colonna', 'Tipo'], $columns);

            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $this->info(count($data) . " righe di esempio:");
            foreach ($data as $n => $row) {
                $this->line('--- riga ' . ($n + 1));
                foreach ($row as $col => $value) {
                    $this->line("  {$col}: " . (is_null($value) ? 'NULL' : mb_convert_encoding((string) $value, 'UTF-8', 'UTF-8, Windows-1252')));
                }
            }
        } catch (Throwable $e) {
            $this->error('Errore Access: ' . $e->getMessage());
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
