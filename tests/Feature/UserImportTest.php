<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class UserImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['#', 'Nome', 'Cognome', 'Nome completo (in app)', 'Nome utente', 'Password', 'Note'];

    private function superAdmin(): User
    {
        return User::factory()->create(['username' => 'admin', 'role' => 'admin']);
    }

    private function makeXlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([self::HEADER], $rows), null, 'A1', true);

        $path = tempnam(sys_get_temp_dir(), 'usr') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile(
            $path, 'operatori.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null, true
        );
    }

    public function test_superadmin_imports_users_and_skips_duplicates(): void
    {
        $admin = $this->superAdmin();
        $existing = User::factory()->create([
            'name' => 'Già Presente', 'username' => 'mario.rossi', 'role' => 'backoffice',
        ]);
        $existingHash = $existing->password;

        $file = $this->makeXlsx([
            [1, 'Luca', 'Bianchi', 'Luca B.', '  Luca.Bianchi ', 'segreta1', ''],
            [2, 'Anna', 'Verdi', '', 'anna.verdi', 123456, 'numerica'],      // fallback name, numeric password
            [3, 'Mario', 'Rossi', 'Mario R.', 'MARIO.ROSSI', 'altrapass', ''], // already exists
            [4, 'Luca', 'Bis', 'Luca Bis', 'luca.bianchi', 'segreta2', ''],    // duplicate within file
            [5, 'Senza', 'Password', 'Senza P.', 'senza.pw', '', ''],           // error
        ]);

        $response = $this->actingAs($admin)->post(route('admin.users.import.store'), ['file' => $file]);

        $response->assertRedirect(route('admin.users.import'));
        $report = session('import_report');
        $this->assertFalse($report['dry_run']);
        $this->assertSame(['luca.bianchi', 'anna.verdi'], array_column($report['created'], 'username'));
        $this->assertSame(['mario.rossi', 'luca.bianchi'], array_column($report['skipped'], 'username'));
        $this->assertCount(1, $report['errors']);
        $this->assertSame(6, $report['errors'][0]['row']);

        $luca = User::where('username', 'luca.bianchi')->firstOrFail();
        $this->assertSame('Luca B.', $luca->name);
        $this->assertSame('operator', $luca->role);
        $this->assertTrue($luca->active);
        $this->assertTrue(Hash::check('segreta1', $luca->password));

        $anna = User::where('username', 'anna.verdi')->firstOrFail();
        $this->assertSame('Anna Verdi', $anna->name);
        $this->assertTrue(Hash::check('123456', $anna->password));

        // Existing user untouched
        $existing->refresh();
        $this->assertSame('Già Presente', $existing->name);
        $this->assertSame('backoffice', $existing->role);
        $this->assertSame($existingHash, $existing->password);

        $this->assertDatabaseMissing('users', ['username' => 'senza.pw']);
        $this->assertSame(1, ActivityLog::where('action', 'users_import')->count());

        $this->actingAs($admin)->get(route('admin.users.import'))
            ->assertOk()
            ->assertSee('Importazione completata: 2 utenti creati');

        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Importa da Excel');
    }

    public function test_dry_run_creates_nothing(): void
    {
        $admin = $this->superAdmin();
        $file = $this->makeXlsx([[1, 'Luca', 'Bianchi', 'Luca B.', 'luca.bianchi', 'segreta1', '']]);

        $this->actingAs($admin)
            ->post(route('admin.users.import.store'), ['file' => $file, 'dry_run' => '1'])
            ->assertRedirect(route('admin.users.import'));

        $this->assertCount(1, session('import_report')['created']);
        $this->assertDatabaseMissing('users', ['username' => 'luca.bianchi']);
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_non_superadmin_gets_403(): void
    {
        $otherAdmin = User::factory()->create(['username' => 'altro.admin', 'role' => 'admin']);
        $file = $this->makeXlsx([[1, 'Luca', 'Bianchi', 'Luca B.', 'luca.bianchi', 'segreta1', '']]);

        $this->actingAs($otherAdmin)->get(route('admin.users.import'))->assertForbidden();
        $this->actingAs($otherAdmin)
            ->post(route('admin.users.import.store'), ['file' => $file])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['username' => 'luca.bianchi']);
        $this->actingAs($otherAdmin)->get(route('admin.users.index'))->assertDontSee('Importa da Excel');
    }
}
