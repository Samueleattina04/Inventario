<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\InventoryRecord;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        request()->session()->save();

        $todayCount = InventoryRecord::where('hidden', false)->whereDate('created_at', today())->count();
        $totalCount = InventoryRecord::where('hidden', false)->count();

        $activeOperators = User::where('role', 'operator')
            ->where('active', true)
            ->count();

        $byWarehouse = Warehouse::withCount(['inventoryRecords' => fn($q) => $q->where('hidden', false)->whereDate('created_at', today())])
            ->orderByDesc('inventory_records_count')
            ->get();

        $lastRecords = InventoryRecord::with(['user', 'warehouse', 'area', 'position'])
            ->where('hidden', false)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $inventories = Inventory::withCount(['records' => fn($q) => $q->where('hidden', false)])
            ->orderByDesc('started_at')->orderByDesc('id')
            ->get();

        return view('admin.dashboard', compact(
            'inventories',
            'todayCount',
            'totalCount',
            'activeOperators',
            'byWarehouse',
            'lastRecords'
        ));
    }

    /** Minutes without requests after which an operator is no longer "online" */
    private const ONLINE_MINUTES = 5;

    /**
     * Active operator accounts with their live state, for the admin dashboard (refreshed every few seconds):
     * online now (from the sessions table), last activity, and today's registrations in the inventory viewed.
     */
    public function activeOperators()
    {
        request()->session()->save();

        $operators = User::where('role', 'operator')->where('active', true)->orderBy('name')->get(['id', 'name', 'username']);
        $ids       = $operators->pluck('id');

        // Last request of each operator (only with database sessions)
        $lastSeen = collect();
        $tracking = config('session.driver') === 'database';
        if ($tracking) {
            try {
                $lastSeen = DB::table(config('session.table', 'sessions'))
                    ->whereIn('user_id', $ids)
                    ->groupBy('user_id')
                    ->selectRaw('user_id, MAX(last_activity) as last_activity')
                    ->pluck('last_activity', 'user_id');
            } catch (\Throwable $e) {
                $tracking = false;
            }
        }

        $today = InventoryRecord::where('hidden', false)->whereDate('created_at', today())
            ->whereIn('user_id', $ids)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as c')
            ->pluck('c', 'user_id');

        $lastRecordIds = InventoryRecord::whereIn('user_id', $ids)
            ->groupBy('user_id')->selectRaw('MAX(id) as id')->pluck('id');
        $lastRecords = InventoryRecord::with(['warehouse', 'area', 'position'])->whereIn('id', $lastRecordIds)->get()->keyBy('user_id');

        $onlineSince = now()->subMinutes(self::ONLINE_MINUTES)->getTimestamp();

        $rows = $operators->map(function ($u) use ($lastSeen, $today, $lastRecords, $onlineSince) {
            $seen = $lastSeen->get($u->id);
            $last = $lastRecords->get($u->id);
            return [
                'name'        => $u->name,
                'username'    => $u->username,
                'online'      => $seen !== null && (int) $seen >= $onlineSince,
                'last_seen'   => $seen ? \Illuminate\Support\Carbon::createFromTimestamp((int) $seen)->timezone(config('app.timezone'))->format('d/m H:i') : null,
                'today_count' => (int) ($today[$u->id] ?? 0),
                'last_record' => $last ? [
                    'when'     => $last->created_at?->format('d/m H:i'),
                    'article'  => $last->article_code,
                    'location' => trim(($last->warehouse?->name ?? '') . ($last->area ? ' / ' . $last->area_label : '')),
                ] : null,
            ];
        })->sortByDesc(fn($r) => [$r['online'], $r['today_count']])->values();

        return response()->json([
            'tracking'       => $tracking,
            'online_minutes' => self::ONLINE_MINUTES,
            'total'          => $rows->count(),
            'online'         => $rows->where('online', true)->count(),
            'operators'      => $rows,
            'updated_at'     => now()->format('H:i:s'),
        ]);
    }

    public function stats()
    {
        request()->session()->save();

        $todayCount = InventoryRecord::where('hidden', false)->whereDate('created_at', today())->count();
        $totalCount = InventoryRecord::where('hidden', false)->count();

        $lastRecords = InventoryRecord::with(['user', 'warehouse', 'area', 'position'])
            ->where('hidden', false)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn($r) => [
                'id'           => $r->id,
                'article_code' => $r->article_code,
                'description'  => $r->description,
                'quantity'     => $r->quantity,
                'operator'     => $r->user?->name,
                'warehouse'    => $r->warehouse?->name,
                'area'         => $r->area_label,
                'created_at'   => $r->created_at?->format('d/m/Y H:i'),
            ]);

        return response()->json([
            'today_count'  => $todayCount,
            'total_count'  => $totalCount,
            'last_records' => $lastRecords,
        ]);
    }
}
