<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

class ArticleLookupService
{
    private ?PDO $accessPdoInstance = null;
    // ── Entry point ───────────────────────────────────────────────────────────

    public function lookup(string $scanned): array
    {
        // Zebra readers may add ';' after the code: it is not part of it
        $scanned = trim(rtrim(trim($scanned), ';'));

        // Access lots may embed expiry date: "{lot};dd/mm/yyyy"
        $accessExpiry = null;
        if (str_contains($scanned, ';')) {
            [$scanned, $rawDate] = explode(';', $scanned, 2);
            try {
                $accessExpiry = \Carbon\Carbon::createFromFormat('d/m/Y', trim($rawDate))->format('Y-m-d');
            } catch (Throwable) {}
        }

        // QR format — two variants:
        // - Esolver:   {digits}{CodArt}#{10}{lot}   e.g. 241PISTACCSGUSCINTEROESTE-SL#102712
        //              → part before '#' contains letters (article code)
        // - OmniTrack: {lot}#37{qty}#15{YYMMDD}    e.g. 7891-14326112#371080#15271119
        //              → part before '#' is only digits and dashes (no letters)
        if (str_contains($scanned, '#')) {
            $beforeHash = explode('#', $scanned, 2)[0];
            if (preg_match('/[a-zA-Z]/', $beforeHash)) {
                $result = $this->lookupQr($scanned);
            } else {
                $result = $this->lookupOmnitrackQr($scanned);
            }
            return $this->mergeAccessExpiry($result, $accessExpiry);
        }

        // Barcode/manual format: Esolver first, then Access.
        // Access can only confirm the PRODUCT exists (by ID prefix), not the specific lot —
        // so lot_match is always false for Access barcode results; the operator sees a warning.
        [$id, $type] = $this->parseLot($scanned);

        $result = $this->lookupEsolverByFullLot($scanned, $id);
        if ($result['found']) return $this->mergeAccessExpiry($result, $accessExpiry);

        if ($type !== 'invalid') {
            $result = $this->lookupAccessById($scanned, $id, $type);
            if ($result['found']) return $this->mergeAccessExpiry($result, $accessExpiry);
        }

        // Fallback: treat input as a direct article code
        $result = $this->lookupByArticleCode($scanned);
        if ($result['found']) return $this->mergeAccessExpiry($result, $accessExpiry);

        return $this->notFound($scanned);
    }

    /** Fill a missing expiry (from the scanned code) on the result and on each candidate */
    private function mergeAccessExpiry(array $result, ?string $accessExpiry): array
    {
        if ($accessExpiry !== null && empty($result['expiry_date'])) {
            $result['expiry_date'] = $accessExpiry;
        }
        if ($accessExpiry !== null && !empty($result['candidates'])) {
            $result['candidates'] = array_map(fn($c) => $this->mergeAccessExpiry($c, $accessExpiry), $result['candidates']);
        }
        return $result;
    }

    // ── Lot shared by several articles ────────────────────────────────────────

    /** Lookup result for one Esolver article holding the given lot */
    private function esolverLotResult(string $codArt, string $lot, ?string $fallbackExpiry = null): array
    {
        $esolverData = $this->getEsolverArticleData($codArt);
        return [
            'found'        => true,
            'source'       => 'sqlsrv',
            'article_code' => $codArt,
            'description'  => $esolverData['description'],
            'um'           => $esolverData['um'],
            'lot'          => $lot,
            'lot_match'    => true,
            'expiry_date'  => $this->getEsolverLotExpiry($codArt, $lot) ?? $fallbackExpiry,
        ];
    }

    /**
     * The lot exists in Esolver under several articles: the operator must pick one.
     * The first candidate fills the top-level fields so older clients keep working.
     */
    private function multipleArticlesResult(iterable $codArts, string $lot, ?string $fallbackExpiry = null): array
    {
        $candidates = [];
        foreach ($codArts as $codArt) {
            $candidates[] = $this->esolverLotResult((string) $codArt, $lot, $fallbackExpiry);
        }

        Log::info('Lot shared by several articles', ['lot' => $lot, 'codarts' => array_column($candidates, 'article_code')]);

        return array_merge($candidates[0], ['multiple' => true, 'candidates' => $candidates]);
    }

    // ── QR lookup ─────────────────────────────────────────────────────────────

