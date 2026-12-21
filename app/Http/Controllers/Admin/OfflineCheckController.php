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
        // Reading the samples from Access over the network can take longer than the default 30 s
        @set_time_limit(300);
        try {
            return response()->json($data->sampleInputs((int) min(100, max(5, (int) request('n', 40)))));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }
}
