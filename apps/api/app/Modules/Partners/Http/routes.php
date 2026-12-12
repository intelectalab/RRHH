<?php

use App\Modules\Partners\Http\Controllers\PartnerAccessController;
use App\Modules\Partners\Http\Controllers\PartnerConsoleController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // EST-1 · Consola del estudio: cartera, ficha del cliente y entrada al cliente con enlace de un solo uso.
    Route::get('/partner/clients', [PartnerConsoleController::class, 'index'])->middleware('permission:partner.clients.view');
    Route::post('/partner/clients', [PartnerConsoleController::class, 'store'])->middleware('permission:partner.clients.create');
    Route::get('/partner/clients/{id}', [PartnerConsoleController::class, 'show'])->middleware('permission:partner.clients.view');
    Route::post('/partner/clients/{id}/enter', [PartnerConsoleController::class, 'enter'])->middleware('permission:partner.clients.enter');
    // EST-3 · Planilla de los clientes y acciones en lote con resultado por cliente.
    Route::get('/partner/payroll-overview', [PartnerConsoleController::class, 'payrollOverview'])->middleware('permission:partner.clients.view');
    Route::get('/partner/batch-runs', [PartnerConsoleController::class, 'batchRuns'])->middleware('permission:partner.clients.view');
    Route::post('/partner/batch-runs', [PartnerConsoleController::class, 'runBatch'])->middleware('permission:partner.clients.run_batch');
    // EST-4 · Vencimientos y cumplimiento de todos los clientes.
    Route::get('/partner/obligations', [PartnerConsoleController::class, 'obligations'])->middleware('permission:partner.clients.view');

    // EST-2 · Organización cliente: otorgar, ver y revocar el acceso del estudio.
    Route::get('/partner-access', [PartnerAccessController::class, 'index'])->middleware('permission:partner.clients.grant_access');
    Route::post('/partner-access', [PartnerAccessController::class, 'store'])->middleware('permission:partner.clients.grant_access');
    Route::post('/partner-access/{id}/revoke', [PartnerAccessController::class, 'revoke'])->middleware('permission:partner.clients.grant_access');
    // EST-5 · Portal de la empresa cliente: periodos y aprobación de la planilla antes del cierre.
    Route::get('/partner-portal/periods', [PartnerAccessController::class, 'periods'])->middleware('permission:partner.portal.approve_payroll');
    Route::post('/payroll-periods/{id}/client-approval', [PartnerAccessController::class, 'decide'])->middleware('permission:partner.portal.approve_payroll');
});