    private function lookupQr(string $scanned): array
    {
        [$articlePart, $lotPart] = explode('#', $scanned, 2);

        $codGestionale = ltrim($articlePart, '0123456789');
        $esolverLot    = strlen($lotPart) > 2 ? substr($lotPart, 2) : $lotPart;

        // The lot part may itself contain OmniTrack embedded fields: {lot}#37{qty}#15{YYMMDD}
        // Strip them so only the clean lot is stored and searched in Esolver.
        $qrEmbeddedExpiry = null;
        if (str_contains($esolverLot, '#')) {
            $cleanLot = explode('#', $esolverLot, 2)[0];
            if (preg_match('/#15(\d{6})/', $esolverLot, $m)) {
                try {
                    $qrEmbeddedExpiry = \Carbon\Carbon::createFromFormat('Y-m-d',
                        '20'.substr($m[1],0,2).'-'.substr($m[1],2,2).'-'.substr($m[1],4,2)
                    )->format('Y-m-d');
                } catch (Throwable) {}
            }
            $esolverLot = $cleanLot;
        }

        Log::info('QR lookup', ['raw' => $scanned, 'cod_gestionale' => $codGestionale, 'esolver_lot' => $esolverLot, 'user' => auth()->user()?->username]);

        // 1. Esolver: cerca lotto + CodArt esatto, o lotto univoco
        [$esolverCodArt, $lotCodArts] = $this->lookupEsolverLot($esolverLot, $codGestionale);

        Log::info('QR Esolver result', ['esolver_cod_art' => $esolverCodArt]);

        if (!$esolverCodArt && count($lotCodArts) > 1) {
            return $this->multipleArticlesResult($lotCodArts, $esolverLot, $qrEmbeddedExpiry);
        }

        // 2. Access: cerca descrizione e UM per CodGestionale
        $accessResult = $this->lookupAccessByCodGestionale($codGestionale, $scanned);

        // Dati articolo da ArtAnagrafica (validi anche se il lotto non è in MagProgrLotto)
        $esolverData = $this->getEsolverArticleData($esolverCodArt ?? $codGestionale);

        if ($esolverCodArt) {
            $expiry = $this->getEsolverLotExpiry($esolverCodArt, $esolverLot) ?? $qrEmbeddedExpiry;
            return [
                'found'        => true,
                'source'       => $accessResult['found'] ? 'sqlsrv+access' : 'sqlsrv',
                'article_code' => $esolverCodArt,
                'description'  => $esolverData['description'] ?: ($accessResult['description'] ?? ''),
                'um'           => $esolverData['um'] ?: ($accessResult['um'] ?? ''),
                'lot'          => $esolverLot,
                'lot_match'    => true,
                'expiry_date'  => $expiry,
            ];
        }

        if ($accessResult['found']) {
            $expiry = ($esolverData['um'] ? $this->getEsolverLotExpiry($codGestionale, $esolverLot) : null) ?? $qrEmbeddedExpiry;
            return array_merge($accessResult, [
                'lot'          => $esolverLot,
                'description'  => $esolverData['description'] ?: $accessResult['description'],
                'um'           => $esolverData['um'] ?: $accessResult['um'],
                'source'       => $esolverData['um'] ? 'sqlsrv+access' : 'access',
                'expiry_date'  => $expiry,
            ]);
        }

        if ($esolverData['description'] || $esolverData['um']) {
            $expiry = $this->getEsolverLotExpiry($codGestionale, $esolverLot) ?? $qrEmbeddedExpiry;
            return [
                'found'        => true,
                'source'       => 'sqlsrv',
                'article_code' => $codGestionale,
                'description'  => $esolverData['description'],
                'um'           => $esolverData['um'],
                'lot'          => $esolverLot,
                'lot_match'    => false,
                'expiry_date'  => $expiry,
            ];
        }

        return $this->notFound($scanned);
    }

    // ── OmniTrack QR lookup ───────────────────────────────────────────────────
    // Format: {lot}#37{qty}#15{YYMMDD}   e.g. 7891-14326112#371080#15271119
    //   #37 = quantity placeholder (ignored — user enters manually)
    //   #15 = expiry date in YYMMDD format  →  271119 = 19/11/2027

