<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InventoryRecord;
use App\Services\OfflineDataService;

/** Admin page: state of the offline data copy and a check that offline lookups match the live ones */
class OfflineCheckController extends Controller
{
    public function index(OfflineDataService $data)
    {
        $manifest = $data->manifest();
        $lastRun = $data->lastRun();
        $offlineToday = InventoryRecord::where('saved_offline', true)->whereDate('created_at', today())->count();
        $offlineTotal = InventoryRecord::where('saved_offline', true)->count();

        return view('admin.offline.index', compact('manifest', 'lastRun', 'offlineToday', 'offlineTotal'));
    }

    public function sample(OfflineDataService $data)
    {
        return response()->json($data->sampleInputs((int) min(100, max(5, (int) request('n', 40)))));
    }
}
