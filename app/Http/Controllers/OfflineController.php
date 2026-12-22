<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\InventoryRecord;
use App\Models\Position;
use App\Models\Warehouse;
use App\Services\ArticleLookupService;
use App\Services\OfflineDataService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Offline mode of the scanner: data copy for lookups without network,
 * connection check, and the upload of records saved on the phone.
 */
class OfflineController extends Controller
{
    /** Connection / session check; also keeps the session alive while the phone is online */
    public function ping(OfflineDataService $data)
    {
        return response()->json([
            'ok'      => true,
            'user_id' => Auth::id(),
            'data'    => $data->manifest()['version'] ?? null,
            // The page keeps this token for its posts: a stale one would be refused (419)
            'csrf'    => csrf_token(),
        ]);
    }

    public function manifest(OfflineDataService $data)
    {
        $manifest = $data->manifest();
        return $manifest
            ? response()->json($manifest)
            : response()->json(['message' => 'Copia dei dati offline non ancora generata sul server.'], 404);
    }

    /** The gzipped bundle; the browser unpacks it by itself */
    public function bundle(OfflineDataService $data)
    {
        abort_unless(is_file($data->bundlePath()), 404);

        return response()->file($data->bundlePath(), [
            'Content-Type'     => 'application/json',
            'Content-Encoding' => 'gzip',
            'Cache-Control'    => 'no-store',
        ]);
    }

