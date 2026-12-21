<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * Copy of the Esolver and OmniTrack (Access) data that the lot lookup uses, for phones working offline.
 * public/js/offline-lookup.js runs the same rules as ArticleLookupService on this copy.
 *
 * The bundle is one gzipped JSON object written to storage/app/offline/bundle.json.gz:
 *   L  MagProgrLotto      [RifLottoAlfab, CodArt|null]                  (distinct)
 *   X  MagAnagrLotti      [CodArt, RifLottoAlfa, DataScadenzaLotto]     (first row per article+lot, valid dates only)
 *   A  ArtAnagrafica      [CodArt, description, UM]
 *   I  T_INGREDIENTI      [IDIngrediente, name, CodGestionale, UM]
 *   P  T_PRODOTTI         [IDProdottoAziendale, name, CodGestionale, CodiceAziendale, UM]
 *   K  T_linkfattlotti    [Lotto entrata, Codice lotto fornitore, CodArtEsolver]
 * and manifest.json holds its version (content hash), date and row counts.
 */
class OfflineDataService
{
    public const SECTIONS = [
        'L' => 'Esolver lotti (MagProgrLotto)',
        'X' => 'Esolver scadenze (MagAnagrLotti)',
        'A' => 'Esolver articoli (ArtAnagrafica)',
        'I' => 'OmniTrack ingredienti (T_INGREDIENTI)',
        'P' => 'OmniTrack prodotti (T_PRODOTTI)',
        'K' => 'OmniTrack lotti entrata (T_linkfattlotti)',
    ];

    public function dir(): string
    {
        return storage_path('app/offline');
    }

