<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\InventoryRecord;
use App\Models\Position;
use App\Models\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Undoes inventario:sposta-registrazioni: puts each moved record back in the warehouse / area / position
 * saved in the activity log. Records changed again after the move are left alone and listed.
 * Without --conferma it only shows what would change.
 */
class UndoMoveInventoryRecords extends Command
{
    protected $signature = 'inventario:annulla-spostamento
        {--conferma : Esegue il ripristino (senza: solo anteprima)}';

    protected $description = 'Riporta le registrazioni spostate con inventario:sposta-registrazioni dove erano prima';

    public function handle(): int
    {
        // Latest move of each record
        $logs = ActivityLog::withoutGlobalScope('inventory')
            ->where('action', 'admin_edit')
            ->where('subject_type', 'InventoryRecord')
            ->where('description', 'like', 'Spostamento registrazione #%')
            ->orderBy('id')
            ->get()
            ->keyBy('subject_id');

        if ($logs->isEmpty()) {
            $this->warn('Nessuno spostamento trovato nel log attività.');
            return self::SUCCESS;
        }

        $toRestore = [];
        $skipped = [];
        $already = 0;
        foreach ($logs as $recordId => $log) {
            $record = InventoryRecord::withoutGlobalScope('inventory')->find($recordId);
            $old = $log->old_values ?? [];
            $new = $log->new_values ?? [];
            if (! $record) {
                $skipped[] = "#{$recordId}: registrazione non più esistente.";
                continue;
            }
            $now = ['warehouse_id' => $record->warehouse_id, 'area_id' => $record->area_id, 'position_id' => $record->position_id];
            $was = ['warehouse_id' => $old['warehouse_id'] ?? null, 'area_id' => $old['area_id'] ?? null, 'position_id' => $old['position_id'] ?? null];
            $moved = ['warehouse_id' => $new['warehouse_id'] ?? null, 'area_id' => $new['area_id'] ?? null, 'position_id' => $new['position_id'] ?? null];
            if ($now == $was) {
                $already++;
                continue;
            }
            if ($now != $moved) {
                $skipped[] = "#{$recordId} ({$record->article_code}): modificata di nuovo dopo lo spostamento, la lascio com'è.";
                continue;
            }
            if (! Warehouse::find($was['warehouse_id']) || ($was['area_id'] && ! Area::find($was['area_id']))
                || ($was['position_id'] && ! Position::find($was['position_id']))) {
                $skipped[] = "#{$recordId} ({$record->article_code}): il magazzino, l'area o la postazione di prima non esiste più.";
                continue;
            }
            $toRestore[] = compact('record', 'log', 'was', 'old', 'new');
        }

        $summary = collect($toRestore)->groupBy(fn($r) => ($r['new']['warehouse_name'] ?? '?') . ' / ' . ($r['new']['area_name'] ?? '?')
            . '  ->  ' . ($r['old']['warehouse_name'] ?? '?') . ' / ' . ($r['old']['area_name'] ?? '?'));
        $this->table(['Da (ora)  ->  A (com\'era prima)', 'Registrazioni'],
            $summary->map(fn($items, $k) => [$k, $items->count()])->values()->all());
        if ($already) {
            $this->line("{$already} registrazioni sono già al loro posto originale.");
        }
        foreach ($skipped as $msg) {
            $this->warn($msg);
        }

        $total = count($toRestore);
        if ($total === 0) {
            $this->info('Niente da ripristinare.');
            return self::SUCCESS;
        }
        if (! $this->option('conferma')) {
            $this->newLine();
            $this->warn("ANTEPRIMA: {$total} registrazioni verrebbero riportate dove erano. Niente è stato modificato.");
            $this->line('Per eseguire, rilancia lo stesso comando aggiungendo --conferma');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($toRestore) {
            foreach ($toRestore as $r) {
                $r['record']->update($r['was']);
                ActivityLog::create([
                    'inventory_id' => $r['log']->inventory_id ?? $r['record']->inventory_id,
                    'user_id'      => $r['log']->user_id,
                    'action'       => 'admin_edit',
                    'subject_type' => 'InventoryRecord',
                    'subject_id'   => $r['record']->id,
                    'old_values'   => $r['new'],
                    'new_values'   => $r['old'],
                    'description'  => "Annullato spostamento registrazione #{$r['record']->id} articolo {$r['record']->article_code}",
                ]);
            }
        });

        $this->newLine();
        $this->info("Fatto: {$total} registrazioni riportate dove erano.");
        return self::SUCCESS;
    }
}
