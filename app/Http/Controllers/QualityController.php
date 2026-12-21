<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Inventory;
use App\Services\QualityLotCheckService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Quality section (role "Qualità" and admins): lot check of the quality Excel file against an inventory.
 * The last uploaded file is kept: the page compares it with the chosen inventory until a new one is uploaded.
 */
class QualityController extends Controller
{
    public function index(Request $request, QualityLotCheckService $service)
    {
        ini_set('memory_limit', '512M');

        $inventories = $this->inventories();
        $inventory = $inventories->firstWhere('id', $request->integer('inventory_id'))
            ?? $inventories->firstWhere('id', Inventory::activeId())
            ?? $inventories->first();

        $latest = $service->latest();
        $result = $latest && $inventory ? $service->compare($latest['lots'], $inventory) : null;

        return view('quality.index', [
            'inventories' => $inventories,
            'selectedId'  => $inventory?->id,
            'inventory'   => $inventory,
            'latest'      => $latest,
            'result'      => $result,
        ]);
    }

    /** Upload a new file: it replaces the previous one */
    public function check(Request $request, QualityLotCheckService $service)
    {
        $request->validate([
            'file'         => 'required|file|mimes:xlsx,xls',
            'inventory_id' => 'nullable|exists:inventories,id',
        ], [
            'file.required'       => 'Seleziona un file Excel.',
            'file.mimes'          => 'Il file deve essere in formato Excel (.xlsx o .xls).',
            'inventory_id.exists' => "L'inventario selezionato non esiste.",
        ]);

        ini_set('memory_limit', '512M');
        @set_time_limit(300);

        $name = $request->file('file')->getClientOriginalName();
        try {
            $data = $service->storeLatest($request->file('file')->getRealPath(), $name, Auth::user()->name);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $inventoryId = $request->integer('inventory_id') ?: Inventory::activeId();
        $units = array_sum(array_column($data['lots'], 'units'));

        ActivityLog::create([
            'inventory_id' => $inventoryId,
            'user_id'      => Auth::id(),
            'action'       => 'quality_check',
            'description'  => sprintf('Caricato il file Qualità "%s": %d lotti, %d unità logistiche.', $name, count($data['lots']), $units),
        ]);

        return redirect()->route('quality.index', ['inventory_id' => $inventoryId])
            ->with('success', "File \"{$name}\" caricato: " . count($data['lots']) . " lotti. Resta questo finché non ne carichi uno nuovo.");
    }

    /** Download the file currently analysed */
    public function download(QualityLotCheckService $service)
    {
        $path = $service->latestOriginalPath();
        $latest = $service->latest();
        abort_unless($path && $latest, 404);

        return response()->download($path, $latest['file_name']);
    }

    private function inventories()
    {
        return Inventory::orderByDesc('started_at')->orderByDesc('id')->get();
    }
}