    private function lookupOmnitrackQr(string $scanned): array
    {
        // Lot is everything before the first '#'
        $lot = explode('#', $scanned, 2)[0];

        // Extract expiry from '#15YYMMDD'
        $expiryDate = null;
        if (preg_match('/#15(\d{6})/', $scanned, $m)) {
            $yy = substr($m[1], 0, 2);
            $mm = substr($m[1], 2, 2);
            $dd = substr($m[1], 4, 2);
            try {
                $expiryDate = \Carbon\Carbon::createFromFormat('Y-m-d', "20{$yy}-{$mm}-{$dd}")->format('Y-m-d');
            } catch (Throwable) {}
        }

        Log::info('OmniTrack QR lookup', ['raw' => $scanned, 'lot' => $lot, 'expiry' => $expiryDate, 'user' => auth()->user()?->username]);

        [$id, $type] = $this->parseLot($lot);

        // 1. Esolver: lot might exist in MagProgrLotto
        $result = $this->lookupEsolverByFullLot($lot, $id);
        if ($result['found']) {
            return $this->mergeAccessExpiry($result, $expiryDate);
        }

        // 2. Access: find product by ID prefix (lot_match:false — product found, not the specific lot)
        if ($type !== 'invalid') {
            $result = $this->lookupAccessById($lot, $id, $type);
            if ($result['found']) {
                if ($expiryDate) $result['expiry_date'] = $expiryDate;
                return $result;
            }
        }

        return $this->notFound($lot);
    }

    // ── Barcode / manual lookup ───────────────────────────────────────────────

    private function lookupEsolverByFullLot(string $fullLot, string $id): array
    {
        try {
            $codArts = DB::connection('articles_sqlsrv')
                ->table('MagProgrLotto')
                ->where('RifLottoAlfab', $fullLot)
                ->distinct()
                ->pluck('CodArt')
                ->filter()
                ->values();

            if ($codArts->count() > 1) {
                return $this->multipleArticlesResult($codArts, $fullLot);
            }

            if ($codArts->count() === 1) {
                return $this->esolverLotResult($codArts->first(), $fullLot);
            }
        } catch (Throwable $e) {
            Log::error('ArticleLookup Esolver error', ['lot' => $fullLot, 'error' => $e->getMessage()]);
        }

        return ['found' => false];
    }

    private function lookupAccessById(string $fullLot, string $id, string $type): array
    {
        try {
            $pdo = $this->accessPdo();

            if ($type === 'ingrediente') {
                $stmt = $pdo->prepare(
                    'SELECT [IDIngrediente],[Nome comerc Ingrediente],[CodGestionale],[UM]
                     FROM [T_INGREDIENTI] WHERE [IDIngrediente] = ?'
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($row) {
                    return $this->withEsolverLot([
                        'found'        => true,
                        'source'       => 'access',
                        'article_code' => self::utf8($row['CodGestionale'] ?? $id),
                        'description'  => self::utf8($row['Nome comerc Ingrediente'] ?? ''),
                        'um'           => $this->resolveUm($row['UM']),
                        'lot'          => $fullLot,
                        'lot_match'    => false,
                    ]);
                }
            } elseif ($type === 'prodotto') {
                $stmt = $pdo->prepare(
                    'SELECT [IDProdottoAziendale],[Nome commerciale PA],[CodGestionale],[CodiceAziendale],[unimis]
                     FROM [T_PRODOTTI] WHERE [IDProdottoAziendale] = ?'
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($row) {
                    return $this->withEsolverLot([
                        'found'        => true,
                        'source'       => 'access',
                        'article_code' => self::utf8($row['CodGestionale'] ?: ($row['CodiceAziendale'] ?? $id)),
                        'description'  => self::utf8($row['Nome commerciale PA'] ?? ''),
                        'um'           => $this->resolveUm($row['unimis']),
                        'lot'          => $fullLot,
                        'lot_match'    => false,
                    ]);
                }
            }
        } catch (Throwable $e) {
            Log::error('ArticleLookup Access error', ['lot' => $fullLot, 'id' => $id, 'error' => $e->getMessage()]);
        }

        return ['found' => false];
    }

    /**
     * OMNI lot → Esolver lot: OmniTrack records each goods-in lot in T_linkfattlotti, with the
     * OMNI lot in [Lotto entrata], the supplier / Esolver lot in [Codice lotto fornitore] and the
     * Esolver article in [CodArtEsolver]. When an Esolver lot is found the OMNI lot is confirmed
     * and the unit of measure becomes the one of the Esolver article of that lot.
     * An OMNI lot linked to several Esolver lots lists them in 'esolver_lot_choices':
     * the operator picks the one in hand (the top-level fields hold the first one).
     */
    private function withEsolverLot(array $result): array
    {
        $result['esolver_lot']          = null;
        $result['esolver_article_code'] = null;
        try {
            $stmt = $this->accessPdo()->prepare(
                'SELECT [Codice lotto fornitore], [CodArtEsolver] FROM [T_linkfattlotti]
                 WHERE [Lotto entrata] = ? AND ([Codice lotto fornitore] IS NOT NULL OR [CodArtEsolver] IS NOT NULL)'
            );
            $stmt->execute([$result['lot']]);

            $clean = fn($v) => trim(mb_convert_encoding((string) $v, 'UTF-8', 'UTF-8, Windows-1252'));
            $firstCodArt = null;
            $lots = [];     // Esolver lot (as compared by Access) => [lot, its CodArtEsolver]
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$lot, $codArt]) {
                $lot    = $clean($lot);
                $codArt = $clean($codArt);
                if ($firstCodArt === null && $codArt !== '') {
                    $firstCodArt = $codArt;
                }
                if ($lot === '') {
                    continue;
                }
                $k = mb_strtoupper($lot);
                if (! isset($lots[$k])) {
                    $lots[$k] = [$lot, $codArt];
                } elseif ($lots[$k][1] === '' && $codArt !== '') {
                    $lots[$k][1] = $codArt;
                }
            }

            $result['esolver_article_code'] = $firstCodArt;
            $choices = [];
            foreach ($lots as [$lot, $codArt]) {
                $codArt = $codArt !== '' ? $codArt : $firstCodArt;
                $choices[] = [
                    'esolver_lot'          => $lot,
                    'esolver_article_code' => $codArt,
                    'um'                   => $this->esolverUmForLot($codArt, $lot) ?: $result['um'],
                ];
            }
            if ($choices) {
                $result = array_merge($result, $choices[0], ['lot_match' => true]);
            }
            if (count($choices) > 1) {
                $result['esolver_lot_choices'] = $choices;
            }
        } catch (Throwable $e) {
            Log::error('Access T_linkfattlotti lookup error', ['lot' => $result['lot'], 'error' => $e->getMessage()]);
        }
        return $result;
    }

