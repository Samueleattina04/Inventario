<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Inventory;
use App\Models\InventoryRecord;
use App\Models\Position;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Moves the records of one inventory from some areas of a warehouse to the areas
 * with the same name in another warehouse (positions too, by name).
 * Without --conferma it only shows what would change. Each record moved is in the activity log.
 */
class MoveInventoryRecords extends Command
{
    protected $signature = 'inventario:sposta-registrazioni
        {--inventario= : Nome (o id) dell\'inventario}
        {--da= : Nome (o codice) del magazzino di partenza}
        {--a= : Nome (o codice) del magazzino di arrivo}
        {--aree= : Nomi delle aree, separati da virgola (stesso nome nei due magazzini)}
        {--conferma : Esegue lo spostamento (senza: solo anteprima)}';

    protected $description = 'Sposta le registrazioni di un inventario da aree di un magazzino alle aree con lo stesso nome di un altro magazzino';

    public function handle(): int
    {
        foreach (['inventario', 'da', 'a', 'aree'] as $opt) {
            if (blank($this->option($opt))) {
                $this->error("Manca --{$opt}.");
                return self::FAILURE;
            }
        }

        $inventory = $this->findInventory($this->option('inventario'));
        $from = $this->findWarehouse($this->option('da'));
        $to   = $this->findWarehouse($this->option('a'));
        if (! $inventory || ! $from || ! $to) {
            return self::FAILURE;
        }
        if ($from->id === $to->id) {
            $this->error('Il magazzino di partenza e quello di arrivo sono lo stesso.');
            return self::FAILURE;
        }

        $this->info("Inventario: {$inventory->name} (#{$inventory->id})");
        $this->info("Da: {$from->name} ({$from->code})  ->  A: {$to->name} ({$to->code})");
        $this->newLine();

        // Source area → target area with the same name; positions by name
        $plan = [];
        $problems = [];
        foreach (array_filter(array_map('trim', explode(',', $this->option('aree')))) as $areaName) {
            $src = $this->areaByName($from, $areaName);
            $dst = $this->areaByName($to, $areaName);
            if (! $src) {
                $problems[] = "Area \"{$areaName}\" non trovata in {$from->name}.";
                continue;
            }
            if (! $dst) {
                $problems[] = "Area \"{$areaName}\" non trovata in {$to->name}: creala prima (stesso nome).";
                continue;
            }
            $records = InventoryRecord::withoutGlobalScope('inventory')
                ->where('inventory_id', $inventory->id)
                ->where('warehouse_id', $from->id)
                ->where('area_id', $src->id)
                ->with('position')
                ->orderBy('id')
                ->get();

            $positionMap = [];
            foreach ($records->pluck('position')->filter()->unique('id') as $pos) {
                $target = Position::where('area_id', $dst->id)->get()
                    ->first(fn($p) => self::key($p->name) === self::key($pos->name));
                if ($target) {
                    $positionMap[$pos->id] = $target;
                } else {
                    $problems[] = "Postazione \"{$pos->name}\" dell'area {$areaName} non trovata in {$to->name}: creala prima (stesso nome).";
                }
            }
            $plan[] = compact('areaName', 'src', 'dst', 'records', 'positionMap');
        }

        $rows = [];
        foreach ($plan as $p) {
            $rows[] = [$p['areaName'], "{$p['src']->code} -> {$p['dst']->code}", $p['records']->count(),
                $p['records']->whereNotNull('position_id')->count()];
        }
        $this->table(['Area', 'Codice area', 'Registrazioni', 'di cui con postazione'], $rows);
        $total = collect($plan)->sum(fn($p) => $p['records']->count());

        if ($problems) {
            $this->newLine();
            foreach ($problems as $msg) {
                $this->error($msg);
            }
            $this->warn('Niente è stato modificato.');
            return self::FAILURE;
        }
        if ($total === 0) {
            $this->warn('Nessuna registrazione da spostare.');
            return self::SUCCESS;
        }
        if (! $this->option('conferma')) {
            $this->newLine();
            $this->warn("ANTEPRIMA: {$total} registrazioni verrebbero spostate. Niente è stato modificato.");
            $this->line('Per eseguire, rilancia lo stesso comando aggiungendo --conferma');
            return self::SUCCESS;
        }

        $userId = User::where('role', 'admin')->orderBy('id')->value('id');
        DB::transaction(function () use ($plan, $from, $to, $inventory, $userId) {
            foreach ($plan as $p) {
                foreach ($p['records'] as $record) {
                    $newPosition = $record->position_id ? $p['positionMap'][$record->position_id] : null;
                    $old = [
                        'warehouse_id' => $record->warehouse_id, 'area_id' => $record->area_id, 'position_id' => $record->position_id,
                        'warehouse_name' => $from->name, 'area_name' => $p['src']->name, 'position_name' => $record->position?->name,
                    ];
                    $record->update([
                        'warehouse_id' => $to->id,
                        'area_id'      => $p['dst']->id,
                        'position_id'  => $newPosition?->id,
                    ]);
                    if ($userId) {
                        ActivityLog::create([
                            'inventory_id' => $inventory->id,
                            'user_id'      => $userId,
                            'action'       => 'admin_edit',
                            'subject_type' => 'InventoryRecord',
                            'subject_id'   => $record->id,
                            'old_values'   => $old,
                            'new_values'   => [
                                'warehouse_id' => $to->id, 'area_id' => $p['dst']->id, 'position_id' => $newPosition?->id,
                                'warehouse_name' => $to->name, 'area_name' => $p['dst']->name, 'position_name' => $newPosition?->name,
                            ],
                            'description'  => "Spostamento registrazione #{$record->id} articolo {$record->article_code} da {$from->name} a {$to->name}",
                        ]);
                    }
                }
            }
        });

        $this->newLine();
        $this->info("Fatto: {$total} registrazioni spostate in {$to->name}.");
        return self::SUCCESS;
    }

    private function findInventory(string $value): ?Inventory
    {
        $found = Inventory::all()->filter(fn($i) => (string) $i->id === $value || self::key($i->name) === self::key($value));
        if ($found->count() !== 1) {
            $this->error("Inventario \"{$value}\" " . ($found->isEmpty() ? 'non trovato' : 'ambiguo') . '. Inventari: '
                . Inventory::orderBy('id')->get()->map(fn($i) => "{$i->name} (#{$i->id})")->implode(', '));
            return null;
        }
        return $found->first();
    }

    private function findWarehouse(string $value): ?Warehouse
    {
        $v = self::key($value);
        $found = Warehouse::all()->filter(fn($w) => self::key($w->code) === $v || self::key($w->name) === $v);
        if ($found->count() !== 1) {
            $this->error("Magazzino \"{$value}\" " . ($found->isEmpty() ? 'non trovato' : 'ambiguo') . '. Magazzini: '
                . Warehouse::orderBy('name')->get()->map(fn($w) => "{$w->name} ({$w->code})")->implode(', '));
            return null;
        }
        return $found->first();
    }

    private function areaByName(Warehouse $warehouse, string $name): ?Area
    {
        return $warehouse->areas()->get()->first(fn($a) => self::key($a->name) === self::key($name));
    }

    /** Comparison key: case, spaces and accents ignored (the Windows console may pass "Pistì" in another encoding) */
    private static function key(?string $value): string
    {
        $value = \App\Services\ArticleLookupService::utf8($value) ?? '';
        return preg_replace('/\s+/', ' ', mb_strtolower(trim(\Illuminate\Support\Str::ascii($value))));
    }
}
