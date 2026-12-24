<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\InventoryRecord;
use App\Models\Position;
use App\Models\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Undoes inventario:sposta-registrazioni: puts each moved record back in the warehouse / area / position
 * saved in the activity log. By default only the latest move not undone yet; --tutti undoes them all,
 * newest first. Records changed again after the move are left alone and listed.
 * Without --conferma it only shows what would change.
 */
class UndoMoveInventoryRecords extends Command
{
    protected $signature = 'inventario:annulla-spostamento
        {--tutti : Annulla tutti gli spostamenti non ancora annullati, dal più recente}
        {--conferma : Esegue il ripristino (senza: solo anteprima)}';

    protected $description = 'Riporta le registrazioni spostate con inventario:sposta-registrazioni dove erano prima';

    public function handle(): int
    {
        $logs = fn(string $like) => ActivityLog::withoutGlobalScope('inventory')
            ->where('action', 'admin_edit')->where('subject_type', 'InventoryRecord')
            ->where('description', 'like', $like)->orderBy('id')->get();

        $moves = $logs('Spostamento registrazione #%');
        // Moves already undone: each "Annullato spostamento" log names the move it undid
        $undone = $logs('Annullato spostamento registrazione #%')
            ->map(fn($l) => ($l->new_values ?? [])['annulla_log'] ?? null)->filter()->flip();
        $moves = $moves->reject(fn($m) => isset($undone[$m->id]));

        if ($moves->isEmpty()) {
            $this->info('Nessuno spostamento da annullare.');
            return self::SUCCESS;
        }

        // One run of inventario:sposta-registrazioni = one batch (the first runs have none: "primo")
        $batchOf = fn($log) => (string) (($log->new_values ?? [])['batch'] ?? 'primo');
        $batches = $moves->groupBy($batchOf)->sortByDesc(fn($g) => $g->max('id'));
        $this->table(['Spostamento non annullato', 'Data', 'Registrazioni'], $batches->map(fn($g, $b) => [
            $b, $g->first()->created_at?->format('d/m/Y H:i'), $g->count(),
        ])->values()->all());

        if (! $this->option('tutti')) {
            $batches = $batches->take(1);
            if ($moves->groupBy($batchOf)->count() > 1) {
                $this->line('Annullo solo il più recente. Per annullarli tutti: --tutti');
            }
        }

        $total = 0;
        foreach ($batches as $batch => $batchLogs) {
            $this->newLine();
            $this->info("Spostamento {$batch} del " . $batchLogs->first()->created_at?->format('d/m/Y H:i') . ':');
            $total += $this->undoBatch($batchLogs);
        }

        if (! $this->option('conferma')) {
            $this->newLine();
            $this->warn("ANTEPRIMA: {$total} registrazioni verrebbero riportate dove erano. Niente è stato modificato.");
            $this->line('Per eseguire, rilancia lo stesso comando aggiungendo --conferma');
        } else {
            $this->newLine();
            $this->info("Fatto: {$total} registrazioni riportate dove erano.");
        }
        return self::SUCCESS;
    }

    /** Restores (or, without --conferma, lists) the records of one batch. Returns how many. */
    private function undoBatch(Collection $batchLogs): int
    {
        $toRestore = [];
        $skipped = [];
        $already = 0;
        $fields = fn(array $v) => ['warehouse_id' => $v['warehouse_id'] ?? null, 'area_id' => $v['area_id'] ?? null, 'position_id' => $v['position_id'] ?? null];

        foreach ($batchLogs->keyBy('subject_id') as $recordId => $log) {
            $record = InventoryRecord::withoutGlobalScope('inventory')->find($recordId);
            $old = $log->old_values ?? [];
            $new = $log->new_values ?? [];
            if (! $record) {
                $skipped[] = "#{$recordId}: registrazione non più esistente.";
                continue;
            }
            $now = ['warehouse_id' => $record->warehouse_id, 'area_id' => $record->area_id, 'position_id' => $record->position_id];
            $was = $fields($old);
            if ($now == $was) {
                $already++;
                continue;
            }
            // Without --conferma a later batch is not really undone: compare with what it would leave
            if ($now != $fields($new) && ! (! $this->option('conferma') && $this->option('tutti'))) {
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

        $summary = collect($toRestore)->groupBy(fn($r) => ($r['new']['warehouse_name'] ?? '?') . ' / ' . ($r['new']['area_name'] ?? '(nessuna area)')
            . '  ->  ' . ($r['old']['warehouse_name'] ?? '?') . ' / ' . ($r['old']['area_name'] ?? '(nessuna area)'));
        $this->table(['Da (ora)  ->  A (com\'era prima)', 'Registrazioni'],
            $summary->map(fn($items, $k) => [$k, $items->count()])->values()->all());
        if ($already) {
            $this->line("{$already} registrazioni sono già al loro posto originale.");
        }
        foreach ($skipped as $msg) {
            $this->warn($msg);
        }

        if ($this->option('conferma') && $toRestore) {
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
                        'new_values'   => $r['old'] + ['annulla_log' => $r['log']->id],
                        'description'  => "Annullato spostamento registrazione #{$r['record']->id} articolo {$r['record']->article_code}",
                    ]);
                }
            });
        }
        return count($toRestore);
    }
}
