<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Creates user accounts from an Excel file, one row per user.
 *
 * Columns are found by header name: "Nome utente" and "Password" are required;
 * the name comes from "Nome completo (in app)", or "Nome" + "Cognome".
 * "Ruolo" is optional (empty = Operatore). Existing users are never changed.
 */
class UserImportService
{
    public const TEMPLATE_HEADERS = ['Nome', 'Cognome', 'Nome completo (in app)', 'Nome utente', 'Password', 'Ruolo'];

    public const ROLES = [
        'operatore'      => 'operator',
        'operator'       => 'operator',
        'backoffice'     => 'backoffice',
        'visualizzatore' => 'viewer',
        'viewer'         => 'viewer',
        'qualità'        => 'quality',
        'qualita'        => 'quality',
        'quality'        => 'quality',
        'admin'          => 'admin',
        'amministratore' => 'admin',
    ];

    public const ROLE_LABELS = [
        'operator' => 'Operatore', 'backoffice' => 'Backoffice', 'viewer' => 'Visualizzatore', 'quality' => 'Qualità', 'admin' => 'Admin',
    ];

    /** Header aliases (lowercase) => field */
    private const COLUMNS = [
        'nome completo (in app)' => 'full_name',
        'nome completo'          => 'full_name',
        'nome utente'            => 'username',
        'username'               => 'username',
        'utente'                 => 'username',
        'password'               => 'password',
        'nome'                   => 'first_name',
        'cognome'                => 'last_name',
        'ruolo'                  => 'role',
    ];

    public function template(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setCreator('Samuele Attinà')->setCompany('Inventario — creata e sviluppata da Samuele Attinà');
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Utenti');
        $sheet->fromArray(self::TEMPLATE_HEADERS, null, 'A1');
        foreach (['Mario', 'Rossi', 'Mario Rossi', 'mario.rossi', 'Password1!', 'Operatore'] as $i => $v) {
            $sheet->setCellValueExplicit([$i + 1, 2], $v, DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:F1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1A2E4A']],
        ]);
        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setWidth(24);
        }
        return $spreadsheet;
    }

    /**
     * Read the file and check every row; nothing is saved.
     * Passwords are hashed here, so the preview kept in the session holds no plain password.
     *
     * @return array{rows: array<int, array>, errors: string[]}
     */
    public function preview(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();

        // Header row: the first row that names the username column
        $columns = null;
        $headerIndex = null;
        foreach (array_slice($rows, 0, 10, true) as $index => $row) {
            $found = [];
            foreach ($row as $i => $h) {
                $field = self::COLUMNS[mb_strtolower(trim((string) $h))] ?? null;
                if ($field && ! isset($found[$field])) {
                    $found[$field] = $i;
                }
            }
            if (isset($found['username'])) {
                $columns = $found;
                $headerIndex = $index;
                break;
            }
        }
        if ($columns === null) {
            return ['rows' => [], 'errors' => ['Nel file manca la colonna "Nome utente" (riga di intestazione).']];
        }
        if (! isset($columns['password'])) {
            return ['rows' => [], 'errors' => ['Nel file manca la colonna "Password".']];
        }
        if (! isset($columns['full_name']) && ! isset($columns['first_name']) && ! isset($columns['last_name'])) {
            return ['rows' => [], 'errors' => ['Nel file manca la colonna "Nome completo (in app)" oppure "Nome" e "Cognome".']];
        }

        $cell = fn(array $row, string $field) => isset($columns[$field])
            ? trim(preg_replace('/\s+/u', ' ', (string) ($row[$columns[$field]] ?? '')))
            : '';

        // Usernames already taken (deleted users have a renamed username, so theirs are free)
        $taken = User::withTrashed()->pluck('username')->map(fn($u) => mb_strtolower($u))->flip();

        $result = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            if ($index <= $headerIndex) {
                continue;
            }
            $username = $cell($row, 'username');
            $password = isset($columns['password']) ? (string) ($row[$columns['password']] ?? '') : '';
            $name = $cell($row, 'full_name') ?: trim($cell($row, 'first_name') . ' ' . $cell($row, 'last_name'));
            $roleText = $cell($row, 'role');

            if ($username === '' && trim($password) === '' && $name === '') {
                continue; // empty row
            }

            $role = $roleText === '' ? 'operator' : (self::ROLES[mb_strtolower($roleText)] ?? null);
            $key = mb_strtolower($username);

            $problem = null;
            $status = 'error';
            if ($username === '') {
                $problem = 'Nome utente mancante';
            } elseif (preg_match('/\s/u', $username)) {
                $problem = 'Il nome utente non può contenere spazi';
            } elseif (mb_strlen($username) > 255) {
                $problem = 'Nome utente troppo lungo';
            } elseif (isset($seen[$key])) {
                $problem = "Nome utente ripetuto nel file (riga {$seen[$key]})";
            } elseif (isset($taken[$key])) {
                $status = 'exists';
                $problem = 'Esiste già: non viene modificato';
            } elseif ($name === '') {
                $problem = 'Nome mancante';
            } elseif (mb_strlen($password) < 6) {
                $problem = $password === '' ? 'Password mancante' : 'Password troppo corta (minimo 6 caratteri)';
            } elseif ($role === null) {
                $problem = "Ruolo \"{$roleText}\" non valido (Operatore, Backoffice, Visualizzatore, Qualità, Admin)";
            } else {
                $status = 'new';
            }
            if ($username !== '' && ! isset($seen[$key])) {
                $seen[$key] = $index + 1;
            }

            $result[] = [
                'line'     => $index + 1,
                'name'     => mb_substr($name, 0, 255),
                'username' => $username,
                'role'     => $role ?? 'operator',
                'password' => $status === 'new' ? Hash::make($password) : null,
                'status'   => $status,
                'problem'  => $problem,
            ];
        }

        return ['rows' => $result, 'errors' => $result ? [] : ['Il file non contiene utenti.']];
    }

    /** Create the rows marked "new"; a username taken in the meantime is skipped */
    public function apply(array $rows): array
    {
        $created = $skipped = 0;
        DB::transaction(function () use ($rows, &$created, &$skipped) {
            foreach ($rows as $row) {
                if ($row['status'] !== 'new') {
                    continue;
                }
                if (User::withTrashed()->where('username', $row['username'])->exists()) {
                    $skipped++;
                    continue;
                }
                $user = new User();
                $user->forceFill([
                    'name'     => $row['name'],
                    'username' => $row['username'],
                    'password' => $row['password'], // already hashed
                    'role'     => $row['role'],
                    'active'   => true,
                ])->save();
                $created++;
            }
        });

        return ['created' => $created, 'skipped' => $skipped];
    }
}
