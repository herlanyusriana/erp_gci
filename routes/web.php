<?php

use App\Http\Controllers\BomController;
use App\Http\Controllers\ConfigMasterController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerPriceController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\ForkliftBatteryChargingController;
use App\Http\Controllers\ForkliftChecklistItemController;
use App\Http\Controllers\ForkliftController;
use App\Http\Controllers\ForkliftMaintenanceController;
use App\Http\Controllers\ForkliftMediaController;
use App\Http\Controllers\ForkliftOperationController;
use App\Http\Controllers\ForkliftOperatorController;
use App\Http\Controllers\IncomingArrivalController;
use App\Http\Controllers\IncomingMigrationController;
use App\Http\Controllers\IncomingQualityController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LocalPoController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\LocationSetupController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\MachineCycleTimeController;
use App\Http\Controllers\ManufacturingDashboardController;
use App\Http\Controllers\MaterialIssueController;
use App\Http\Controllers\MaterialReturnController;
use App\Http\Controllers\PartController;
use App\Http\Controllers\PartPriceController;
use App\Http\Controllers\PartStockController;
use App\Http\Controllers\PartSubstituteController;
use App\Http\Controllers\PickingListController;
use App\Http\Controllers\ProcessController;
use App\Http\Controllers\ProductionLabelController;
use App\Http\Controllers\ProductionPlanController;
use App\Http\Controllers\ProductionReceiptController;
use App\Http\Controllers\ProductionResultController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReceiveController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\StockNgController;
use App\Http\Controllers\SubcontractorController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TrolleyController;
use App\Http\Controllers\TruckingCompanyController;
use App\Http\Controllers\UomController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkOrderController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::post('/locale', LocaleController::class)->name('locale.update');

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('launcher')
        : redirect()->route('login');
})->name('home');

Route::get('/dashboard', fn () => redirect()->route('launcher'))
    ->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// === Full Application Launcher ===
