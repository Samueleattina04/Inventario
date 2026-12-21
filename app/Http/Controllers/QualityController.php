<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Inventory;
use App\Services\QualityLotCheckService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Quality section (role "Qualità" and admins): lot check of a quality Excel file against an inventory */
class QualityController extends Controller
{
    public function index()
    {
        return view('quality.index', [
            'inventories' => $this->inventories(),
            'selectedId'  => Inventory::activeId(),
            'result'      => null,
        ]);
    }

    public function check(Request $request, QualityLotCheckService $service)
    {
        $request->validate([
            'file'         => 'required|file|mimes:xlsx,xls',
            'inventory_id' => 'required|exists:inventories,id',
        ], [
            'file.required'         => 'Seleziona un file Excel.',
            'file.mimes'            => 'Il file deve essere in formato Excel (.xlsx o .xls).',
            'inventory_id.required' => "Seleziona l'inventario con cui confrontare il file.",
            'inventory_id.exists'   => "L'inventario selezionato non esiste.",
        ]);

        ini_set('memory_limit', '512M');

        $inventory = Inventory::findOrFail($request->integer('inventory_id'));

        try {
            $fileLots = $service->readFile($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        if (! $fileLots) {
            return back()->withInput()->with('error', 'Il file non contiene lotti.');
        }

        $result = $service->compare($fileLots, $inventory);

        ActivityLog::create([
            'inventory_id' => $inventory->id,
            'user_id'      => Auth::id(),
            'action'       => 'quality_check',
            'description'  => sprintf(
                'Controllo lotti Qualità (%s) su "%s": %d inventariati, %d non inventariati, %d inventariati ma non nel file.',
                $request->file('file')->getClientOriginalName(), $inventory->name,
                count($result['in_both']), count($result['only_file']), count($result['only_inventory'])
            ),
        ]);

        return view('quality.index', [
            'inventories' => $this->inventories(),
            'selectedId'  => $inventory->id,
            'inventory'   => $inventory,
            'fileName'    => $request->file('file')->getClientOriginalName(),
            'result'      => $result,
        ]);
    }

    private function inventories()
    {
        return Inventory::orderByDesc('started_at')->orderByDesc('id')->get();
    }
}
