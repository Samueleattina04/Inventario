<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\InventoryRecord;
use App\Models\User;
use App\Services\UserImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class UserController extends Controller
{
    private const IMPORT_SESSION_KEY = 'user_import_preview';

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $role   = (string) $request->query('role', '');

        $all = User::orderBy('name')->get();
        $users = $all
            ->when($search !== '', fn($c) => $c->filter(fn($u) =>
                mb_stripos($u->name, $search) !== false || mb_stripos($u->username, $search) !== false))
            ->when($role !== '', fn($c) => $c->where('role', $role))
            ->values();

        $roleCounts = $all->countBy('role');
        $others = $all->filter(fn($u) => $u->username !== 'admin' && $u->id !== Auth::id());
        $toActivate = $others->where('active', false)->count();
        $toDeactivate = $others->where('active', true)->count();

        $recordCounts = InventoryRecord::withoutGlobalScope('inventory')
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        return view('admin.users.index', compact(
            'users', 'recordCounts', 'search', 'role', 'roleCounts', 'toActivate', 'toDeactivate'
        ) + ['total' => $all->count()]);
    }

    /** Empty Excel file with the columns the import expects */
    public function importTemplate(UserImportService $service)
    {
        $spreadsheet = $service->template();

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'modello_utenti.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Read the file and show what would be created; nothing is saved yet */
    public function importPreview(Request $request, UserImportService $service)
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
        $preview['token'] = Str::random(16);
        $request->session()->put(self::IMPORT_SESSION_KEY, $preview);

        return redirect()->route('admin.users.import.show', ['anteprima' => $preview['token']]);
    }

    public function importShow(Request $request)
    {
        $preview = $request->session()->get(self::IMPORT_SESSION_KEY);
        if (! $preview || $preview['token'] !== $request->query('anteprima')) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Anteprima scaduta o già usata: importa di nuovo il file.');
        }

        return view('admin.users.import', ['preview' => $preview, 'roleLabels' => UserImportService::ROLE_LABELS]);
    }

    public function importConfirm(Request $request, UserImportService $service)
    {
        $preview = $request->session()->get(self::IMPORT_SESSION_KEY);
        if (! $preview || $request->input('token') !== $preview['token']) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Anteprima scaduta o già usata: importa di nuovo il file.');
        }
        $request->session()->forget(self::IMPORT_SESSION_KEY);

        $done = $service->apply($preview['rows']);

        if ($done['created']) {
            ActivityLog::create([
                'user_id'      => Auth::id(),
                'action'       => 'user_import',
                'subject_type' => 'User',
                'subject_id'   => null,
                'description'  => "Importati {$done['created']} utenti da Excel ({$preview['file']})",
            ]);
        }

        $message = "Import completato: {$done['created']} utenti creati.";
        if ($done['skipped']) {
            $message .= " {$done['skipped']} saltati perché il nome utente era già stato usato nel frattempo.";
        }

        return redirect()->route('admin.users.index')->with('success', $message);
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
            'role'     => 'required|in:admin,operator,backoffice,viewer,quality',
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
            'role'     => 'required|in:admin,operator,backoffice,viewer,quality',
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