Route::middleware(['auth'])->group(function () {
    Route::get('/launcher', fn () => Inertia::render('Launcher'))->name('launcher');

    // Module Launchers
    Route::get('/master-data', fn () => Inertia::render('Master/ModuleLauncher'))->name('master-data');
    Route::get('/administration', fn () => Inertia::render('Administration/ModuleLauncher'))->name('administration');
    Route::get('/incoming-data', fn () => Inertia::render('Incoming/ModuleLauncher'))->name('incoming-data');
    Route::get('/production-data', fn () => Inertia::render('Production/ModuleLauncher'))->name('production-data');
    Route::get('/outgoing', fn () => Inertia::render('Outgoing/ModuleLauncher'))->name('outgoing-data');
    Route::get('/forklift-data', fn () => Inertia::render('Forklift/ModuleLauncher'))->name('forklift-data');
    Route::redirect('/outgoing-data', '/outgoing');

    // Outgoing — pengeluaran material ke produksi
    Route::get('material-issues', [MaterialIssueController::class, 'index'])->name('material-issues.index');
    Route::post('material-issues/fifo-overrides/{override}/approve', [MaterialIssueController::class, 'approveOverride'])
        ->whereNumber('override')
        ->middleware('permission:stock.issue_approve')
        ->name('material-issues.fifo-overrides.approve');
    Route::post('material-issues/fifo-overrides/{override}/reject', [MaterialIssueController::class, 'rejectOverride'])
        ->whereNumber('override')
        ->middleware('permission:stock.issue_approve')
        ->name('material-issues.fifo-overrides.reject');
    Route::get('material-issues/work-order/{workOrder}', [MaterialIssueController::class, 'detail'])->whereNumber('workOrder')->name('material-issues.detail');
    Route::get('material-issues/work-order/{workOrder}/row', [MaterialIssueController::class, 'row'])->whereNumber('workOrder')->name('material-issues.row');
    Route::get('material-issues/{materialIssue}', [MaterialIssueController::class, 'show'])->whereNumber('materialIssue')->name('material-issues.show');
    Route::get('material-issues/{materialIssue}/print', [MaterialIssueController::class, 'print'])->whereNumber('materialIssue')->name('material-issues.print');

    // Return Material & Stock NG (Monitoring & Cetak)
    Route::middleware('permission:material_return.view,material_return.create,material_return.iqc_verify,material_return.receive')->group(function () {
        Route::get('material-returns', [MaterialReturnController::class, 'index'])->name('material-returns.index');
        Route::get('material-returns/export', [MaterialReturnController::class, 'export'])->name('material-returns.export');
        Route::get('material-returns/{materialReturn}', [MaterialReturnController::class, 'show'])->whereNumber('materialReturn')->name('material-returns.show');
        Route::get('material-returns/{materialReturn}/print', [MaterialReturnController::class, 'print'])->whereNumber('materialReturn')->name('material-returns.print');
        Route::get('material-returns/{materialReturn}/label', [MaterialReturnController::class, 'label'])->whereNumber('materialReturn')->name('material-returns.label');
        Route::get('material-returns/{materialReturn}/photos/{index}', [MaterialReturnController::class, 'photo'])->whereNumber(['materialReturn', 'index'])->name('material-returns.photo');
    });

    Route::middleware('permission:material_return.view,stock_ng.special_use,stock_ng.dispose')->group(function () {
        Route::get('stock-ng', [StockNgController::class, 'index'])->name('stock-ng.index');
        Route::get('stock-ng/{partStock}/label', [StockNgController::class, 'label'])->whereNumber('partStock')->name('stock-ng.label');
    });

    // Outgoing — pengiriman barang jadi (FG)
    Route::get('deliveries', [DeliveryController::class, 'index'])->name('deliveries.index');
    Route::get('deliveries/{delivery}', [DeliveryController::class, 'show'])->whereNumber('delivery')->name('deliveries.show');
    Route::delete('deliveries/{delivery}', [DeliveryController::class, 'destroy'])->whereNumber('delivery')->name('deliveries.destroy');
    Route::post('deliveries/{delivery}/pick', [DeliveryController::class, 'pick'])->whereNumber('delivery')->name('deliveries.pick');
    Route::post('deliveries/{delivery}/return', [DeliveryController::class, 'returnToOrigin'])->whereNumber('delivery')->name('deliveries.return');
    Route::post('deliveries/{delivery}/qc/pass', [DeliveryController::class, 'passQc'])->whereNumber('delivery')->name('deliveries.qc.pass');
    Route::post('deliveries/{delivery}/qc/reject', [DeliveryController::class, 'rejectQc'])->whereNumber('delivery')->name('deliveries.qc.reject');
    Route::post('deliveries/{delivery}/scan', [DeliveryController::class, 'scan'])->whereNumber('delivery')->name('deliveries.scan');
    Route::delete('deliveries/{delivery}/scans/{scan}', [DeliveryController::class, 'destroyScan'])->whereNumber(['delivery', 'scan'])->name('deliveries.scans.destroy');
    Route::post('deliveries/{delivery}/items/{item}/toggle-picked', [DeliveryController::class, 'toggleItemPicked'])->whereNumber(['delivery', 'item'])->name('deliveries.items.toggle-picked');
    Route::put('deliveries/{delivery}/documents', [DeliveryController::class, 'updateDocuments'])->whereNumber('delivery')->name('deliveries.documents.update');
    Route::post('deliveries/{delivery}/release-ceisa', [DeliveryController::class, 'releaseCeisa'])->whereNumber('delivery')->name('deliveries.release-ceisa');
    Route::post('deliveries/{delivery}/sync-prices', [DeliveryController::class, 'syncPrices'])->whereNumber('delivery')->name('deliveries.sync-prices');
    Route::post('deliveries/{delivery}/submit', [DeliveryController::class, 'submitOutgoing'])->whereNumber('delivery')->name('deliveries.submit');
    Route::get('deliveries/{delivery}/label', [DeliveryController::class, 'printLabel'])->whereNumber('delivery')->name('deliveries.label');
    Route::get('deliveries/{delivery}/print', [DeliveryController::class, 'print'])->whereNumber('delivery')->name('deliveries.print');
    Route::get('deliveries/{delivery}/invoice', [DeliveryController::class, 'printInvoice'])->whereNumber('delivery')->name('deliveries.invoice');
    Route::get('deliveries/{delivery}/packing-list', [DeliveryController::class, 'printPackingList'])->whereNumber('delivery')->name('deliveries.packing-list');

    // Outgoing — picking list harian (sumber pengiriman per customer)
    Route::get('picking-lists', [PickingListController::class, 'index'])->name('picking-lists.index');
    Route::get('picking-lists/create', [PickingListController::class, 'create'])->name('picking-lists.create');
    Route::post('picking-lists', [PickingListController::class, 'store'])->name('picking-lists.store');
    Route::get('picking-lists/{pickingList}', [PickingListController::class, 'show'])->whereNumber('pickingList')->name('picking-lists.show');
    Route::get('picking-lists/{pickingList}/edit', [PickingListController::class, 'edit'])->whereNumber('pickingList')->name('picking-lists.edit');
    Route::put('picking-lists/{pickingList}', [PickingListController::class, 'update'])->whereNumber('pickingList')->name('picking-lists.update');
    Route::delete('picking-lists/{pickingList}', [PickingListController::class, 'destroy'])->whereNumber('pickingList')->name('picking-lists.destroy');
    Route::post('picking-lists/{pickingList}/deliveries', [PickingListController::class, 'generateDeliveries'])->whereNumber('pickingList')->name('picking-lists.deliveries.generate');

    // Master Data — CRUD
    Route::resource('parts', PartController::class)->except(['show'])->where(['part' => '[0-9]+']);
    Route::resource('suppliers', SupplierController::class)->except(['show', 'create', 'edit'])->where(['supplier' => '[0-9]+']);
    Route::resource('subcontractors', SubcontractorController::class)->except(['show', 'create', 'edit'])->where(['subcontractor' => '[0-9]+']);
    Route::resource('customers', CustomerController::class)->except(['show', 'create', 'edit'])->where(['customer' => '[0-9]+']);

    // Master — harga jual barang jadi per customer
    Route::get('customer-prices', [CustomerPriceController::class, 'index'])->name('customer-prices.index');
    Route::post('customer-prices', [CustomerPriceController::class, 'store'])->name('customer-prices.store');
    Route::resource('trucking-companies', TruckingCompanyController::class)->except(['show', 'create', 'edit'])->parameters(['trucking-companies' => 'trucking'])->where(['trucking' => '[0-9]+']);
    Route::resource('machines', MachineController::class)->except(['show', 'create', 'edit'])->where(['machine' => '[0-9]+']);
    Route::get('machines/{machine}/label', [MachineController::class, 'printLabel'])->whereNumber('machine')->name('machines.label');

    // Master troli — dipakai untuk validasi pindai loading & pilihan troli.
    Route::get('trolleys', [TrolleyController::class, 'index'])->middleware('permission:trolley.view')->name('trolleys.index');
    Route::post('trolleys', [TrolleyController::class, 'store'])->middleware('permission:trolley.create')->name('trolleys.store');
    Route::post('trolleys/import', [TrolleyController::class, 'import'])->middleware('permission:trolley.create')->name('trolleys.import');
    Route::put('trolleys/{trolley}', [TrolleyController::class, 'update'])->whereNumber('trolley')->middleware('permission:trolley.update')->name('trolleys.update');
    Route::delete('trolleys/{trolley}', [TrolleyController::class, 'destroy'])->whereNumber('trolley')->middleware('permission:trolley.delete')->name('trolleys.destroy');

    // Master lokasi rak gudang. Berbeda dari master lain, route ini memakai
    // middleware `permission` sesuai AGENTS.md.
    Route::get('locations', [LocationController::class, 'index'])->middleware('permission:location.view')->name('locations.index');
    Route::post('locations', [LocationController::class, 'store'])->middleware('permission:location.create')->name('locations.store');
    Route::put('locations/{location}', [LocationController::class, 'update'])->whereNumber('location')->middleware('permission:location.update')->name('locations.update');
    Route::delete('locations/{location}', [LocationController::class, 'destroy'])->whereNumber('location')->middleware('permission:location.delete')->name('locations.destroy');
    Route::get('locations/{location}/label', [LocationController::class, 'printLabel'])->whereNumber('location')->middleware('permission:location.view')->name('locations.label');

    // Setup Lokasi — menata lokasi untuk penerimaan yang belum berlokasi.
    Route::get('locations-setup', [LocationSetupController::class, 'index'])->middleware('permission:location.view')->name('locations.setup');
    Route::post('locations-setup', [LocationSetupController::class, 'assign'])->middleware('permission:location.update')->name('locations.setup.assign');
    Route::redirect('locations/setup', '/locations-setup');
    Route::resource('processes', ProcessController::class)->except(['show', 'create', 'edit'])->where(['process' => '[0-9]+']);
    Route::resource('uoms', UomController::class)->except(['show', 'create', 'edit'])->where(['uom' => '[0-9]+']);
    Route::resource('substitutes', PartSubstituteController::class)->except(['show', 'create', 'edit'])->where(['substitute' => '[0-9]+']);
    Route::post('substitutes/packing-types', [PartSubstituteController::class, 'storePackingType'])->name('substitutes.packing-types.store');
    Route::post('cycle-times/bulk', [MachineCycleTimeController::class, 'bulkSave'])->name('cycle-times.bulk');
    Route::resource('cycle-times', MachineCycleTimeController::class)->except(['show', 'create', 'edit'])->where(['cycle_time' => '[0-9]+']);
    Route::resource('prices', PartPriceController::class)->except(['show', 'create', 'edit'])->where(['price' => '[0-9]+']);
    Route::resource('boms', BomController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update'])->where(['bom' => '[0-9]+']);

    // Incoming module
    Route::prefix('incoming-migrations')->name('incoming-migrations.')->middleware('permission:incoming.create')->group(function () {
        Route::get('/', [IncomingMigrationController::class, 'index'])->name('index');
        Route::get('/template', [IncomingMigrationController::class, 'template'])->name('template');
        Route::post('/import', [IncomingMigrationController::class, 'import'])->name('import');
    });
    Route::get('purchase-orders/{purchaseOrder}/print', [PurchaseOrderController::class, 'print'])->whereNumber('purchaseOrder')->name('purchase-orders.print');
    Route::resource('purchase-orders', PurchaseOrderController::class)->parameters(['purchase-orders' => 'purchaseOrder'])->where(['purchaseOrder' => '[0-9]+']);
    Route::resource('incoming-arrivals', IncomingArrivalController::class)->parameters(['incoming-arrivals' => 'arrival'])->where(['arrival' => '[0-9]+']);
    Route::post('incoming-containers/{container}/inspect', [IncomingArrivalController::class, 'inspectContainer'])->whereNumber('container')->name('incoming-containers.inspect');
    Route::get('incoming-arrivals/{arrival}/export', [IncomingArrivalController::class, 'export'])->whereNumber('arrival')->name('incoming-arrivals.export');
    Route::get('incoming-arrivals/{arrival}/invoice', [IncomingArrivalController::class, 'invoice'])->whereNumber('arrival')->name('incoming-arrivals.invoice');
    Route::get('incoming-arrivals/{arrival}/pdf', [IncomingArrivalController::class, 'pdf'])->whereNumber('arrival')->name('incoming-arrivals.pdf');

    // Quality module - Incoming Quality (IQC Pass)
    Route::get('incoming-quality', [IncomingQualityController::class, 'index'])->name('incoming-quality.index');
    Route::get('incoming-quality/{arrival}', [IncomingQualityController::class, 'show'])->whereNumber('arrival')->name('incoming-quality.show');
    Route::post('incoming-quality/{arrival}/pass-all', [IncomingQualityController::class, 'passAll'])->whereNumber('arrival')->name('incoming-quality.pass-all');
    Route::post('incoming-quality/items/{item}/pass', [IncomingQualityController::class, 'passItem'])->whereNumber('item')->name('incoming-quality.items.pass');
    Route::post('incoming-quality/items/{item}/revert', [IncomingQualityController::class, 'revertItem'])->whereNumber('item')->name('incoming-quality.items.revert');

    // Legacy Local PO redirect/fallback untuk kompatibilitas test suite & data lama
    Route::get('local-pos/export', [LocalPoController::class, 'export'])->name('local-pos.export');
    Route::get('local-pos/{localPo}/export', [LocalPoController::class, 'exportDetail'])->whereNumber('localPo')->name('local-pos.export-detail');
    Route::resource('local-pos', LocalPoController::class)->parameters(['local-pos' => 'localPo'])->where(['localPo' => '[0-9]+']);

    // Receive (FIFO tag)
    Route::get('receive', [ReceiveController::class, 'index'])->name('receive.index');
    Route::get('receive/{arrival}', [ReceiveController::class, 'show'])->whereNumber('arrival')->name('receive.show');
    Route::get('arrival-items/{arrivalItem}/receive', [ReceiveController::class, 'create'])->whereNumber('arrivalItem')->name('receive.create');
    Route::post('arrival-items/{arrivalItem}/receive', [ReceiveController::class, 'store'])->whereNumber('arrivalItem')->name('receive.store');
    Route::get('receives/{receive}/label', [ReceiveController::class, 'printLabel'])->whereNumber('receive')->name('receive.label');
    Route::get('receives/{receive}/edit', [ReceiveController::class, 'edit'])->whereNumber('receive')->name('receive.edit');
    Route::put('receives/{receive}', [ReceiveController::class, 'update'])->whereNumber('receive')->name('receive.update');
    Route::delete('receives/{receive}', [ReceiveController::class, 'destroy'])->whereNumber('receive')->name('receive.destroy');

    // Stock (simple per-part ledger)
    Route::get('stocks', [PartStockController::class, 'index'])->name('stocks.index');

    // Manufacturing Dashboard (Monitoring Produksi Real-Time)
    Route::get('manufacturing-dashboard', [ManufacturingDashboardController::class, 'index'])->name('manufacturing-dashboard.index');

    // Production Plan (papan harian; sumber WO)
    Route::get('production-plans', [ProductionPlanController::class, 'index'])->name('production-plans.index');
    Route::post('production-plans', [ProductionPlanController::class, 'store'])->name('production-plans.store');
    Route::put('production-plans/machines/{machine}', [ProductionPlanController::class, 'saveMachinePlan'])->whereNumber('machine')->name('production-plans.machines.save');
    Route::delete('production-plans/machines/{machine}/work-orders/{workOrder}', [ProductionPlanController::class, 'clearMachineWorkOrder'])->whereNumber(['machine', 'workOrder'])->withTrashed()->name('production-plans.machines.work-orders.destroy');
    Route::post('production-plans/items/reorder', [ProductionPlanController::class, 'reorder'])->name('production-plans.items.reorder');
    Route::post('production-plans/attach', [ProductionPlanController::class, 'attachWorkOrder'])->name('production-plans.attach');
    Route::patch('production-plans/targets', [ProductionPlanController::class, 'updateTargets'])->name('production-plans.targets');
    Route::patch('production-plans/items/{item}', [ProductionPlanController::class, 'update'])->whereNumber('item')->name('production-plans.items.update');
    Route::delete('production-plans/items/{item}', [ProductionPlanController::class, 'detach'])->whereNumber('item')->name('production-plans.items.detach');

    // Work Order (Production)
    Route::get('work-orders', [WorkOrderController::class, 'index'])->name('work-orders.index');
    Route::get('work-orders/create', [WorkOrderController::class, 'create'])->name('work-orders.create');
    Route::post('work-orders', [WorkOrderController::class, 'store'])->name('work-orders.store');
    Route::get('work-orders/{workOrder}', [WorkOrderController::class, 'show'])->whereNumber('workOrder')->name('work-orders.show');
    Route::get('work-orders/{workOrder}/items/{item}/edit', [WorkOrderController::class, 'editItem'])->whereNumber(['workOrder', 'item'])->name('work-orders.items.edit');
    Route::patch('work-orders/{workOrder}/items/{item}', [WorkOrderController::class, 'updateItem'])->whereNumber(['workOrder', 'item'])->name('work-orders.items.update');
    Route::post('work-orders/{workOrder}/release', [WorkOrderController::class, 'release'])->whereNumber('workOrder')->name('work-orders.release');
    // Hasil Produksi (menu sendiri di module Production)
    Route::get('production-results', [ProductionResultController::class, 'index'])->name('production-results.index');
    Route::get('production-results/{workOrder}', [ProductionResultController::class, 'create'])->whereNumber('workOrder')->name('production-results.create');
    Route::post('production-results/{workOrder}', [ProductionResultController::class, 'store'])->whereNumber('workOrder')->name('production-results.store');
    Route::delete('production-results/{workOrder}/results/{result}', [ProductionResultController::class, 'destroy'])->whereNumber(['workOrder', 'result'])->name('production-results.destroy');
    Route::post('work-orders/{workOrder}/complete', [WorkOrderController::class, 'complete'])->whereNumber('workOrder')->name('work-orders.complete');
    Route::post('work-orders/{workOrder}/cancel', [WorkOrderController::class, 'cancel'])->whereNumber('workOrder')->name('work-orders.cancel');
    Route::delete('work-orders/{workOrder}', [WorkOrderController::class, 'destroy'])->whereNumber('workOrder')->name('work-orders.destroy');

    // Antrean cetak label WIP & FG (dicetak petugas gudang, bukan dari APK)
    Route::get('production-labels', [ProductionLabelController::class, 'index'])->name('production-labels.index');
    Route::get('production-labels/accumulated-ng/print', [ProductionLabelController::class, 'printAccumulatedNg'])->name('production-labels.print-accumulated-ng');
    Route::get('production-labels/batch/print', [ProductionLabelController::class, 'printBatch'])->name('production-labels.print-batch');
    Route::post('production-labels/defer', [ProductionLabelController::class, 'defer'])->name('production-labels.defer');
    Route::get('production-labels/{result}/{kind}/print', [ProductionLabelController::class, 'printLabel'])->whereNumber('result')->whereIn('kind', ['good', 'ng'])->name('production-labels.print');
    Route::post('production-labels/{result}/deliver', [ProductionLabelController::class, 'deliver'])->whereNumber('result')->name('production-labels.deliver');

    // Penerimaan Material Production (monitoring)
    Route::get('production-receipts', [ProductionReceiptController::class, 'index'])->name('production-receipts.index');
    Route::get('production-receipts/{machine}/{part}', [ProductionReceiptController::class, 'detail'])
        ->whereNumber(['machine', 'part'])->name('production-receipts.detail');

    // Forklift Management
    Route::resource('forklifts', ForkliftController::class)->except(['show', 'create', 'edit'])->where(['forklift' => '[0-9]+']);
    Route::get('forklifts/{forklift}/label', [ForkliftController::class, 'printLabel'])->whereNumber('forklift')->name('forklifts.label');
    Route::post('forklifts/{forklift}/release-maintenance', [ForkliftMaintenanceController::class, 'releaseForklift'])->whereNumber('forklift')->name('forklifts.release-maintenance');

    Route::resource('forklift-operators', ForkliftOperatorController::class)->except(['show', 'create', 'edit'])->where(['forklift_operator' => '[0-9]+']);
    Route::resource('forklift-checklists', ForkliftChecklistItemController::class)->except(['show', 'create', 'edit'])->where(['forklift_checklist' => '[0-9]+']);

    Route::get('forklift-operations', [ForkliftOperationController::class, 'operations'])->name('forklift-operations.index');
    Route::post('forklift-operations/{usageLog}/force-checkout', [ForkliftOperationController::class, 'forceCheckout'])->whereNumber('usageLog')->name('forklift-operations.force-checkout');
    Route::get('forklift-history', [ForkliftOperationController::class, 'history'])->name('forklift-history.index');
    Route::get('forklift-history/export', [ForkliftOperationController::class, 'exportHistory'])->name('forklift-history.export');
    Route::get('forklift-inspections', [ForkliftOperationController::class, 'inspections'])->name('forklift-inspections.index');

    Route::get('forklift-charging', [ForkliftBatteryChargingController::class, 'index'])->name('forklift-charging.index');
    Route::get('forklift-charging/print', [ForkliftBatteryChargingController::class, 'printSheet'])->name('forklift-charging.print');
    Route::get('forklift-charging/export', [ForkliftBatteryChargingController::class, 'export'])->name('forklift-charging.export');
    Route::post('forklift-charging/{charging}/force-finish', [ForkliftBatteryChargingController::class, 'forceFinish'])->whereNumber('charging')->name('forklift-charging.force-finish');

    Route::get('forklift-maintenance', [ForkliftMaintenanceController::class, 'index'])->name('forklift-maintenance.index');
    Route::post('forklift-maintenance', [ForkliftMaintenanceController::class, 'store'])->name('forklift-maintenance.store');
    Route::post('forklift-maintenance/{maintenanceLog}/start-repair', [ForkliftMaintenanceController::class, 'startRepair'])->whereNumber('maintenanceLog')->name('forklift-maintenance.start-repair');
    Route::post('forklift-maintenance/{maintenanceLog}/resolve', [ForkliftMaintenanceController::class, 'resolve'])->whereNumber('maintenanceLog')->name('forklift-maintenance.resolve');

    Route::get('forklift-media/{type}/{id}', [ForkliftMediaController::class, 'show'])->whereNumber('id')->name('forklift-media.show');

    // Administration
    Route::resource('config', ConfigMasterController::class)->except(['show', 'create', 'edit'])->where(['config' => '[0-9]+']);
    Route::resource('roles', RoleController::class)->except(['show', 'create', 'edit'])->where(['role' => '[0-9]+']);
    Route::resource('users', UserController::class)->except(['show', 'create', 'edit'])->where(['user' => '[0-9]+']);
});

require __DIR__.'/auth.php';
