<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;

class UserController extends Controller
{
    public function index()
    {
        $users = User::orderBy('name')->get();
        return view('admin.users.index', compact('users'));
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

    public function destroy(User $user)
    {
        if ($user->id === Auth::id()) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Non puoi eliminare il tuo account.');
        }

        try {
            $user->delete();
        } catch (QueryException $e) {
            return redirect()->route('admin.users.index')
                ->with('error', "Impossibile eliminare l'utente: ha registrazioni o log associati. Disattivalo invece di eliminarlo.");
        }

        return redirect()->route('admin.users.index')
            ->with('success', 'Utente eliminato con successo.');
    }

    public function importForm()
    {
        abort_unless(Auth::user()->isSuperAdmin(), 403);

        return view('admin.users.import', ['report' => session('import_report')]);
    }

    /**
     * Bulk-create operator accounts from an Excel file.
     * Expected headers (row 1): Nome, Cognome, Nome completo (in app), Nome utente, Password.
     * Existing users are never modified: duplicates are skipped and reported.
     */
    public function import(Request $request)
    {
        abort_unless(Auth::user()->isSuperAdmin(), 403);

        $request->validate([
            'file' => 'required|file|mimes:xlsx',
        ], [
            'file.required' => 'Seleziona un file Excel.',
            'file.mimes'    => 'Il file deve essere in formato Excel (.xlsx).',
        ]);

        $dryRun = $request->boolean('dry_run');

        $path   = $request->file('file')->getRealPath();
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        // formatData = false: keep raw cell values (e.g. numeric passwords stay unformatted)
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $header = array_map(
            fn ($h) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $h))),
            array_shift($rows) ?? []
        );
        $col = fn (string $name) => ($i = array_search($name, $header, true)) === false ? null : $i;

        $cFullName = $col('nome completo (in app)');
        $cNome     = $col('nome');
        $cCognome  = $col('cognome');
        $cUsername = $col('nome utente');
        $cPassword = $col('password');

        $missing = [];
        if ($cUsername === null) $missing[] = 'Nome utente';
        if ($cPassword === null) $missing[] = 'Password';
        if ($cFullName === null && $cNome === null && $cCognome === null) {
            $missing[] = 'Nome completo (in app) oppure Nome/Cognome';
        }
        if ($missing) {
            return back()->with('error', 'Colonne mancanti nel file: ' . implode(', ', $missing) . '.');
        }

        // Usernames already taken (case-insensitive), including soft-deleted users if the model supports it.
        $query = User::query();
        if (in_array(SoftDeletes::class, class_uses_recursive(User::class), true)) {
            $query->withTrashed();
        }
        $taken = array_fill_keys(
            $query->pluck('username')->map(fn ($u) => mb_strtolower(trim($u)))->all(),
            true
        );

        $cell = fn (array $row, ?int $i) => $i === null ? '' : trim((string) ($row[$i] ?? ''));

        $toCreate = [];
        $skipped  = [];
        $errors   = [];

        foreach ($rows as $idx => $row) {
            $rowNumber = $idx + 2; // header is row 1

            if (implode('', array_map(fn ($v) => trim((string) $v), $row)) === '') {
                continue; // blank row
            }

            $name = $cell($row, $cFullName);
            if ($name === '') {
                $name = trim($cell($row, $cNome) . ' ' . $cell($row, $cCognome));
            }
            $username = mb_strtolower($cell($row, $cUsername));
            $password = $cell($row, $cPassword);

            $rowErrors = [];
            if ($name === '')              $rowErrors[] = 'nome mancante';
            elseif (mb_strlen($name) > 255) $rowErrors[] = 'nome troppo lungo';
            if ($username === '')              $rowErrors[] = 'nome utente mancante';
            elseif (mb_strlen($username) > 255) $rowErrors[] = 'nome utente troppo lungo';
            elseif (preg_match('/\s/u', $username)) $rowErrors[] = 'il nome utente non può contenere spazi';
            if (mb_strlen($password) < 6)  $rowErrors[] = 'password mancante o troppo corta (min. 6 caratteri)';

            if ($rowErrors) {
                $errors[] = ['row' => $rowNumber, 'username' => $username, 'messages' => $rowErrors];
                continue;
            }

            if (isset($taken[$username])) {
                $skipped[] = [
                    'row'      => $rowNumber,
                    'username' => $username,
                    'reason'   => isset($toCreate[$username])
                        ? 'nome utente duplicato nel file'
                        : 'nome utente già esistente',
                ];
                continue;
            }

            $taken[$username]    = true;
            $toCreate[$username] = ['row' => $rowNumber, 'name' => $name, 'username' => $username, 'password' => $password];
        }

        if (! $dryRun && $toCreate) {
            DB::transaction(function () use ($toCreate, $skipped, $errors) {
                foreach ($toCreate as $data) {
                    User::create([
                        'name'     => $data['name'],
                        'username' => $data['username'],
                        'password' => Hash::make($data['password']),
                        'role'     => 'operator',
                        'active'   => true,
                    ]);
                }

                ActivityLog::create([
                    'user_id'      => Auth::id(),
                    'action'       => 'users_import',
                    'subject_type' => 'User',
                    'new_values'   => [
                        'created'  => array_keys($toCreate),
                        'skipped'  => array_column($skipped, 'username'),
                        'errors'   => count($errors),
                    ],
                    'description'  => sprintf(
                        'Importazione utenti da Excel: %d creati, %d saltati, %d errori.',
                        count($toCreate), count($skipped), count($errors)
                    ),
                ]);
            });
        }

        $report = [
            'dry_run' => $dryRun,
            'created' => array_values(array_map(
                fn ($d) => ['row' => $d['row'], 'name' => $d['name'], 'username' => $d['username']],
                $toCreate
            )),
            'skipped' => $skipped,
            'errors'  => $errors,
        ];

        return redirect()->route('admin.users.import')->with('import_report', $report);
    }
}
