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
        {--aree= : Aree di partenza, separate da virgola (senza --area-arrivo: area con lo stesso nome nel magazzino di arrivo; omesso con --area-arrivo: tutte)}
        {--area-arrivo= : Area del magazzino di arrivo in cui mettere tutte le registrazioni}
        {--operatori= : Solo le registrazioni di questi operatori (nomi separati da virgola)}
        {--conferma : Esegue lo spostamento (senza: solo anteprima)}';

    protected $description = 'Sposta le registrazioni di un inventario da un magazzino a un altro (per area e/o per operatore)';

    public function handle(): int
    {
        foreach (['inventario', 'da', 'a'] as $opt) {
            if (blank($this->option($opt))) {
                $this->error("Manca --{$opt}.");
                return self::FAILURE;
            }
        }
        if (blank($this->option('aree')) && blank($this->option('area-arrivo'))) {
            $this->error('Indica --aree oppure --area-arrivo.');
            return self::FAILURE;
        }

        $inventory = $this->findInventory($this->option('inventario'));
        $from = $this->findWarehouse($this->option('da'));
        $to   = $this->findWarehouse($this->option('a'));
        if (! $inventory || ! $from || ! $to) {
            return self::FAILURE;
        }

        $this->info("Inventario: {$inventory->name} (#{$inventory->id})");
        $this->info("Da: {$from->name} ({$from->code})  ->  A: {$to->name} ({$to->code})");
        $this->newLine();

        $problems = [];

        // Operators (by full name or username)
        $users = null;
        if (filled($this->option('operatori'))) {
            $all = User::withTrashed()->get();
            $users = collect();
            foreach (array_filter(array_map('trim', explode(',', $this->option('operatori')))) as $name) {
                $match = $all->filter(fn($u) => self::key($u->name) === self::key($name) || self::key($u->username) === self::key($name));
                if ($match->count() !== 1) {
                    $problems[] = "Operatore \"{$name}\" " . ($match->isEmpty() ? 'non trovato.' : 'ambiguo: ' . $match->map(fn($u) => "{$u->name} ({$u->username})")->implode(', '));
                    continue;
                }
                $users->push($match->first());
            }
        }

        // Single target area, if given
        $fixedDst = null;
        if (filled($this->option('area-arrivo'))) {
            $fixedDst = $this->areaByName($to, $this->option('area-arrivo'));
            if (! $fixedDst) {
                $problems[] = "Area \"{$this->option('area-arrivo')}\" non trovata in {$to->name}: creala prima.";
            }
        }

        // Source areas: the listed ones, or (with --area-arrivo) every record of the warehouse
        $sourceAreaIds = null;
        if (filled($this->option('aree'))) {
            $sourceAreaIds = [];
            foreach (array_filter(array_map('trim', explode(',', $this->option('aree')))) as $areaName) {
                $src = $this->areaByName($from, $areaName);
                if (! $src) {
                    $problems[] = "Area \"{$areaName}\" non trovata in {$from->name}.";
                    continue;
                }
                $sourceAreaIds[] = $src->id;
            }
        }

        $query = InventoryRecord::withoutGlobalScope('inventory')
            ->where('inventory_id', $inventory->id)
            ->where('warehouse_id', $from->id)
            ->with(['position', 'area', 'user'])
            ->orderBy('id');
        if ($sourceAreaIds !== null) {
            $query->whereIn('area_id', $sourceAreaIds ?: [0]);
        }
        $inScope = $query->get();
        $selected = $users ? $inScope->whereIn('user_id', $users->pluck('id')->all())->values() : $inScope;

        // Group by source area, find the target area and positions
        $plan = [];
        foreach ($selected->groupBy(fn($r) => (string) $r->area_id) as $areaId => $records) {
            $src = $records->first()->area;
            $areaName = $src?->name ?? '(nessuna area)';
            $dst = $fixedDst ?? ($src ? $this->areaByName($to, $src->name) : null);
            if (! $dst) {
                if (! $fixedDst && filled($this->option('area-arrivo'))) {
                    continue; // already reported
                }
                $problems[] = "Area \"{$areaName}\" non trovata in {$to->name}: creala prima (stesso nome) o usa --area-arrivo.";
                continue;
            }
            $positionMap = [];
            foreach ($records->pluck('position')->filter()->unique('id') as $pos) {
                $target = Position::where('area_id', $dst->id)->get()
                    ->first(fn($p) => self::key($p->name) === self::key($pos->name));
                if ($target) {
                    $positionMap[$pos->id] = $target;
                } else {
                    $problems[] = "Postazione \"{$pos->name}\" (area {$areaName}) non trovata nell'area {$dst->name} di {$to->name}: creala prima (stesso nome).";
                }
            }
            $plan[] = compact('areaName', 'src', 'dst', 'records', 'positionMap');
        }

        $rows = [];
        foreach ($plan as $p) {
            $rows[] = [$p['areaName'] . ' -> ' . $p['dst']->name, ($p['src']?->code ?? '-') . ' -> ' . $p['dst']->code,
                $p['records']->count(), $p['records']->whereNotNull('position_id')->count()];
        }
        $this->table(['Area (partenza -> arrivo)', 'Codice area', 'Registrazioni', 'di cui con postazione'], $rows);
        if ($users) {
            $this->table(['Operatore', 'Registrazioni'], $users->map(fn($u) => [$u->name, $selected->where('user_id', $u->id)->count()])->all());
            $others = $inScope->whereNotIn('user_id', $users->pluck('id')->all());
            if ($others->isNotEmpty()) {
                $this->line("Restano in {$from->name} " . $others->count() . ' registrazioni di altri operatori: '
                    . $others->groupBy('user_id')->map(fn($g) => ($g->first()->user?->name ?? '?') . ' (' . $g->count() . ')')->implode(', '));
            }
        }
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
        $batch = now()->format('YmdHis');
        DB::transaction(function () use ($plan, $from, $to, $inventory, $userId, $batch) {
            foreach ($plan as $p) {
                foreach ($p['records'] as $record) {
                    $newPosition = $record->position_id ? $p['positionMap'][$record->position_id] : null;
                    $old = [
                        'warehouse_id' => $record->warehouse_id, 'area_id' => $record->area_id, 'position_id' => $record->position_id,
                        'warehouse_name' => $from->name, 'area_name' => $p['src']?->name, 'position_name' => $record->position?->name,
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
                                'batch' => $batch,
                            ],
                            'description'  => "Spostamento registrazione #{$record->id} articolo {$record->article_code} da {$from->name} a {$to->name}",
                        ]);
                    }
                }
            }
        });

        $this->newLine();
        $this->info("Fatto: {$total} registrazioni spostate in {$to->name}. (Per annullare: php artisan inventario:annulla-spostamento)");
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
