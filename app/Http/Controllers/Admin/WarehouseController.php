<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Warehouse;
use App\Services\WarehouseImportService;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class WarehouseController extends Controller
{
    public function index(Request $request)
    {
        $importPreview = null;
        if ($request->filled('anteprima')) {
            $stored = $request->session()->get(self::IMPORT_SESSION_KEY);
            if ($stored && $stored['token'] === $request->query('anteprima')) {
                $importPreview = $stored;
            }
        }

        request()->session()->save();

        $warehouses = Warehouse::with(['areas' => fn($q) => $q->orderBy('name')])
            ->orderBy('name')
            ->get();
        return view('admin.warehouses.index', compact('warehouses', 'importPreview'));
    }

    // ---- Excel export / import ----

    private const IMPORT_SESSION_KEY = 'warehouse_import_preview';

    public function export(WarehouseImportService $service)
    {
        $spreadsheet = $service->buildSpreadsheet();
        $filename    = 'magazzini_aree_' . now()->format('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Read the file and show the changes it would make; nothing is saved yet */
    public function importPreview(Request $request, WarehouseImportService $service)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls',
        ], [
            'file.required' => 'Seleziona un file Excel.',
            'file.mimes'    => 'Il file deve essere in formato Excel (.xlsx o .xls).',
        ]);

        try {
            $preview = $service->preview($request->file('file')->getRealPath());
        } catch (\Throwable $e) {
            return back()->with('error', 'Impossibile leggere il file: ' . $e->getMessage());
        }

        $preview['file']  = $request->file('file')->getClientOriginalName();
        $preview['token'] = \Illuminate\Support\Str::random(16);
        $request->session()->put(self::IMPORT_SESSION_KEY, $preview);

        return redirect()->route('admin.warehouses.index', ['anteprima' => $preview['token']]);
    }

    /** Apply the changes left selected in the preview */
    public function importConfirm(Request $request, WarehouseImportService $service)
    {
        $preview = $request->session()->get(self::IMPORT_SESSION_KEY);
        if (! $preview || $request->input('token') !== $preview['token']) {
            return redirect()->route('admin.warehouses.index')
                ->with('error', 'Anteprima scaduta o già usata: importa di nuovo il file.');
        }

        $done = $service->apply($preview['changes'], (array) $request->input('changes', []));
        $request->session()->forget(self::IMPORT_SESSION_KEY);

        $parts = array_filter([
            $done['create_warehouse'] ? "{$done['create_warehouse']} magazzini creati" : null,
            $done['update_warehouse'] ? "{$done['update_warehouse']} magazzini modificati" : null,
            $done['create_area'] ? "{$done['create_area']} aree create" : null,
            $done['update_area'] ? "{$done['update_area']} aree modificate" : null,
            $done['skipped'] ? "{$done['skipped']} aree saltate (magazzino non creato)" : null,
        ]);

        return redirect()->route('admin.warehouses.index')
            ->with('success', $parts ? 'Import completato: ' . implode(', ', $parts) . '.' : 'Import completato: nessuna modifica applicata.');
    }

    public function create()
    {
        return view('admin.warehouses.form', ['warehouse' => null]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'code'     => 'required|string|max:50|unique:warehouses,code',
            'mag_code' => 'nullable|string|max:20',
            'active'   => 'boolean',
        ]);

        Warehouse::create([
            'name'     => $request->name,
            'code'     => strtoupper($request->code),
            'mag_code' => trim($request->mag_code) ?: null,
            'active'   => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Magazzino creato con successo.');
    }

    public function edit(Warehouse $warehouse)
    {
        return view('admin.warehouses.form', compact('warehouse'));
    }

    public function update(Request $request, Warehouse $warehouse)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'code'     => 'required|string|max:50|unique:warehouses,code,' . $warehouse->id,
            'mag_code' => 'nullable|string|max:20',
            'active'   => 'boolean',
        ]);

        $warehouse->update([
            'name'     => $request->name,
            'code'     => strtoupper($request->code),
            'mag_code' => trim($request->mag_code) ?: null,
            'active'   => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Magazzino aggiornato con successo.');
    }

    public function destroy(Warehouse $warehouse)
    {
        $warehouse->delete();
        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Magazzino eliminato con successo.');
    }

    // ---- Area sub-resource ----

    public function storeArea(Request $request, Warehouse $warehouse)
    {
        $request->validate([
            'name'                 => 'required|string|max:255',
            'code'                 => 'required|string|max:50',
            'has_weight_calculator'=> 'boolean',
            'active'               => 'boolean',
        ]);

        $warehouse->areas()->create([
            'name'                  => $request->name,
            'code'                  => strtoupper($request->code),
            'has_weight_calculator' => $request->boolean('has_weight_calculator', false),
            'active'                => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Area creata con successo.');
    }

    public function updateArea(Request $request, Warehouse $warehouse, Area $area)
    {
        abort_if($area->warehouse_id !== $warehouse->id, 404);

        $request->validate([
            'name'                 => 'required|string|max:255',
            'code'                 => 'required|string|max:50',
            'has_weight_calculator'=> 'boolean',
            'active'               => 'boolean',
        ]);

        $area->update([
            'name'                  => $request->name,
            'code'                  => strtoupper($request->code),
            'has_weight_calculator' => $request->boolean('has_weight_calculator'),
            'active'                => $request->boolean('active'),
        ]);

        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Area aggiornata con successo.');
    }

    public function destroyArea(Warehouse $warehouse, Area $area)
    {
        abort_if($area->warehouse_id !== $warehouse->id, 404);
        $area->delete();
        return redirect()->route('admin.warehouses.index')
            ->with('success', 'Area eliminata con successo.');
    }
}