    /**
     * UM of the Esolver article of an Esolver lot: the article named by OmniTrack (CodArtEsolver),
     * or else the only article holding that lot in Esolver. '' when unknown.
     */
    private function esolverUmForLot(?string $codArt, string $lot): string
    {
        if ($codArt !== null && $codArt !== '') {
            $um = $this->getEsolverArticleData($codArt)['um'];
            if ($um !== '') {
                return $um;
            }
        }
        try {
            $codArts = DB::connection('articles_sqlsrv')
                ->table('MagProgrLotto')
                ->where('RifLottoAlfab', $lot)
                ->distinct()
                ->pluck('CodArt')
                ->filter()
                ->values();
            if ($codArts->count() === 1) {
                return $this->getEsolverArticleData((string) $codArts->first())['um'];
            }
        } catch (Throwable $e) {
            Log::error('Esolver UM for lot error', ['lot' => $lot, 'error' => $e->getMessage()]);
        }
        return '';
    }

    // ── QR helpers ────────────────────────────────────────────────────────────

    private function lookupAccessByCodGestionale(string $codGestionale, string $fullLot): array
    {
        try {
            $pdo = $this->accessPdo();

            $stmt = $pdo->prepare(
                'SELECT [IDIngrediente],[Nome comerc Ingrediente],[CodGestionale],[UM]
                 FROM [T_INGREDIENTI] WHERE [CodGestionale] = ?'
            );
            $stmt->execute([$codGestionale]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                return [
                    'found'        => true,
                    'source'       => 'access',
                    'article_code' => self::utf8($row['CodGestionale']),
                    'description'  => self::utf8($row['Nome comerc Ingrediente'] ?? ''),
                    'um'           => $this->resolveUm($row['UM']),
                    'lot'          => $fullLot,
                    'lot_match'    => true,
                ];
            }

            $stmt = $pdo->prepare(
                'SELECT [IDProdottoAziendale],[Nome commerciale PA],[CodGestionale],[CodiceAziendale],[unimis]
                 FROM [T_PRODOTTI] WHERE [CodGestionale] = ?'
            );
            $stmt->execute([$codGestionale]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                return [
                    'found'        => true,
                    'source'       => 'access',
                    'article_code' => self::utf8($row['CodGestionale'] ?: $row['CodiceAziendale']),
                    'description'  => self::utf8($row['Nome commerciale PA'] ?? ''),
                    'um'           => $this->resolveUm($row['unimis']),
                    'lot'          => $fullLot,
                    'lot_match'    => true,
                ];
            }
        } catch (Throwable $e) {
            Log::error('AccessLookupByCodGestionale error', ['cod' => $codGestionale, 'error' => $e->getMessage()]);
        }

        return ['found' => false];
    }

