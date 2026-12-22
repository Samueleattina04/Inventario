<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Position;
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

        $warehouses = Warehouse::with([
                'areas' => fn($q) => $q->orderBy('name'),
                'areas.positions' => fn($q) => $q->orderBy('name'),
            ])
            ->orderBy('name')
            ->get();
        // Natural order: 1-A, 2-A … 10-A
        $natural = fn($items) => $items->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        foreach ($warehouses as $wh) {
            $wh->setRelation('areas', $natural($wh->areas));
            $wh->areas->each(fn($a) => $a->setRelation('positions', $natural($a->positions)));
        }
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

        // Selected ids come as one JSON field (hundreds of checkboxes could exceed max_input_vars)
        $selected = $request->filled('selected')
            ? (array) json_decode((string) $request->input('selected'), true)
            : (array) $request->input('changes', []);
        $done = $service->apply($preview['changes'], array_filter($selected, 'is_string'));
        $request->session()->forget(self::IMPORT_SESSION_KEY);

        $parts = array_filter([
            $done['create_warehouse'] ? "{$done['create_warehouse']} magazzini creati" : null,
            $done['update_warehouse'] ? "{$done['update_warehouse']} magazzini modificati" : null,
            $done['create_area'] ? "{$done['create_area']} aree create" : null,
            $done['update_area'] ? "{$done['update_area']} aree modificate" : null,
            $done['create_position'] ? "{$done['create_position']} postazioni create" : null,
            $done['update_position'] ? "{$done['update_position']} postazioni modificate" : null,
            $done['skipped'] ? "{$done['skipped']} righe saltate (magazzino o area non creati)" : null,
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
            'active'               => 'boolean',
        ]);

        $warehouse->areas()->create([
            'name'                  => $request->name,
            'code'                  => strtoupper($request->code),
            'sides'                 => Position::normalizeSides($request->input('sides', [])),
            'active'                => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.warehouses.index', ['wh' => $warehouse->id])
            ->with('success', 'Area creata con successo.');
    }

    public function updateArea(Request $request, Warehouse $warehouse, Area $area)
    {
        abort_if($area->warehouse_id !== $warehouse->id, 404);

        $request->validate([
            'name'                 => 'required|string|max:255',
            'code'                 => 'required|string|max:50',
            'active'               => 'boolean',
        ]);

        $area->update([
            'name'                  => $request->name,
            'code'                  => strtoupper($request->code),
            'sides'                 => Position::normalizeSides($request->input('sides', [])),
            'active'                => $request->boolean('active'),
        ]);

        return redirect()->route('admin.warehouses.index', ['wh' => $warehouse->id])
            ->with('success', 'Area aggiornata con successo.');
    }

    public function destroyArea(Warehouse $warehouse, Area $area)
    {
        abort_if($area->warehouse_id !== $warehouse->id, 404);
        $area->delete();
        return redirect()->route('admin.warehouses.index', ['wh' => $warehouse->id])
            ->with('success', 'Area eliminata con successo.');
    }

    // ---- Positions (shelves, rows…) inside an area ----

    private function checkArea(Warehouse $warehouse, Area $area, ?Position $position = null): void
    {
        abort_if($area->warehouse_id !== $warehouse->id, 404);
        abort_if($position && $position->area_id !== $area->id, 404);
    }

    public function storePosition(Request $request, Warehouse $warehouse, Area $area)
    {
        $this->checkArea($warehouse, $area);
        $request->validate([
            'name'   => 'required|string|max:255',
            'code'   => 'nullable|string|max:50',
            'active' => 'boolean',
        ]);

        $code = strtoupper(trim((string) $request->code)) ?: Position::nextCode($area->id);
        if ($area->positions()->where('code', $code)->exists()) {
            return back()->with('error', "Nell'area {$area->name} esiste già una postazione con codice {$code}.");
        }

        $area->positions()->create([
            'name'   => trim($request->name),
            'code'   => $code,
            'sides'  => Position::normalizeSides($request->input('sides', [])),
            'active' => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.warehouses.index', ['area' => $area->id])
            ->with('success', 'Postazione creata.');
    }

    public function updatePosition(Request $request, Warehouse $warehouse, Area $area, Position $position)
    {
        $this->checkArea($warehouse, $area, $position);
        $request->validate([
            'name'   => 'required|string|max:255',
            'code'   => 'required|string|max:50',
            'active' => 'boolean',
        ]);

        $code = strtoupper(trim($request->code));
        if ($area->positions()->where('code', $code)->where('id', '!=', $position->id)->exists()) {
            return back()->with('error', "Nell'area {$area->name} esiste già una postazione con codice {$code}.");
        }

        $position->update([
            'name'   => trim($request->name),
            'code'   => $code,
            'sides'  => Position::normalizeSides($request->input('sides', [])),
            'active' => $request->boolean('active'),
        ]);

        return redirect()->route('admin.warehouses.index', ['area' => $area->id])
            ->with('success', 'Postazione aggiornata.');
    }

    public function destroyPosition(Warehouse $warehouse, Area $area, Position $position)
    {
        $this->checkArea($warehouse, $area, $position);

        if ($position->inventoryRecords()->withoutGlobalScope('inventory')->exists()) {
            return redirect()->route('admin.warehouses.index', ['area' => $area->id])
                ->with('error', "La postazione {$position->name} ha delle registrazioni: disattivala invece di eliminarla.");
        }
        $position->delete();

        return redirect()->route('admin.warehouses.index', ['area' => $area->id])
            ->with('success', 'Postazione eliminata.');
    }
}
