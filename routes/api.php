<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeliveryApiController;
use App\Http\Controllers\Api\ForkliftApiController;
use App\Http\Controllers\Api\IncomingApiController;
use App\Http\Controllers\Api\LabelHistoryApiController;
use App\Http\Controllers\Api\LocationApiController;
use App\Http\Controllers\Api\MaterialBoardApiController;
use App\Http\Controllers\Api\MaterialIssueApiController;
use App\Http\Controllers\Api\MaterialReturnApiController;
use App\Http\Controllers\Api\ProductionReceiptController;
use App\Http\Controllers\Api\StockNgApiController;
use App\Http\Controllers\Api\WipBoardApiController;
use App\Http\Controllers\ForkliftMediaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:api-login');

// Flutter "Material Tracker" — incoming receiving (JSON)
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    // Gudang: penerimaan material. Dijaga di level route karena `Gate::authorize`
    // di controller hanya memakai IncomingArrivalPolicy, sedangkan peran
    // produksi juga memegang `incoming.view`/`receive.view` (keduanya ikut
    // `$viewAll` di RolesAndPermissionsSeeder) sehingga lolos `viewAny`.
    // Daftar permission di bawah sama dengan aturan policy `receive` +
    // `create`: warehouse, purchasing & QC tetap boleh, produksi ditolak.
    Route::get('/incoming/departures', [IncomingApiController::class, 'departures'])
        ->middleware('permission:receive.create,incoming.update');
    Route::post('/incoming/arrival-items/{arrivalItem}/receive', [IncomingApiController::class, 'receive'])
        ->middleware('permission:receive.create,incoming.update');

    // Papan material harian (berbasis material, bukan WO).
    Route::get('/material-board', [MaterialBoardApiController::class, 'index']);
    Route::get('/material-board/{part}/details', [MaterialBoardApiController::class, 'details']);

    // Issue out to production — release WO lewat scan label.
    Route::get('/work-orders', [MaterialIssueApiController::class, 'workOrders']);
    Route::get('/work-orders/{workOrder}/release-context', [MaterialIssueApiController::class, 'releaseContext']);
    Route::post('/work-orders/{workOrder}/fifo-overrides', [MaterialIssueApiController::class, 'proposeFifoOverride']);
    // Layar bundle setelah scan tag: packing qty, daftar bundle, auto-centang.
    Route::get('/work-orders/{workOrder}/items/{item}/issue-plan', [MaterialIssueApiController::class, 'issuePlan'])
        ->middleware('permission:stock.issue,work_order.update,production.update');
    Route::get('/work-orders/{workOrder}/items/{item}/issue-remaining', [MaterialIssueApiController::class, 'issueRemaining'])
        ->middleware('permission:stock.issue,work_order.update,production.update');
    Route::post('/stock-tags/resolve', [MaterialIssueApiController::class, 'resolveTag']);
    Route::post('/machines/resolve', [MaterialIssueApiController::class, 'resolveMachine']);
    Route::post('/locations/resolve', [LocationApiController::class, 'resolve']);
    Route::post('/labels/history', [LabelHistoryApiController::class, 'resolve'])
        ->middleware('permission:stock.view,incoming.view,receive.view')
        ->name('api.labels.history');

    // Loading barang jadi ke truk: scan label troli + label FG produksi.
    Route::get('/deliveries', [DeliveryApiController::class, 'index'])
        ->middleware('permission:delivery.view')
        ->name('api.deliveries.index');
    Route::get('/deliveries/{delivery}/loading-context', [DeliveryApiController::class, 'loadingContext'])
        ->middleware('permission:delivery.view')
        ->name('api.deliveries.loading-context');
    Route::post('/deliveries/{delivery}/scan', [DeliveryApiController::class, 'scan'])
        ->middleware('permission:delivery.update')
        ->name('api.deliveries.scan');
    Route::delete('/deliveries/{delivery}/scans/{scan}', [DeliveryApiController::class, 'destroyScan'])
        ->middleware('permission:delivery.update')
        ->name('api.deliveries.scans.destroy');
    Route::post('/deliveries/{delivery}/trolley-qc', [DeliveryApiController::class, 'trolleyQc'])
        ->middleware('permission:delivery.oqc')
        ->name('api.deliveries.trolley-qc');
    Route::post('/deliveries/{delivery}/pass-qc', [DeliveryApiController::class, 'passQc'])
        ->middleware('permission:delivery.oqc')
        ->name('api.deliveries.pass-qc');
    Route::post('/deliveries/{delivery}/reject-qc', [DeliveryApiController::class, 'rejectQc'])
        ->middleware('permission:delivery.oqc')
        ->name('api.deliveries.reject-qc');

    // Production result (WIP per proses)
    Route::get('/work-orders/{workOrder}/result-context', [MaterialIssueApiController::class, 'resultContext']);
    Route::post('/work-orders/{workOrder}/results', [MaterialIssueApiController::class, 'storeResult']);
    Route::post('/work-orders/{workOrder}/release', [MaterialIssueApiController::class, 'release']);
    Route::post('/receipts/confirm', [ProductionReceiptController::class, 'confirm']);
    Route::post('/receipts/resolve', [ProductionReceiptController::class, 'resolve']);
    Route::get('/receipts/pending', [ProductionReceiptController::class, 'pending']);
    Route::get('/receipts/wip-pending', [ProductionReceiptController::class, 'wipPending']);
    Route::post('/receipts/wip-resolve', [ProductionReceiptController::class, 'wipResolve']);
    Route::post('/receipts/wip-confirm', [ProductionReceiptController::class, 'wipConfirm']);
    Route::get('/receipts', [ProductionReceiptController::class, 'index']);
    Route::get('/machines/{machine}/production-session', [MaterialIssueApiController::class, 'productionSession']);
    Route::post('/machines/{machine}/downtimes', [MaterialIssueApiController::class, 'storeDowntime']);
    Route::delete('/machines/{machine}/downtimes/{downtime}', [MaterialIssueApiController::class, 'destroyDowntime']);
    Route::get('/wip-candidates', [MaterialIssueApiController::class, 'wipCandidates']);
    Route::get('/wip-board', [WipBoardApiController::class, 'index']);

    // Return Material & Stock NG (APK Material Tracker)
    Route::prefix('material-returns')->group(function () {
        Route::post('/resolve-tag', [MaterialReturnApiController::class, 'resolveTag'])
            ->middleware('permission:material_return.create');
        Route::get('/', [MaterialReturnApiController::class, 'index'])
            ->middleware('permission:material_return.view,material_return.create,material_return.iqc_verify,material_return.receive');
        Route::post('/', [MaterialReturnApiController::class, 'store'])
            ->middleware('permission:material_return.create');
        Route::post('/{materialReturn}/iqc-verify', [MaterialReturnApiController::class, 'verifyIqc'])
            ->whereNumber('materialReturn')
            ->middleware('permission:material_return.iqc_verify');
        Route::post('/{materialReturn}/receive', [MaterialReturnApiController::class, 'receive'])
            ->whereNumber('materialReturn')
            ->middleware('permission:material_return.receive');
        Route::get('/{materialReturn}/photos/{index}', [MaterialReturnApiController::class, 'photo'])
            ->whereNumber('materialReturn')
            ->whereNumber('index')
            ->middleware('permission:material_return.view,material_return.create,material_return.iqc_verify,material_return.receive')
            ->name('api.material-returns.photo');
    });

    Route::prefix('stock-ng')->group(function () {
        Route::get('/', [StockNgApiController::class, 'index'])
            ->middleware('permission:material_return.view,stock_ng.special_use,stock_ng.dispose');
        Route::post('/resolve-tag', [StockNgApiController::class, 'resolveTag'])
            ->middleware('permission:stock_ng.special_use,stock_ng.dispose');
        Route::post('/special-using', [StockNgApiController::class, 'executeUsage'])
            ->middleware('permission:stock_ng.special_use,stock_ng.dispose');
    });

    // Forklift Tracker APK
    Route::prefix('forklift')->group(function () {
        Route::middleware('permission:forklift.operate')->group(function () {
            Route::get('/me', [ForkliftApiController::class, 'me']);
            Route::post('/resolve', [ForkliftApiController::class, 'resolve']);
            Route::post('/check-in', [ForkliftApiController::class, 'checkIn']);
            Route::post('/sessions/{usageLog}/check-out', [ForkliftApiController::class, 'checkOut'])->whereNumber('usageLog');
            Route::post('/sessions/{usageLog}/breakdown', [ForkliftApiController::class, 'breakdown'])->whereNumber('usageLog');
            Route::post('/charging/resolve', [ForkliftApiController::class, 'resolveCharging']);
            Route::post('/charging/start', [ForkliftApiController::class, 'startCharging']);
            Route::post('/charging/{charging}/finish', [ForkliftApiController::class, 'finishCharging'])->whereNumber('charging');
            Route::get('/my-history', [ForkliftApiController::class, 'myHistory']);
        });

        Route::get('/media/{type}/{id}', [ForkliftMediaController::class, 'show'])->whereNumber('id');
    });

    Route::get('/user', function (Request $request) {
        return $request->user();
    });
});