    /** @return array{0: ?string, 1: array} the matched CodArt (null if none or ambiguous) and every CodArt holding the lot */
    private function lookupEsolverLot(string $esolverLot, string $codGestionale = ''): array
    {
        try {
            // 1. Exact match: lot + CodArt (fastest, unambiguous)
            if ($codGestionale !== '') {
                $row = DB::connection('articles_sqlsrv')
                    ->table('MagProgrLotto')
                    ->where('RifLottoAlfab', $esolverLot)
                    ->where('CodArt', $codGestionale)
                    ->first();

                if ($row) {
                    return [$row->CodArt, [$row->CodArt]];
                }
            }

            // 2. Lot-only: retrieve all CodArt for this lot
            $codArts = DB::connection('articles_sqlsrv')
                ->table('MagProgrLotto')
                ->where('RifLottoAlfab', $esolverLot)
                ->distinct()
                ->pluck('CodArt');

            if ($codArts->isEmpty()) {
                return [null, []];
            }

            // Prefer the one that starts with CodGestionale (partial match)
            if ($codGestionale !== '') {
                $preferred = $codArts->first(fn($c) => str_starts_with($c, $codGestionale) || str_starts_with($codGestionale, $c));
                if ($preferred) {
                    return [$preferred, $codArts->all()];
                }
            }

            // Unique result is always safe
            if ($codArts->count() === 1) {
                return [$codArts->first(), $codArts->all()];
            }

            // Multiple CodArt for same lot and no match with CodGestionale → the operator picks one
            Log::warning('EsolverLotLookup ambiguous', ['lot' => $esolverLot, 'cod_gestionale' => $codGestionale, 'codarts' => $codArts->all()]);
            return [null, $codArts->all()];
        } catch (Throwable $e) {
            Log::error('EsolverLotLookup error', ['lot' => $esolverLot, 'cod_gestionale' => $codGestionale, 'error' => $e->getMessage()]);
            return [null, []];
        }
    }

    // ── Esolver lot expiry ────────────────────────────────────────────────────

    private function getEsolverLotExpiry(string $codArt, string $rifLottoAlfa): ?string
    {
        if ($codArt === '' || $rifLottoAlfa === '') return null;
        try {
            $row = DB::connection('articles_sqlsrv')
                ->table('MagAnagrLotti')
                ->where('CodArt', $codArt)
                ->where('RifLottoAlfa', $rifLottoAlfa)
                ->select('DataScadenzaLotto')
                ->first();

            if ($row && $row->DataScadenzaLotto) {
                $date = \Carbon\Carbon::parse($row->DataScadenzaLotto);
                // 1800-01-01 = nessuna scadenza impostata in Esolver
                if ($date->year > 1800) {
                    return $date->format('Y-m-d');
                }
            }
        } catch (Throwable $e) {
            Log::error('EsolverLotExpiry error', ['cod' => $codArt, 'lot' => $rifLottoAlfa, 'error' => $e->getMessage()]);
        }
        return null;
    }

    // ── Esolver article master data ───────────────────────────────────────────

    private function getEsolverArticleData(string $codArt): array
    {
        try {
            $row = DB::connection('articles_sqlsrv')
                ->table('ArtAnagrafica')
                ->where('CodArt', $codArt)
                ->select('DesArt', 'DesEstesa', 'MagUm')
                ->first();

            if ($row) {
                return [
                    'description' => trim($row->DesArt ?? '') ?: trim($row->DesEstesa ?? ''),
                    'um'          => trim($row->MagUm ?? ''),
                ];
            }
        } catch (Throwable $e) {
            Log::error('EsolverArticleData error', ['cod' => $codArt, 'error' => $e->getMessage()]);
        }

        return ['description' => '', 'um' => ''];
    }

    // ── Article code direct lookup ────────────────────────────────────────────