    public function bundlePath(): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . 'bundle.json.gz';
    }

    public function manifest(): ?array
    {
        $file = $this->dir() . DIRECTORY_SEPARATOR . 'manifest.json';
        if (! is_file($file) || ! is_file($this->bundlePath())) {
            return null;
        }
        return json_decode((string) file_get_contents($file), true) ?: null;
    }

    /**
     * Read every source and write a new bundle. Returns the manifest.
     * $progress(section, rows) is called as rows are read.
     */
    public function build(?callable $progress = null): array
    {
        if (! is_dir($this->dir())) {
            mkdir($this->dir(), 0775, true);
        }

        // One run at a time (the scheduled task may start again while a slow run is still going)
        $lock = fopen($this->dir() . DIRECTORY_SEPARATOR . 'build.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Un altro aggiornamento della copia offline è già in corso.');
        }

        try {
            return $this->buildLocked($progress);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function buildLocked(?callable $progress): array
    {
        $tmp = $this->bundlePath() . '.tmp';
        $gz  = gzopen($tmp, 'wb6');
        // The version is a hash of the data only: an unchanged copy keeps its version,
        // so phones download it again only when something changed
        $hash = hash_init('sha1');
        $write = function (string $s, bool $hashed = true) use ($gz, $hash) {
            gzwrite($gz, $s);
            if ($hashed) {
                hash_update($hash, $s);
            }
        };

        $counts = [];
        $errors = [];
        $write('{"generated_at":' . json_encode(now()->toIso8601String()), false);

        foreach (array_keys(self::SECTIONS) as $section) {
            $write(',"' . $section . '":[');
            $n = 0;
            try {
                foreach ($this->rows($section) as $row) {
                    $write(($n ? ',' : '') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $n++;
                    if ($progress && $n % 20000 === 0) {
                        $progress($section, $n);
                    }
                }
            } catch (Throwable $e) {
                $errors[$section] = $e->getMessage();
                Log::error('Offline data: cannot read ' . $section, ['error' => $e->getMessage()]);
            }
            $write(']');
            $counts[$section] = $n;
            if ($progress) {
                $progress($section, $n);
            }
        }
        $write('}');
        gzclose($gz);

        $manifest = [
            'version'      => substr(hash_final($hash), 0, 16),
            'generated_at' => now()->toIso8601String(),
            'bytes'        => filesize($tmp),
            'counts'       => $counts,
            'errors'       => $errors,
        ];
        $previous = $this->manifest();
        $lastRun = $this->dir() . DIRECTORY_SEPARATOR . 'last_run.json';

        // A source could not be read: keep the previous complete copy rather than one with missing data
        if ($errors && $previous) {
            @unlink($tmp);
            file_put_contents($lastRun, json_encode(['at' => now()->toIso8601String(), 'errors' => $errors, 'published' => false]));
            return $manifest + ['published' => false];
        }

        // Same data as the copy already published: nothing for the phones to download
        if ($previous && $previous['version'] === $manifest['version']) {
            @unlink($tmp);
            $previous['checked_at'] = now()->toIso8601String();
            file_put_contents($this->dir() . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($previous, JSON_PRETTY_PRINT));
            file_put_contents($lastRun, json_encode(['at' => now()->toIso8601String(), 'errors' => [], 'published' => false]));
            return $previous + ['published' => false, 'unchanged' => true];
        }

        // Replace the old copy. On Windows the file may be busy for a moment (a phone downloading it): retry
        for ($try = 1; ; $try++) {
            if (is_file($this->bundlePath())) {
                @unlink($this->bundlePath());
            }
            if (@rename($tmp, $this->bundlePath())) {
                break;
            }
            if ($try >= 10) {
                @unlink($tmp);
                throw new \RuntimeException('Impossibile sostituire ' . $this->bundlePath() . ' (file in uso).');
            }
            sleep(2);
        }
        $manifest['checked_at'] = $manifest['generated_at'];
        file_put_contents($this->dir() . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
        file_put_contents($lastRun, json_encode(['at' => now()->toIso8601String(), 'errors' => $errors, 'published' => true]));

        return $manifest + ['published' => true];
    }

    /** Result of the last run of the command (also when it did not publish a new copy) */
    public function lastRun(): ?array
    {
        $file = $this->dir() . DIRECTORY_SEPARATOR . 'last_run.json';
        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: null) : null;
    }

    /** Rows of one section */
    private function rows(string $section): \Generator
    {
        $sql = fn() => DB::connection('articles_sqlsrv');
        $str = fn($v) => \App\Services\ArticleLookupService::utf8($v); // Access text is Windows-1252

        switch ($section) {
            case 'L':
                foreach ($sql()->table('MagProgrLotto')->select('RifLottoAlfab', 'CodArt')->distinct()->cursor() as $r) {
                    if ($r->RifLottoAlfab === null) {
                        continue;
                    }
                    yield [(string) $r->RifLottoAlfab, $r->CodArt === null ? null : (string) $r->CodArt];
                }
                break;

            case 'X':
                // Like ArticleLookupService::getEsolverLotExpiry: the first row of an article+lot decides
                $seen = [];
                foreach ($sql()->table('MagAnagrLotti')->select('CodArt', 'RifLottoAlfa', 'DataScadenzaLotto')->cursor() as $r) {
                    $key = $this->key($r->CodArt) . "\x01" . $this->key($r->RifLottoAlfa);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    if ($r->DataScadenzaLotto) {
                        try {
                            $date = \Carbon\Carbon::parse($r->DataScadenzaLotto);
                            if ($date->year > 1800) {
                                yield [(string) $r->CodArt, (string) $r->RifLottoAlfa, $date->format('Y-m-d')];
                            }
                        } catch (Throwable) {
                        }
                    }
                }
                break;

            case 'A':
                foreach ($sql()->table('ArtAnagrafica')->select('CodArt', 'DesArt', 'DesEstesa', 'MagUm')->cursor() as $r) {
                    yield [
                        (string) $r->CodArt,
                        trim($r->DesArt ?? '') ?: trim($r->DesEstesa ?? ''),
                        trim($r->MagUm ?? ''),
                    ];
                }
                break;

            case 'I':
                $stmt = $this->access()->query('SELECT [IDIngrediente],[Nome comerc Ingrediente],[CodGestionale],[UM] FROM [T_INGREDIENTI]');
                while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                    yield [$str($r[0]), $str($r[1]), $str($r[2]), $this->resolveUm($r[3])];
                }
                break;

            case 'P':
                $stmt = $this->access()->query('SELECT [IDProdottoAziendale],[Nome commerciale PA],[CodGestionale],[CodiceAziendale],[unimis] FROM [T_PRODOTTI]');
                while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                    yield [$str($r[0]), $str($r[1]), $str($r[2]), $str($r[3]), $this->resolveUm($r[4])];
                }
                break;

            case 'K':
                $clean = fn($v) => trim(mb_convert_encoding((string) $v, 'UTF-8', 'UTF-8, Windows-1252'));
                $stmt = $this->access()->query(
                    'SELECT [Lotto entrata], [Codice lotto fornitore], [CodArtEsolver] FROM [T_linkfattlotti]
                     WHERE [Codice lotto fornitore] IS NOT NULL OR [CodArtEsolver] IS NOT NULL'
                );
                while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                    if ($r[0] === null) {
                        continue;
                    }
                    yield [(string) $r[0], $clean($r[1]), $clean($r[2])];
                }
                break;
        }
    }

    /**
     * Scans to compare the live lookup with the offline one: real lots and articles
     * written the ways operators scan them (barcode, Esolver QR, OmniTrack QR, article code).
     */
    public function sampleInputs(int $perKind = 40): array
    {
        $inputs = [];
        $add = function (string $kind, ?string $value) use (&$inputs) {
            if ($value !== null && trim($value) !== '') {
                $inputs[] = ['kind' => $kind, 'input' => $value];
            }
        };

        try {
            $sql = DB::connection('articles_sqlsrv');
            foreach ($sql->table('MagProgrLotto')->select('RifLottoAlfab', 'CodArt')->whereNotNull('RifLottoAlfab')
                         ->inRandomOrder()->limit($perKind)->get() as $r) {
                $add('Lotto Esolver', $r->RifLottoAlfab);
                $add('QR Esolver', '241' . $r->CodArt . '#10' . $r->RifLottoAlfab);
            }
            foreach ($sql->table('ArtAnagrafica')->select('CodArt')->inRandomOrder()->limit($perKind)->get() as $r) {
                $add('Codice articolo', $r->CodArt);
            }
        } catch (Throwable $e) {
            Log::error('Offline sample: Esolver', ['error' => $e->getMessage()]);
        }

        try {
            $pdo = $this->access();
            // Access has no handy random order: read the lots and pick some at random
            $lots = $pdo->query('SELECT [Lotto entrata] FROM [T_linkfattlotti] WHERE [Lotto entrata] IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
            shuffle($lots);
            foreach (array_slice($lots, 0, $perKind) as $lot) {
                $add('Lotto OmniTrack', (string) $lot);
                $add('QR OmniTrack', $lot . '#371080#15271119');
            }
            $stmt = $pdo->query("SELECT TOP 15 [IDIngrediente] FROM [T_INGREDIENTI]");
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $r) {
                $add('Lotto ingrediente', $r[0] . '.1');
            }
        } catch (Throwable $e) {
            Log::error('Offline sample: Access', ['error' => $e->getMessage()]);
        }

        foreach (['NONESISTE-123', 'ZZZ.999999', '0000', 'X#10Y'] as $v) {
            $add('Non esistente', $v);
        }

        return $inputs;
    }

    // ---- helpers (same rules as ArticleLookupService) ----

    /** How SQL Server and Access compare text: case-insensitive, trailing spaces ignored */
    private function key($v): string
    {
        return mb_strtoupper(rtrim((string) $v, ' '));
    }

    private function resolveUm(mixed $umId): string
    {
        return config('inventory.um_map', [])[(int) $umId] ?? 'PZ';
    }

    private ?PDO $pdo = null;

    private function access(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        $pdo = new PDO(
            'odbc:' . config('database.access_odbc.dsn', ''),
            config('database.access_odbc.username', '') ?: null,
            config('database.access_odbc.password', '') ?: null
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $this->pdo = $pdo;
    }
}
