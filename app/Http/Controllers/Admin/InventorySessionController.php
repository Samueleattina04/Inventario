<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Inventory sessions: start a new inventory, rename one, choose which one the admin pages show.
 * Operators always record into the active inventory.
 */
class InventorySessionController extends Controller
{
    /** Show another inventory in the admin / viewer pages (the active one is not changed) */
    public function view(Request $request, Inventory $inventory)
    {
        $user = $request->user();
        abort_unless($user->isAdminOrBackoffice() || $user->isViewer(), 403);

        $request->session()->put(Inventory::SESSION_KEY, $inventory->id);

        return back()->with('success', "Stai visualizzando: {$inventory->name}.");
    }

    /** Start a new inventory: it becomes the active one, the previous one is closed */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:inventories,name',
        ], [
            'name.required' => 'Inserisci il nome del nuovo inventario.',
            'name.unique'   => 'Esiste già un inventario con questo nome.',
        ]);

        $inventory = DB::transaction(function () use ($data) {
            Inventory::where('active', true)->update(['active' => false, 'closed_at' => now()]);
            return Inventory::create([
                'name'       => $data['name'],
                'active'     => true,
                'started_at' => now(),
            ]);
        });

        $request->session()->put(Inventory::SESSION_KEY, $inventory->id);

        return redirect()->route('admin.dashboard')
            ->with('success', "Avviato il nuovo inventario \"{$inventory->name}\": da ora gli operatori registrano qui.");
    }

    public function update(Request $request, Inventory $inventory)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:inventories,name,' . $inventory->id,
        ], [
            'name.required' => 'Il nome è obbligatorio.',
            'name.unique'   => 'Esiste già un inventario con questo nome.',
        ]);

        $inventory->update($data);

        return back()->with('success', 'Nome inventario aggiornato.');
    }

    /** Make a closed inventory the active one again (e.g. a new one was started by mistake) */
    public function activate(Request $request, Inventory $inventory)
    {
        if (! $inventory->active) {
            DB::transaction(function () use ($inventory) {
                Inventory::where('active', true)->update(['active' => false, 'closed_at' => now()]);
                $inventory->update(['active' => true, 'closed_at' => null]);
            });
        }

        $request->session()->put(Inventory::SESSION_KEY, $inventory->id);

        return redirect()->route('admin.dashboard')
            ->with('success', "\"{$inventory->name}\" è di nuovo l'inventario attivo: gli operatori registrano qui.");
    }
}