    private function lookupByArticleCode(string $code): array
    {
        // 1. Esolver: cerca in ArtAnagrafica (anagrafica completa, include articoli senza lotti)
        try {
            $row = DB::connection('articles_sqlsrv')
                ->table('ArtAnagrafica')
                ->where('CodArt', $code)
                ->select('CodArt', 'DesArt', 'DesEstesa', 'MagUm')
                ->first();

            if ($row) {
                $description = trim($row->DesArt ?? '') ?: trim($row->DesEstesa ?? '');
                return [
                    'found'        => true,
                    'source'       => 'sqlsrv',
                    'article_code' => $row->CodArt,
                    'description'  => $description,
                    'um'           => trim($row->MagUm ?? ''),
                    'lot'          => '',
                    'lot_match'    => false,
                ];
            }
        } catch (Throwable $e) {
            Log::error('ArticleCodeLookup Esolver error', ['code' => $code, 'error' => $e->getMessage()]);
        }

        // 2. Access: fallback se non presente in Esolver
        $accessResult = $this->lookupAccessByCodGestionale($code, '');
        if ($accessResult['found']) {
            return array_merge($accessResult, ['lot' => '', 'lot_match' => false]);
        }

        return ['found' => false];
    }

    // ── Article search (not-found panel) ─────────────────────────────────────

    public function searchArticles(string $query): array
    {
        if (strlen($query) < 2) {
            return [];
        }

        $results = [];

        try {
            $pdo  = $this->accessPdo();
            $like = '%' . $query . '%';

            $stmt = $pdo->prepare(
                "SELECT [IDIngrediente],[Nome comerc Ingrediente],[CodGestionale],[UM]
                 FROM [T_INGREDIENTI]
                 WHERE [CodGestionale] LIKE ? OR [Nome comerc Ingrediente] LIKE ?
                 ORDER BY [CodGestionale]"
            );
            $stmt->execute([$like, $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $results[] = [
                    'code'        => self::utf8($row['CodGestionale'] ?: (string) $row['IDIngrediente']),
                    'description' => self::utf8($row['Nome comerc Ingrediente'] ?? ''),
                    'um_label'    => $this->resolveUm($row['UM']),
                    'type'        => 'ingrediente',
                ];
            }

            $stmt = $pdo->prepare(
                "SELECT [IDProdottoAziendale],[Nome commerciale PA],[CodGestionale],[CodiceAziendale],[unimis]
                 FROM [T_PRODOTTI]
                 WHERE [CodGestionale] LIKE ? OR [CodiceAziendale] LIKE ? OR [Nome commerciale PA] LIKE ?
                 ORDER BY [CodiceAziendale]"
            );
            $stmt->execute([$like, $like, $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $code = $row['CodGestionale'] ?: ($row['CodiceAziendale'] ?: (string) $row['IDProdottoAziendale']);
                $results[] = [
                    'code'        => self::utf8($code),
                    'description' => self::utf8($row['Nome commerciale PA'] ?? ''),
                    'um_label'    => $this->resolveUm($row['unimis']),
                    'type'        => 'prodotto',
                ];
            }
        } catch (Throwable $e) {
            Log::error('ArticleSearch error', ['q' => $query, 'error' => $e->getMessage()]);
        }

        return array_slice($results, 0, 40);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function parseLot(string $lot): array
    {
        if (str_contains($lot, '.')) {
            $parts = explode('.', $lot, 2);
            if ($parts[0] !== '' && ($parts[1] ?? '') !== '') {
                return [$parts[0], 'ingrediente'];
            }
            return [$lot, 'invalid'];
        }
        if (str_contains($lot, '-')) {
            $parts = explode('-', $lot, 2);
            if ($parts[0] !== '' && ($parts[1] ?? '') !== '') {
                return [$parts[0], 'prodotto'];
            }
            return [$lot, 'invalid'];
        }
        return [$lot, 'invalid'];
    }

    private function accessPdo(): PDO
    {
        if ($this->accessPdoInstance !== null) {
            return $this->accessPdoInstance;
        }

        $dsn      = config('database.access_odbc.dsn', '');
        $username = config('database.access_odbc.username', '') ?: null;
        $password = config('database.access_odbc.password', '') ?: null;

        $pdo = new PDO('odbc:' . $dsn, $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->accessPdoInstance = $pdo;
        return $pdo;
    }

    /** Access (ODBC) returns text in Windows-1252: convert it, or JSON responses and MySQL reject accented letters */
    public static function utf8(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = (string) $v;
        return mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }

    private function resolveUm(mixed $umId): string
    {
        return config('inventory.um_map', [])[(int) $umId] ?? 'PZ';
    }

    private function notFound(string $lot): array
    {
        return [
            'found'        => false,
            'source'       => 'not_found',
            'article_code' => '',
            'description'  => '',
            'um'           => '',
            'lot'          => $lot,
            'lot_match'    => false,
        ];
    }
}
