<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\ViewerController;
use App\Http\Controllers\QualityController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WarehouseController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\RettificaController;
use App\Http\Controllers\Admin\EsolverReferenceController;
use App\Http\Controllers\Admin\EsolverDetailController;
use App\Http\Controllers\Admin\InventorySessionController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login');

// Auth
Route::get('/login',  [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Viewer routes
Route::middleware(['auth', 'viewer'])->prefix('viewer')->name('viewer.')->group(function () {
    Route::get('/', [ViewerController::class, 'index'])->name('index');
});

// Quality section: role "Qualità" and admins
Route::middleware(['auth', 'quality'])->prefix('qualita')->name('quality.')->group(function () {
    Route::get('/',          [QualityController::class, 'index'])->name('index');
    Route::post('/controllo', [QualityController::class, 'check'])->name('check');
    Route::get('/file',       [QualityController::class, 'download'])->name('download');
});

// Choose which inventory the admin / viewer pages show (role checked in the controller)
Route::post('/inventari/{inventory}/visualizza', [InventorySessionController::class, 'view'])
    ->middleware('auth')->name('inventories.view');

// Operator routes (not for "Qualità" users, sent to their section)
Route::middleware(['auth', 'no_quality'])->group(function () {
    Route::get('/location',  [ScanController::class, 'location'])->name('location');
    Route::post('/location', [ScanController::class, 'selectLocation']);
    Route::get('/scan',      [ScanController::class, 'scanner'])->name('scan');
    Route::get('/article',   [ScanController::class, 'showArticle'])->name('article');
    Route::get('/history',   [ScanController::class, 'history'])->name('history');
    Route::post('/inventory', [ScanController::class, 'saveRecord'])->name('inventory.save');
    Route::post('/api/article-lookup',   [ScanController::class, 'lookupArticle'])->name('api.article-lookup');
    Route::get('/api/articles/search',   [ScanController::class, 'searchArticles'])->name('api.articles.search');

    // Offline mode: data copy for lookups without network, connection check, upload of queued records
    Route::get('/api/offline/ping',      [\App\Http\Controllers\OfflineController::class, 'ping'])->name('api.offline.ping');
    Route::get('/api/offline/manifest',  [\App\Http\Controllers\OfflineController::class, 'manifest'])->name('api.offline.manifest');
    Route::get('/api/offline/bundle',    [\App\Http\Controllers\OfflineController::class, 'bundle'])->name('api.offline.bundle');
    Route::post('/api/offline/sync',     [\App\Http\Controllers\OfflineController::class, 'sync'])->name('api.offline.sync');
});

// Admin + Backoffice routes (read/edit access)
Route::middleware(['auth', 'admin_or_backoffice'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard',   [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/api/stats',   [DashboardController::class, 'stats'])->name('api.stats');

    Route::get('/inventory',                        [InventoryController::class, 'index'])->name('inventory.index');
    Route::get('/inventory/grouped',               [InventoryController::class, 'grouped'])->name('inventory.grouped');
    Route::get('/inventory/export',                [InventoryController::class, 'export'])->name('inventory.export');
    Route::get('/inventory/hidden',                [InventoryController::class, 'hiddenIndex'])->name('inventory.hidden');
    Route::post('/inventory/{record}/hide',        [InventoryController::class, 'hide'])->name('inventory.hide');
    Route::post('/inventory/{record}/unhide',      [InventoryController::class, 'unhide'])->name('inventory.unhide');
    Route::get('/inventory/{record}',              [InventoryController::class, 'show'])->name('inventory.show');
    Route::get('/inventory/{record}/edit',         [InventoryController::class, 'edit'])->name('inventory.edit');
    Route::put('/inventory/{record}',              [InventoryController::class, 'update'])->name('inventory.update');

    Route::get('/rettifica',              [RettificaController::class, 'index'])->name('rettifica.index');
    Route::put('/rettifica/{record}',     [RettificaController::class, 'update'])->name('rettifica.update');
});

// Admin-only routes
Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::post('/inventari',                       [InventorySessionController::class, 'store'])->name('inventories.store');
    Route::put('/inventari/{inventory}',            [InventorySessionController::class, 'update'])->name('inventories.update');
    Route::post('/inventari/{inventory}/attiva',    [InventorySessionController::class, 'activate'])->name('inventories.activate');

    Route::post('users/bulk-active', [UserController::class, 'bulkActive'])->name('users.bulk_active');
    Route::get('users/import/modello',  [UserController::class, 'importTemplate'])->name('users.import.template');
    Route::post('users/import',         [UserController::class, 'importPreview'])->name('users.import');
    Route::get('users/import',          [UserController::class, 'importShow'])->name('users.import.show');
    Route::post('users/import/confirm', [UserController::class, 'importConfirm'])->name('users.import.confirm');
    Route::resource('users', UserController::class);
    Route::post('users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle_active');
    Route::get('warehouses/export',          [WarehouseController::class, 'export'])->name('warehouses.export');
    Route::post('warehouses/import',         [WarehouseController::class, 'importPreview'])->name('warehouses.import');
    Route::post('warehouses/import/confirm', [WarehouseController::class, 'importConfirm'])->name('warehouses.import.confirm');
    Route::resource('warehouses', WarehouseController::class);

    Route::post('warehouses/{warehouse}/areas',           [WarehouseController::class, 'storeArea'])->name('warehouses.areas.store');
    Route::put('warehouses/{warehouse}/areas/{area}',    [WarehouseController::class, 'updateArea'])->name('warehouses.areas.update');
    Route::delete('warehouses/{warehouse}/areas/{area}', [WarehouseController::class, 'destroyArea'])->name('warehouses.areas.destroy');

    Route::post('warehouses/{warehouse}/areas/{area}/positions',              [WarehouseController::class, 'storePosition'])->name('warehouses.positions.store');
    Route::put('warehouses/{warehouse}/areas/{area}/positions/{position}',    [WarehouseController::class, 'updatePosition'])->name('warehouses.positions.update');
    Route::delete('warehouses/{warehouse}/areas/{area}/positions/{position}', [WarehouseController::class, 'destroyPosition'])->name('warehouses.positions.destroy');

    Route::delete('/inventory/{record}',   [InventoryController::class, 'destroy'])->name('inventory.destroy');

    Route::get('/api/active-operators', [DashboardController::class, 'activeOperators'])->name('api.active-operators');

    // Offline mode: status of the data copy and comparison of the offline lookup with the live one
    Route::get('/offline',            [\App\Http\Controllers\Admin\OfflineCheckController::class, 'index'])->name('offline.index');
    Route::get('/api/offline/sample', [\App\Http\Controllers\Admin\OfflineCheckController::class, 'sample'])->name('api.offline.sample');

    Route::get('/activity-log', [ActivityLogController::class, 'index'])->name('activity_log.index');

    Route::get('/esolver',         [EsolverReferenceController::class, 'index'])->name('esolver.index');
    Route::post('/esolver/import', [EsolverReferenceController::class, 'import'])->name('esolver.import');

    Route::get('/esolver-detail',         [EsolverDetailController::class, 'index'])->name('esolver-detail.index');
    Route::post('/esolver-detail/import', [EsolverDetailController::class, 'import'])->name('esolver-detail.import');
    Route::post('/esolver-detail/import-categories', [EsolverDetailController::class, 'importCategories'])->name('esolver-detail.import-categories');
    Route::get('/esolver-detail/export',       [EsolverDetailController::class, 'export'])->name('esolver-detail.export');
    Route::get('/esolver-detail/export-excel', [EsolverDetailController::class, 'exportExcel'])->name('esolver-detail.export-excel');
});
