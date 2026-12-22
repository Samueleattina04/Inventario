<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\InventoryRecord;
use App\Models\Position;
use App\Models\Warehouse;
use App\Services\ArticleLookupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ScanController extends Controller
{
    public function location()
    {
        $warehouses = Warehouse::where('active', true)
            ->with([
                'activeAreas' => fn($q) => $q->orderBy('name'),
                'activeAreas.activePositions' => fn($q) => $q->orderBy('name'),
            ])
            ->orderBy('name')
            ->get();

        return view('scan.location', compact('warehouses'));
    }

    public function selectLocation(Request $request)
    {
        $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'area_id'      => 'nullable|exists:areas,id',
            'position_id'  => 'nullable|exists:positions,id',
            'side'         => 'nullable|string|max:10',
        ]);

        $warehouse = Warehouse::with('activeAreas')->findOrFail($request->warehouse_id);

        $hasAreas = $warehouse->activeAreas->isNotEmpty();

        if ($hasAreas && ! $request->filled('area_id')) {
            return back()->withErrors(['area_id' => 'Seleziona un\'area.'])->withInput();
        }

        $area = null;
        if ($request->filled('area_id')) {
            $area = Area::where('id', $request->area_id)
                ->where('warehouse_id', $request->warehouse_id)
                ->firstOrFail();
        }

        // An area with positions (shelves, rows…) needs one of them
        $position = null;
        if ($area && $area->activePositions()->exists()) {
            if (! $request->filled('position_id')) {
                return back()->withErrors(['position_id' => 'Seleziona una postazione.'])->withInput();
            }
            $position = Position::where('id', $request->position_id)
                ->where('area_id', $area->id)
                ->where('active', true)
                ->firstOrFail();
        }

        // A position with sides (left / centre / right), or an area without positions that has sides, needs one of them
        $side = null;
        $sides = ($position ?? $area)?->sideList() ?? [];
        if ($sides) {
            $side = strtoupper((string) $request->input('side'));
            if (! in_array($side, $sides, true)) {
                return back()->withErrors(['side' => 'Seleziona il lato.'])->withInput();
            }
        }

        session([
            'warehouse_id'   => $warehouse->id,
            'warehouse_name' => $warehouse->name,
            'area_id'        => $area?->id,
            'position_id'    => $position?->id,
            'side'           => $side,
            // Shown as "Area › Postazione › Lato" on the operator screens
            'area_name'      => implode(' › ', array_filter([$area?->name, $position?->name, $side])),
        ]);

        return redirect()->route('scan');
    }

    /** The chosen area got positions after the operator picked it: a position must be chosen first */
    private function missingPosition()
    {
        $areaId = session('area_id');
        if ($areaId && ! session('position_id')
            && Position::where('area_id', $areaId)->where('active', true)->exists()) {
            return redirect()->route('location')
                ->withErrors(['position_id' => 'Quest\'area ora ha delle postazioni: seleziona la postazione in cui ti trovi.']);
        }
        if ($areaId && ! session('side')) {
            $owner = session('position_id') ? Position::find(session('position_id')) : Area::find($areaId);
            if ($owner && $owner->sideList()) {
                return redirect()->route('location')
                    ->withErrors(['side' => 'Ora c\'è da scegliere anche il lato: seleziona il lato in cui ti trovi.']);
            }
        }
        return null;
    }

    public function scanner()
    {
        if (! session('warehouse_id')) {
            return redirect()->route('location');
        }
        if ($redirect = $this->missingPosition()) {
            return $redirect;
        }

        // Everything the page needs to keep working without network (see public/js/offline-store.js)
        $tree = Warehouse::where('active', true)
            ->with([
                'activeAreas' => fn($q) => $q->orderBy('name'),
                'activeAreas.activePositions' => fn($q) => $q->orderBy('name'),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn($w) => [
                'id'    => $w->id,
                'name'  => $w->name,
                'areas' => $w->activeAreas->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn($a) => [
                    'id'        => $a->id,
                    'name'      => $a->name,
                    'sides'     => $a->sideList(),
                    'positions' => $a->activePositions->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn($p) => ['id' => $p->id, 'name' => $p->name, 'sides' => $p->sideList()])->values(),
                ])->values(),
            ])->values();

        $location = [
            'warehouse_id'   => (int) session('warehouse_id'),
            'warehouse_name' => (string) session('warehouse_name'),
            'area_id'        => session('area_id') ? (int) session('area_id') : null,
            'position_id'    => session('position_id') ? (int) session('position_id') : null,
            'side'           => session('side') ?: null,
            'area_label'     => (string) session('area_name'),
        ];

        return view('scan.scanner', [
            'tree'     => $tree,
            'location' => $location,
            'umList'   => $this->umList(),
        ]);
    }

    public function lookupArticle(Request $request)
    {
        $request->validate([
            'lot'       => 'required|string|max:255',
            'scan_type' => 'required|in:qr,barcode,unified',
        ]);

        $result = app(ArticleLookupService::class)->lookup(trim($request->lot));

        return response()->json($result, 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function searchArticles(Request $request)
    {
        $request->validate(['q' => 'required|string|min:2|max:100']);

        $results = app(ArticleLookupService::class)->searchArticles(trim($request->q));

        return response()->json($results, 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function showArticle(Request $request)
    {
        if (! session('warehouse_id')) {
            return redirect()->route('location');
        }
        if ($redirect = $this->missingPosition()) {
            return $redirect;
        }

        $areaId = session('area_id');
        $area   = $areaId ? Area::findOrFail($areaId) : null;

        $umList = $this->umList();

        $data = [
            'article_code'  => $request->query('article_code', ''),
            'description'   => $request->query('description', ''),
            'um'            => $request->query('um', ''),
            'lot'           => $request->query('lot', ''),
            'esolver_lot'   => $request->query('esolver_lot', ''),
            'esolver_article_code' => $request->query('esolver_article_code', ''),
            'expiry_date'   => $request->query('expiry_date', ''),
            'db_source'     => $request->query('db_source', 'not_found'),
            'lot_match'     => filter_var($request->query('lot_match', 'false'), FILTER_VALIDATE_BOOLEAN),
            'area'          => $area,
            'warehouseName' => session('warehouse_name'),
            'areaName'      => session('area_name'),
            'umList'        => $umList,
        ];

        return view('scan.article', $data);
    }

    /** UM suggestions from every inventory, so a new inventory starts with the full list */
    private function umList(): array
    {
        return InventoryRecord::withoutGlobalScope('inventory')->whereNotNull('um')
            ->where('um', '!=', '')
            ->distinct()
            ->orderBy('um')
            ->pluck('um')
            ->toArray();
    }

    public function history(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        $records = \App\Models\InventoryRecord::with(['warehouse', 'area', 'position'])
            ->where('user_id', Auth::id())
            ->when($search !== '', function ($query) use ($search) {
                // Each word must match one of the fields (e.g. "pasta brolo")
                foreach (preg_split('/\s+/', $search) as $word) {
                    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
                    $query->where(function ($q) use ($like) {
                        $q->where('article_code', 'like', $like)
                          ->orWhere('description', 'like', $like)
                          ->orWhere('lot', 'like', $like)
                          ->orWhere('esolver_lot', 'like', $like)
                          ->orWhere('notes', 'like', $like)
                          ->orWhereHas('warehouse', fn($w) => $w->where('name', 'like', $like))
                          ->orWhereHas('area', fn($a) => $a->where('name', 'like', $like))
                          ->orWhereHas('position', fn($p) => $p->where('name', 'like', $like));
                    });
                }
            })
            ->orderByDesc('created_at')
            ->paginate(30)
            ->withQueryString();

        return view('scan.history', compact('records', 'search'));
    }

    public function saveRecord(Request $request)
    {
        if ($request->filled('sample_count')) {
            $request->merge(['sample_count' => (int) str_replace(['.', ',', ' '], '', $request->sample_count)]);
        }

        $request->validate([
            'article_code' => 'required|string|max:255',
            'description'  => 'nullable|string|max:500',
            'um'           => 'nullable|string|max:50',
            'lot'          => 'nullable|string|max:255',
            'esolver_lot'  => 'nullable|string|max:255',
            'esolver_article_code' => 'nullable|string|max:255',
            'expiry_date'  => 'nullable|date',
            'quantity'     => 'required|numeric|min:0',
            'db_source'    => 'nullable|string|max:50',
            'sample_count' => 'nullable|integer|min:1',
            'sample_weight'=> 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'tare'         => 'nullable|numeric|min:0',
            'notes'        => 'nullable|string|max:1000',
        ], [
            'article_code.required' => 'Il codice articolo è obbligatorio.',
            'quantity.required'     => 'La quantità è obbligatoria.',
            'quantity.numeric'      => 'La quantità deve essere un numero.',
            'quantity.min'          => 'La quantità non può essere negativa.',
        ]);

        if (! session('warehouse_id')) {
            return redirect()->route('location');
        }
        $record = InventoryRecord::create([
            'user_id'      => Auth::id(),
            'warehouse_id' => session('warehouse_id'),
            'area_id'      => session('area_id'),
            'position_id'  => session('position_id'),
            'side'         => session('area_id') ? (session('side') ?: null) : null,
            'article_code' => $request->article_code,
            'description'  => $request->description,
            'um'           => $request->um,
            'lot'          => $request->lot,
            'esolver_lot'  => $request->esolver_lot ?: null,
            'esolver_article_code' => $request->esolver_article_code ?: null,
            'expiry_date'  => $request->expiry_date ?: null,
            'quantity'     => InventoryRecord::normalizeQuantity($request->quantity, $request->um, $request->filled('sample_count')),
            'db_source'    => $request->db_source ?? 'not_found',
            'sample_count' => $request->sample_count,
            'sample_weight'=> $request->sample_weight,
            'total_weight' => $request->total_weight,
            'tare'         => $request->tare ?: null,
            'notes'        => $request->notes,
        ]);

        \App\Models\ActivityLog::create([
            'user_id'      => \Auth::id(),
            'action'       => 'scan_save',
            'subject_type' => 'InventoryRecord',
            'subject_id'   => $record->id,
            'description'  => "Scansione articolo {$record->article_code} lotto {$record->lot} qty {$record->quantity}",
        ]);

        return redirect()->route('scan')->with('success', 'Articolo salvato con successo.');
    }
}
