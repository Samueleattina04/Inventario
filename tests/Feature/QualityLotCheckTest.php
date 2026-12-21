<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Inventory;
use App\Models\InventoryRecord;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class QualityLotCheckTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['Lotto', 'Unità logistica', 'Safety', 'Motivo sintetico', 'Giudizio', 'Articolo', 'Descrizione', 'Magazzino', 'SaldoMag lotto kg', 'Motivo safety (valori e fonti)', 'Nota giudizio', 'Extra/Normal', 'Aflatossina B1'];

    protected function tearDown(): void
    {
        // The last uploaded file is kept on disk: do not leave it to the next test
        foreach (glob(storage_path('app/quality/latest.*')) as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function qualityFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        // Like the real export: a summary sheet first, the lot table after it
        $spreadsheet->getActiveSheet()->setTitle('Riepilogo')->fromArray([['Riepilogo'], ['Safety', 'Unità']]);
        $sheet = $spreadsheet->createSheet()->setTitle('Tabella per unità');
        $sheet->fromArray(array_merge([self::HEADER], $rows), null, 'A1', true);

        $path = tempnam(sys_get_temp_dir(), 'qlt') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'Safety_per_Unit.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function record(Inventory $inventory, array $attrs): InventoryRecord
    {
        static $user, $warehouse;
        $user      ??= User::factory()->create();
        $warehouse ??= Warehouse::create(['name' => 'Mag Centrale', 'code' => 'MC']);

        return InventoryRecord::withoutGlobalScope('inventory')->create(array_merge([
            'inventory_id' => $inventory->id,
            'user_id'      => $user->id,
            'warehouse_id' => $warehouse->id,
            'article_code' => 'ART',
            'um'           => 'KG',
            'quantity'     => 100,
        ], $attrs));
    }

    public function test_compares_file_lots_with_the_chosen_inventory(): void
    {
        $chosen = Inventory::active();
        $other  = Inventory::create(['name' => 'Inventario 2025', 'active' => false]);

        $this->record($chosen, ['lot' => 'OMNI-1', 'esolver_lot' => '3246-7426281', 'quantity' => 600]);
        $this->record($chosen, ['lot' => 'OMNI-2', 'esolver_lot' => '3246-7426281', 'quantity' => 400]);
        $this->record($chosen, ['lot' => '2620-lv26b ']);                       // OMNI lot, other case/spaces
        $this->record($chosen, ['lot' => 'SOLO-INV', 'article_code' => 'X']);    // not in the file
        $this->record($chosen, ['lot' => 'NASCOSTO', 'hidden' => true]);         // hidden: ignored
        $this->record($other,  ['lot' => 'ALTRO-INV']);                          // other inventory

        $file = $this->qualityFile([
            ['3246-7426281', 'BIG 1', 'Conforme', '', 'Verde', 'BLEND', 'BLEND PISTACCHIO', '64', 30000, '', '', 'Normal', 1.2],
            ['3246-7426281', 'BIG 2', 'Sospetta', 'Aflatossine alte', 'Giallo', 'BLEND', 'BLEND PISTACCHIO', '64', 30000, 'B1 9,5 (lab. X)', 'Da ricontrollare', 'Extra', 9.5],
            ['2620-LV26B', 'unità 1', 'Conforme', '', 'Verde', 'USA', 'PISTACCHIO USA', '43, 42', 22404],
            ['NASCOSTO', 'intero lotto', 'Bloccata', '', 'Rosso', 'B', '', '35', 100],
            ['ALTRO-INV', 'intero lotto', 'Da analizzare', '', 'In attesa', 'C', '', '35', 50],
        ]);

        $quality = User::factory()->create(['role' => 'quality']);
        $response = $this->actingAs($quality)->post(route('quality.check'), [
            'file' => $file, 'inventory_id' => $chosen->id,
        ]);

        $response->assertRedirect(route('quality.index', ['inventory_id' => $chosen->id]));

        // The page analyses the last uploaded file: no need to upload it again
        $response = $this->get(route('quality.index', ['inventory_id' => $chosen->id]))->assertOk();
        $result = $response->viewData('result');

        $this->assertSame(['2620-LV26B', '3246-7426281'], array_column($result['in_both'], 'lot'));
        $this->assertSame(['ALTRO-INV', 'NASCOSTO'], array_column($result['only_file'], 'lot'));
        $this->assertSame(['SOLO-INV'], array_column($result['only_inventory'], 'lot'));

        $blend = $result['in_both'][1];
        $this->assertSame(2, $blend['units']);
        $this->assertSame(['Sospetta' => 1, 'Conforme' => 1], $blend['safety']);
        $this->assertSame(2, $blend['inventory']['records']);
        $this->assertEqualsWithDelta(1000, $blend['inventory']['qty']['KG'], 0.001);
        $this->assertSame(['OMNI-1', 'OMNI-2'], $blend['inventory']['omni_lots']);

        $response->assertSee('Nel file ma non inventariati')->assertSee('3246-7426281')->assertSee('Safety_per_Unit.xlsx')
            ->assertDontSee('Registr.');

        // Details of every logistic unit, worst first, with every value of the file
        $this->assertSame(['BIG 2', 'BIG 1'], array_column($blend['details'], 'unit'));
        $big2 = $blend['details'][0]['fields'];
        $this->assertSame(['Unità logistica', 'Safety', 'Motivo sintetico', 'Motivo safety (valori e fonti)', 'Giudizio',
            'Nota giudizio', 'Extra/Normal', 'Articolo', 'Descrizione', 'Magazzino', 'SaldoMag lotto kg', 'Aflatossina B1'], array_keys($big2));
        $response->assertSee('B1 9,5 (lab. X)')->assertSee('Da ricontrollare')->assertSee('Aflatossina B1')
            ->assertSee('Giudizio: Giallo')->assertSee('<option value="giallo">Giallo (1)</option>', false);

        // Another inventory, same file
        $this->get(route('quality.index', ['inventory_id' => $other->id]))->assertOk()
            ->assertViewHas('result', fn ($r) => array_column($r['in_both'], 'lot') === ['ALTRO-INV']);
        $this->get(route('quality.download'))->assertOk();
        $this->assertSame(1, ActivityLog::withoutGlobalScopes()->where('action', 'quality_check')->count());
    }

    public function test_file_without_lot_column_is_rejected(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([['Articolo', 'Quantità'], ['A', 1]]);
        $path = tempnam(sys_get_temp_dir(), 'qlt') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $file = new UploadedFile($path, 'x.xlsx', null, null, true);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->from(route('quality.index'))
            ->post(route('quality.check'), ['file' => $file, 'inventory_id' => Inventory::activeId()])
            ->assertRedirect(route('quality.index'))
            ->assertSessionHas('error');
    }

    public function test_quality_user_only_reaches_the_quality_section(): void
    {
        $quality = User::factory()->create(['role' => 'quality', 'password' => 'segreta1']);

        $this->post(route('login'), ['username' => $quality->username, 'password' => 'segreta1'])
            ->assertRedirect(route('quality.index'));

        $this->get(route('quality.index'))->assertOk()->assertSee('Controllo lotti Qualità')
            ->assertDontSee(route('admin.dashboard') . '"', false);
        $this->get(route('scan'))->assertRedirect(route('quality.index'));
        $this->get(route('location'))->assertRedirect(route('quality.index'));
        $this->get(route('admin.dashboard'))->assertForbidden();
        $this->get(route('admin.inventory.index'))->assertForbidden();
        $this->get(route('viewer.index'))->assertForbidden();
    }

    public function test_other_roles_cannot_open_the_quality_section(): void
    {
        foreach (['operator', 'backoffice', 'viewer'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('quality.index'))->assertForbidden();
            $this->actingAs($user)->post(route('quality.check'))->assertForbidden();
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('quality.index'))->assertOk();
    }

    public function test_admin_can_create_a_quality_user(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Ufficio Qualità', 'username' => 'qualita', 'password' => 'segreta1',
            'role' => 'quality', 'active' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['username' => 'qualita', 'role' => 'quality']);
    }
}