    /**
     * Save the records queued on the phone. Each one carries a client uuid:
     * one already received is acknowledged again without saving it twice.
     */
    public function sync(Request $request, ArticleLookupService $lookup)
    {
        $records = $request->input('records');
        if (! is_array($records) || count($records) > 200) {
            return response()->json(['message' => 'Richiesta non valida.'], 422);
        }

        // IIS stops a PHP request that runs too long: answer well before, with the records done so far.
        // The phone sends the others right after (records left out of the answer stay queued).
        @set_time_limit(120);
        $started = microtime(true);
        $elapsed = fn() => microtime(true) - $started;
        // Pages loaded before this version read any non-saved status as "still to send" and would resend at once
        $canRetry = (int) $request->input('v', 1) >= 2;

        $results = [];
        foreach ($records as $item) {
            if ($results && $elapsed() > self::SYNC_BUDGET) {
                break;
            }
            $uuid = is_array($item) ? (string) ($item['uuid'] ?? '') : '';
            if (! Str::isUuid($uuid)) {
                $results[] = ['uuid' => $uuid, 'status' => 'error', 'message' => 'Identificativo non valido.'];
                continue;
            }
            try {
                $results[] = ['uuid' => $uuid] + $this->saveOne($item, $lookup, $elapsed() < self::LIVE_LOOKUP_BUDGET);
            } catch (\Throwable $e) {
                // One record must never block the others
                report($e);
                $results[] = $canRetry
                    ? ['uuid' => $uuid, 'status' => 'retry']
                    : ['uuid' => $uuid, 'status' => 'error', 'message' => 'Errore del server, premi Riprova tra poco.'];
            }
        }

        return response()->json(['results' => $results], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Seconds after which no more records are started in one request */
    private const SYNC_BUDGET = 15;
    /** Seconds after which records not found on the phone are saved as they are, without looking them up again */
    private const LIVE_LOOKUP_BUDGET = 6;

    private function saveOne(array $item, ArticleLookupService $lookup, bool $liveLookup = true): array
    {
        $existing = InventoryRecord::withoutGlobalScope('inventory')->where('client_uuid', $item['uuid'])->first();
        if ($existing) {
            return ['status' => 'duplicate', 'id' => $existing->id];
        }
        if ((int) ($item['user_id'] ?? 0) !== Auth::id()) {
            return ['status' => 'error', 'message' => 'Registrazione di un altro utente.'];
        }

        // Same input handling and rules as ScanController::saveRecord
        if (isset($item['sample_count']) && $item['sample_count'] !== '' && $item['sample_count'] !== null) {
            $item['sample_count'] = (int) str_replace(['.', ',', ' '], '', (string) $item['sample_count']);
        }
        foreach (['description', 'um', 'lot', 'esolver_lot', 'esolver_article_code', 'expiry_date', 'db_source',
                  'sample_count', 'sample_weight', 'total_weight', 'tare', 'notes', 'area_id', 'position_id', 'side'] as $k) {
            if (($item[$k] ?? null) === '') {
                $item[$k] = null;
            }
        }

        $validator = Validator::make($item, [
            'warehouse_id' => 'required|integer',
            'area_id'      => 'nullable|integer',
            'position_id'  => 'nullable|integer',
            'side'         => 'nullable|string|max:10',
            'scanned_at'   => 'nullable|date',
            'article_code' => 'required|string|max:255',
            'description'  => 'nullable|string|max:500',
            'um'           => 'nullable|string|max:50',
            'lot'          => 'nullable|string|max:255',
            'esolver_lot'  => 'nullable|string|max:255',
            'esolver_article_code' => 'nullable|string|max:255',
            'expiry_date'  => 'nullable|date',
            'quantity'     => 'required|numeric|min:0',
            'db_source'    => 'nullable|string|max:50',
            'sample_count' => 'nullable|integer|min:1',
            'sample_weight'=> 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'tare'         => 'nullable|numeric|min:0',
            'notes'        => 'nullable|string|max:1000',
        ], [
            'article_code.required' => 'Il codice articolo è obbligatorio.',
            'quantity.required'     => 'La quantità è obbligatoria.',
            'quantity.numeric'      => 'La quantità deve essere un numero.',
            'quantity.min'          => 'La quantità non può essere negativa.',
        ]);
        if ($validator->fails()) {
            return ['status' => 'error', 'message' => $validator->errors()->first()];
        }

        // The location must still exist and be consistent
        $warehouse = Warehouse::find($item['warehouse_id']);
        $area      = $item['area_id'] ? Area::where('id', $item['area_id'])->where('warehouse_id', $item['warehouse_id'])->first() : null;
        $position  = $item['position_id'] && $area ? Position::where('id', $item['position_id'])->where('area_id', $area->id)->first() : null;
        if (! $warehouse || ($item['area_id'] && ! $area) || ($item['position_id'] && ! $position)) {
            return ['status' => 'error', 'message' => 'Magazzino, area o postazione non più esistenti.'];
        }
        // Side of the position (SX / CN / DX) as chosen on the phone. A record is never refused for it:
        // the sides may have changed after the phone loaded the page.
        $side = ($position || $area) && ! empty($item['side']) ? strtoupper((string) $item['side']) : null;
        if ($side !== null && ! array_key_exists($side, Position::SIDES)) {
            $side = null;
        }

        $fields = collect($item)->only([
            'article_code', 'description', 'um', 'lot', 'esolver_lot', 'esolver_article_code', 'expiry_date',
            'db_source', 'sample_count', 'sample_weight', 'total_weight', 'tare', 'notes',
        ])->all();
        // As in saveRecord: these are stored as null when empty or zero
        foreach (['esolver_lot', 'esolver_article_code', 'expiry_date', 'tare'] as $k) {
            $fields[$k] = ($fields[$k] ?? null) ?: null;
        }
        $completed = null;

        // Not found in the phone's copy: the lot may be newer than the copy, look it up live now
        if ($liveLookup && ($item['db_source'] ?? '') === 'not_found' && ! empty($item['offline_lookup']) && ! empty($item['lookup_input'])) {
            try {
                $live = $lookup->lookup((string) $item['lookup_input']);
            } catch (\Throwable $e) {
                report($e);
                $live = [];
            }
            if (! empty($live['found']) && empty($live['multiple'])) {
                $completed = "prima: {$fields['article_code']} non trovato";
                if (! empty($live['esolver_lot_choices'])) {
                    // Several Esolver lots and nobody to pick one: leave it empty and list them in the log
                    $completed .= '; lotti Esolver possibili: ' . implode(' / ', array_column($live['esolver_lot_choices'], 'esolver_lot'));
                    $live['esolver_lot'] = null;
                }
                $fields = array_merge($fields, [
                    'article_code'         => $live['article_code'],
                    'description'          => $live['description'] ?? $fields['description'],
                    'lot'                  => $live['lot'] ?? $fields['lot'],
                    'esolver_lot'          => $live['esolver_lot'] ?? null,
                    'esolver_article_code' => $live['esolver_article_code'] ?? null,
                    'expiry_date'          => $fields['expiry_date'] ?: ($live['expiry_date'] ?? null),
                    'db_source'            => $live['source'],
                ]);
            }
        }

        // Time of the scan on the phone (kept only when plausible)
        $scannedAt = null;
        if (! empty($item['scanned_at'])) {
            try {
                $t = Carbon::parse($item['scanned_at'])->setTimezone(config('app.timezone'));
                if ($t->lte(now()->addMinutes(10)) && $t->gte(now()->subDays(30))) {
                    $scannedAt = $t;
                }
            } catch (\Throwable) {
            }
        }

        $record = new InventoryRecord($fields + [
            'user_id'       => Auth::id(),
            'warehouse_id'  => $warehouse->id,
            'area_id'       => $area?->id,
            'position_id'   => $position?->id,
            'side'          => $side,
            'client_uuid'   => $item['uuid'],
            'saved_offline' => ! empty($item['offline']),
        ]);
        $record->quantity = InventoryRecord::normalizeQuantity(
            $item['quantity'], $fields['um'] ?? null, ($item['sample_count'] ?? null) !== null
        );
        $record->db_source = $fields['db_source'] ?? 'not_found';
        if ($scannedAt) {
            $record->created_at = $scannedAt;
        }

        try {
            $record->save();
        } catch (QueryException $e) {
            // Sent twice at the same moment: the other request saved it
            $again = InventoryRecord::withoutGlobalScope('inventory')->where('client_uuid', $item['uuid'])->first();
            if ($again) {
                return ['status' => 'duplicate', 'id' => $again->id];
            }
            throw $e;
        }

        ActivityLog::create([
            'user_id'      => Auth::id(),
            'action'       => 'scan_save',
            'subject_type' => 'InventoryRecord',
            'subject_id'   => $record->id,
            'description'  => "Scansione articolo {$record->article_code} lotto {$record->lot} qty {$record->quantity}"
                . (! empty($item['offline']) ? ' (registrata senza rete, inviata ' . now()->format('d/m H:i') . ')' : '')
                . ($completed ? " (dati completati all'invio, {$completed})" : ''),
        ]);

        return ['status' => 'saved', 'id' => $record->id];
    }
}
