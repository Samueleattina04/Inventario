<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\InventoryRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Read-only search of records across every inventory (hidden ones included), plus the deletions
 * in the activity log: to find records an operator says were sent but cannot be seen.
 */
class FindInventoryRecords extends Command
{
    protected $signature = 'inventario:cerca-registrazioni
        {--operatori= : Nomi utente o nomi, separati da virgola}
        {--dal= : Dal giorno (es. 23/12/2026)}
        {--al= : Al giorno compreso (es. 29/12/2026)}
        {--lotti= : Lotti o parti di lotto, separati da virgola (es. 35226284,33926280)}
        {--buchi= : Mostra le pause di almeno N minuti tra una registrazione e la successiva di ogni operatore}
        {--ricevute-dal= : Solo le registrazioni arrivate al server da questo giorno ma fatte nei giorni prima (es. 30/12/2026)}
        {--csv= : Salva l\'elenco completo anche in questo file CSV}
        {--excel= : Salva l\'elenco completo in questo file Excel (es. C:\\inventario\\ricerca.xlsx)}';

    protected $description = 'Cerca registrazioni in tutti gli inventari (anche nascoste) e le eliminazioni, senza modificare niente';

    public function handle(): int
    {
        $users = collect();
        if (filled($this->option('operatori'))) {
            $all = User::withTrashed()->get();
            foreach (array_filter(array_map('trim', explode(',', $this->option('operatori')))) as $name) {
                $key = mb_strtolower($name);
                $match = $all->filter(fn($u) => mb_strtolower($u->username) === $key || mb_strtolower($u->name) === $key);
                if ($match->isEmpty()) {
                    $this->warn("Operatore \"{$name}\" non trovato: lo salto.");
                    continue;
                }
                $users = $users->merge($match);
            }
        }
        $lots = array_filter(array_map('trim', explode(',', (string) $this->option('lotti'))));
        $receivedFrom = $this->option('ricevute-dal') ? $this->day($this->option('ricevute-dal'))?->startOfDay() : null;
        if ($users->isEmpty() && ! $lots && ! $this->option('buchi') && ! $receivedFrom) {
            $this->error('Indica almeno --operatori, --lotti o --buchi.');
            return self::FAILURE;
        }
        $from = $this->option('dal') ? $this->day($this->option('dal'))?->startOfDay() : null;
        $to   = $this->option('al') ? $this->day($this->option('al'))?->endOfDay() : null;

        $query = InventoryRecord::withoutGlobalScope('inventory')
            ->with(['user' => fn($q) => $q->withTrashed(), 'warehouse', 'area', 'position', 'inventory'])
            ->orderBy('created_at');
        if ($users->isNotEmpty()) {
            $query->whereIn('user_id', $users->pluck('id'));
        }
        if ($from) {
            $query->where(fn($q) => $q->where('created_at', '>=', $from)->orWhere('updated_at', '>=', $from));
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }
        if ($lots) {
            $query->where(function ($q) use ($lots) {
                foreach ($lots as $lot) {
                    $q->orWhere('lot', 'like', "%{$lot}%")->orWhere('esolver_lot', 'like', "%{$lot}%");
                }
            });
        }
        if ($receivedFrom) {
            // Sent late from the phone: received from that day, scanned before it
            // (the save in the activity log, not updated_at: an edit or a hide made later must not count)
            $query->whereIn('id', ActivityLog::withoutGlobalScope('inventory')->where('action', 'scan_save')
                    ->where('created_at', '>=', $receivedFrom)->select('subject_id'))
                ->where('created_at', '<', $receivedFrom);
        }
        $records = $query->get();

        $this->info('Registrazioni trovate: ' . $records->count() . ' (tutti gli inventari, nascoste comprese)');

        // Summary: where they are
        $this->table(['Inventario', 'Operatore', 'Giorno', 'Magazzino', 'Area', 'Visibili', 'Nascoste', 'Da offline'],
            $records->groupBy(fn($r) => implode('|', [$r->inventory_id, $r->user_id, $r->created_at?->format('Y-m-d'), $r->warehouse_id, $r->area_id]))
                ->map(function ($g) {
                    $r = $g->first();
                    return [
                        $r->inventory?->name ?? "#{$r->inventory_id}",
                        $r->user?->username ?? '?',
                        $r->created_at?->format('d/m/Y'),
                        $r->warehouse?->name ?? '?',
                        $r->area?->name ?? '-',
                        $g->where('hidden', false)->count(),
                        $g->where('hidden', true)->count(),
                        $g->where('saved_offline', true)->count(),
                    ];
                })->values()->all());

        if ($lots || $records->count() <= 60) {
            $this->table(['ID', 'Inventario', 'Operatore', 'Scansione', 'Ricevuta', 'Magazzino / Area', 'Articolo', 'Lotto', 'Q.tà', 'Nasc.'],
                $records->map(fn($r) => [
                    $r->id, $r->inventory?->name ?? "#{$r->inventory_id}", $r->user?->username,
                    $r->created_at?->format('d/m H:i'), $r->updated_at?->format('d/m H:i'),
                    ($r->warehouse?->name ?? '?') . ' / ' . $r->area_label, $r->article_code,
                    $r->lot, $r->quantity, $r->hidden ? 'SI' : '',
                ])->all());
        } else {
            $this->line('Elenco dettagliato non mostrato (troppe righe): usa --lotti, oppure --csv=C:\\inventario\\ricerca.csv');
        }

        // Pauses in each operator's work: where records may be missing
        if ($gap = (int) $this->option('buchi')) {
            $rows = [];
            foreach ($records->groupBy(fn($r) => $r->user_id . '|' . $r->created_at?->format('Y-m-d')) as $group) {
                $prev = null;
                foreach ($group->sortBy('created_at') as $r) {
                    if ($prev && $prev->created_at->diffInMinutes($r->created_at) >= $gap) {
                        $rows[] = [
                            $r->user?->username, $r->created_at->format('d/m/Y'),
                            $prev->created_at->format('H:i') . '-' . $r->created_at->format('H:i'),
                            (int) $prev->created_at->diffInMinutes($r->created_at) . ' min',
                            ($prev->warehouse?->code ?? '?') . ' ' . ($prev->area?->name ?? '') . ' > ' . ($r->warehouse?->code ?? '?') . ' ' . ($r->area?->name ?? ''),
                        ];
                    }
                    $prev = $r;
                }
            }
            $this->newLine();
            $this->info("Pause di almeno {$gap} minuti tra due registrazioni dello stesso operatore: " . count($rows));
            if ($rows) {
                $this->table(['Operatore', 'Giorno', 'Dalle-alle', 'Durata', 'Magazzino/area prima-dopo'], $rows);
            }
        }

        // Records the server confirmed (activity log) that are no longer in the database
        $saved = ActivityLog::withoutGlobalScope('inventory')->where('action', 'scan_save')
            ->when($users->isNotEmpty(), fn($q) => $q->whereIn('user_id', $users->pluck('id')))
            ->when($from, fn($q) => $q->where('created_at', '>=', $from))
            ->when($lots, fn($q) => $q->where(function ($q) use ($lots) {
                foreach ($lots as $lot) {
                    $q->orWhere('description', 'like', "%{$lot}%");
                }
            }))
            ->get(['id', 'user_id', 'subject_id', 'description', 'created_at']);
        $existing = InventoryRecord::withoutGlobalScope('inventory')
            ->whereIn('id', $saved->pluck('subject_id')->filter()->unique())->pluck('id')->flip();
        $gone = $saved->filter(fn($l) => ! isset($existing[$l->subject_id]));
        $this->newLine();
        $this->info('Salvataggi confermati dal server nel log: ' . $saved->count() . ' — di questi non più presenti: ' . $gone->count());
        if ($gone->isNotEmpty()) {
            $this->table(['Ricevuta', 'Operatore', 'ID', 'Cosa'], $gone->map(fn($l) => [
                $l->created_at?->format('d/m/Y H:i'), User::withTrashed()->find($l->user_id)?->username, $l->subject_id, $l->description,
            ])->all());
        }

        // Deletions in the activity log
        $deletions = ActivityLog::withoutGlobalScope('inventory')->where('action', 'admin_delete')
            ->when($from, fn($q) => $q->where('created_at', '>=', $from))
            ->when($lots, fn($q) => $q->where(function ($q) use ($lots) {
                foreach ($lots as $lot) {
                    $q->orWhere('description', 'like', "%{$lot}%");
                }
            }))
            ->orderBy('id')->get();
        $this->newLine();
        $this->info('Eliminazioni nel log' . ($from ? ' dal ' . $from->format('d/m/Y') : '') . ': ' . $deletions->count());
        if ($deletions->isNotEmpty()) {
            $this->table(['Quando', 'Chi', 'Cosa'], $deletions->map(fn($l) => [
                $l->created_at?->format('d/m/Y H:i'), User::withTrashed()->find($l->user_id)?->username, $l->description,
            ])->all());
        }

        if ($excel = $this->option('excel')) {
            $this->writeExcel($records, $excel);
            $this->info("Excel salvato in {$excel}");
        }

        if ($csv = $this->option('csv')) {
            $fh = fopen($csv, 'w');
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, ['ID', 'Inventario', 'Operatore', 'Scansione', 'Ricevuta', 'Magazzino', 'Area', 'Articolo', 'Descrizione', 'Lotto', 'Quantita', 'Nascosta', 'Offline'], ';');
            foreach ($records as $r) {
                fputcsv($fh, [$r->id, $r->inventory?->name, $r->user?->username, $r->created_at?->format('d/m/Y H:i'), $r->updated_at?->format('d/m/Y H:i'),
                    $r->warehouse?->name, $r->area_label, $r->article_code, $r->description, $r->lot, $r->quantity, $r->hidden ? 'SI' : 'NO', $r->saved_offline ? 'SI' : 'NO'], ';');
            }
            fclose($fh);
            $this->info("Elenco salvato in {$csv}");
        }
        return self::SUCCESS;
    }

    private function writeExcel($records, string $path): void
    {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Registrazioni');
        $headers = ['ID', 'Inventario', 'Operatore', 'Scansione', 'Ricevuta', 'Magazzino', 'Area', 'Postazione', 'Lato',
            'Codice Articolo', 'Descrizione', 'UM', 'Lotto', 'Lotto Esolver', 'Quantità', 'Nascosta', 'Da offline', 'Note'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:R1')->getFont()->setBold(true);
        $row = 2;
        foreach ($records as $r) {
            $values = [
                $r->id, $r->inventory?->name, $r->user?->username,
                $r->created_at?->format('d/m/Y H:i:s'), $r->updated_at?->format('d/m/Y H:i:s'),
                $r->warehouse?->name, $r->area?->name, $r->position?->name, $r->side,
                $r->article_code, $r->description, $r->um, $r->lot, $r->esolver_lot,
                (float) $r->quantity, $r->hidden ? 'SI' : 'NO', $r->saved_offline ? 'SI' : 'NO', $r->notes,
            ];
            foreach ($values as $col => $value) {
                $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1) . $row;
                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValue($cell, $value);
                } else {
                    // Lots and codes stay text (no 7451-35226284 turned into a date or number)
                    $sheet->setCellValueExplicit($cell, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
            $row++;
        }
        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col))->setAutoSize(true);
        }
        $sheet->setAutoFilter('A1:R' . max(1, $row - 1));
        $sheet->freezePane('A2');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    }

    private function day(string $value): ?Carbon
    {
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, trim($value), config('app.timezone'));
            } catch (\Throwable) {
            }
        }
        $this->error("Data \"{$value}\" non valida (usa es. 23/12/2026).");
        return null;
    }
}
