<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\InventoryRecord;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        $users = User::orderBy('name')->get();
        $recordCounts = InventoryRecord::withoutGlobalScope('inventory')
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        return view('admin.users.index', compact('users', 'recordCounts'));
    }

    public function create()
    {
        return view('admin.users.form', ['user' => null]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users,username',
            'password' => 'required|string|min:6',
            'role'     => 'required|in:admin,operator,backoffice,viewer',
            'active'   => 'boolean',
        ]);

        User::create([
            'name'     => $request->name,
            'username' => $request->username,
            'password' => Hash::make($request->password),
            'role'     => $request->role,
            'active'   => $request->boolean('active', true),
        ]);

        return redirect()->route('admin.users.index')
            ->with('success', 'Utente creato con successo.');
    }

    public function edit(User $user)
    {
        return view('admin.users.form', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'username' => ['required', 'string', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => 'nullable|string|min:6',
            'role'     => 'required|in:admin,operator,backoffice,viewer',
            'active'   => 'boolean',
        ]);

        $data = [
            'name'     => $request->name,
            'username' => $request->username,
            'role'     => $request->role,
            'active'   => $request->boolean('active', true),
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return redirect()->route('admin.users.index')
            ->with('success', 'Utente aggiornato con successo.');
    }

    public function toggleActive(User $user)
    {
        abort_unless(Auth::user()->isSuperAdmin(), 403);

        if ($user->id === Auth::id()) {
            return back()->with('error', 'Non puoi disattivare il tuo account.');
        }

        $user->update(['active' => ! $user->active]);
        $status = $user->active ? 'attivato' : 'disattivato';

        return back()->with('success', "Utente {$user->name} {$status}.");
    }

    /** Activate or deactivate every account at once; the "admin" account always stays active */
    public function bulkActive(Request $request)
    {
        abort_unless(Auth::user()->isSuperAdmin(), 403);

        $request->validate(['action' => 'required|in:activate,deactivate']);
        $activate = $request->input('action') === 'activate';

        $count = User::where('username', '!=', 'admin')
            ->where('id', '!=', Auth::id())
            ->where('active', ! $activate)
            ->update(['active' => $activate]);

        return back()->with('success', $activate
            ? "Attivati {$count} account."
            : "Disattivati {$count} account. L'account admin resta attivo.");
    }

    /**
     * Delete a user. Without records or logs the account is removed; otherwise it is deleted softly:
     * it disappears from the list and cannot log in, while its records keep its name.
     * The username is freed so it can be given to a new account.
     */
    public function destroy(User $user)
    {
        abort_unless(Auth::user()->isSuperAdmin(), 403);

        if ($user->id === Auth::id() || $user->isSuperAdmin()) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Questo account non può essere eliminato.');
        }

        $name = $user->name;
        $records = InventoryRecord::withoutGlobalScope('inventory')->where('user_id', $user->id)->count();
        $logs = ActivityLog::withoutGlobalScope('inventory')->where('user_id', $user->id)->count();

        DB::transaction(function () use ($user, $records, $logs) {
            // Signed out right away
            DB::table('sessions')->where('user_id', $user->id)->delete();

            if ($records === 0 && $logs === 0) {
                $user->forceDelete();
                return;
            }
            $user->forceFill([
                'username'       => mb_substr($user->username, 0, 200) . '#eliminato-' . $user->id,
                'active'         => false,
                'remember_token' => null,
            ])->save();
            $user->delete();
        });

        ActivityLog::create([
            'user_id'      => Auth::id(),
            'action'       => 'user_delete',
            'subject_type' => 'User',
            'subject_id'   => $user->id,
            'description'  => "Eliminato l'utente {$name}" . ($records ? " ({$records} registrazioni mantenute)" : ''),
        ]);

        return redirect()->route('admin.users.index')->with('success', $records
            ? "Utente {$name} eliminato. Le sue {$records} registrazioni restano nell'inventario con il suo nome."
            : "Utente {$name} eliminato.");
    }
}
