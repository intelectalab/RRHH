<?php

use App\Modules\Compensation\Http\Controllers\PayEquityController;
use App\Modules\Compensation\Http\Controllers\ProposalController;
use App\Modules\Compensation\Http\Controllers\ReviewCycleController;
use App\Modules\Compensation\Http\Controllers\SalaryBandController;
use App\Modules\Compensation\Http\Controllers\TotalCompensationController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // COM-1 · Compensación total con historia (fuente única, C-11).
    Route::get('/employments/{employment_id}/total-compensation', [TotalCompensationController::class, 'show'])->middleware('permission:people.compensations.view');
    Route::get('/me/total-compensation', [TotalCompensationController::class, 'mine']);

    // COM-2 · Bandas salariales con versiones (band_key) y fecha efectiva.
    Route::get('/salary-bands', [SalaryBandController::class, 'index'])->middleware('permission:compensation.bands.view');
    Route::post('/salary-bands', [SalaryBandController::class, 'store'])->middleware('permission:compensation.bands.create');
    Route::get('/salary-bands/{id}', [SalaryBandController::class, 'show'])->middleware('permission:compensation.bands.view');
    Route::patch('/salary-bands/{id}', [SalaryBandController::class, 'update'])->middleware('permission:compensation.bands.update');
    Route::get('/salary-bands/{id}/history', [SalaryBandController::class, 'history'])->middleware('permission:compensation.bands.view');
    Route::post('/salary-bands/{id}/archive', [SalaryBandController::class, 'archive'])->middleware('permission:compensation.bands.update');
    // COM-3 · Posición en banda y casos fuera de banda.
    Route::get('/employments/{employment_id}/band-position', [SalaryBandController::class, 'position'])->middleware('permission:compensation.bands.view');
    Route::get('/band-outliers', [SalaryBandController::class, 'outliers'])->middleware('permission:compensation.bands.view');

    // COM-4 · COM-5 · COM-6 · Campañas de revisión salarial (ME-29): las transiciones son acciones.
    Route::get('/compensation-cycles', [ReviewCycleController::class, 'index'])->middleware('permission:compensation.cycles.view');
    Route::post('/compensation-cycles', [ReviewCycleController::class, 'store'])->middleware('permission:compensation.cycles.create');
    Route::get('/compensation-cycles/{id}', [ReviewCycleController::class, 'show'])->middleware('permission:compensation.cycles.view');
    Route::patch('/compensation-cycles/{id}', [ReviewCycleController::class, 'update'])->middleware('permission:compensation.cycles.update');
    Route::put('/compensation-cycles/{id}/budgets', [ReviewCycleController::class, 'budgets'])->middleware('permission:compensation.cycles.update');
    Route::get('/compensation-cycles/{id}/budget-status', [ReviewCycleController::class, 'budgetStatus'])->middleware('permission:compensation.cycles.view');
    Route::get('/compensation-cycles/{id}/team', [ReviewCycleController::class, 'team'])->middleware('permission:compensation.proposals.view');
    Route::post('/compensation-cycles/{id}/launch', [ReviewCycleController::class, 'launch'])->middleware('permission:compensation.cycles.open');
    Route::post('/compensation-cycles/{id}/close-proposals', [ReviewCycleController::class, 'closeProposals'])->middleware('permission:compensation.cycles.submit');
    Route::post('/compensation-cycles/{id}/send-to-finance', [ReviewCycleController::class, 'sendToFinance'])->middleware('permission:compensation.proposals.approve');
    Route::post('/compensation-cycles/{id}/approve', [ReviewCycleController::class, 'approve'])->middleware('permission:compensation.cycles.approve');
    Route::post('/compensation-cycles/{id}/return', [ReviewCycleController::class, 'returnToProposals'])->middleware('permission:compensation.cycles.approve');
    Route::post('/compensation-cycles/{id}/apply', [ReviewCycleController::class, 'apply'])->middleware('permission:compensation.cycles.apply');
    Route::post('/compensation-cycles/{id}/cancel', [ReviewCycleController::class, 'cancel'])->middleware('permission:compensation.cycles.close');

    Route::get('/compensation-proposals', [ProposalController::class, 'index'])->middleware('permission:compensation.proposals.view');
    Route::get('/compensation-proposals/{id}', [ProposalController::class, 'show'])->middleware('permission:compensation.proposals.view');
    Route::patch('/compensation-proposals/{id}', [ProposalController::class, 'update'])->middleware('permission:compensation.proposals.update');
    Route::post('/compensation-proposals/{id}/submit', [ProposalController::class, 'submit'])->middleware('permission:compensation.proposals.submit');
    Route::post('/compensation-proposals/{id}/approve', [ProposalController::class, 'approve'])->middleware('permission:compensation.proposals.approve');
    Route::post('/compensation-proposals/{id}/reject', [ProposalController::class, 'reject'])->middleware('permission:compensation.proposals.reject');
    Route::get('/compensation-proposals/{id}/events', [ProposalController::class, 'events'])->middleware('permission:compensation.proposals.view');
    Route::post('/compensation-proposals/{id}/comments', [ProposalController::class, 'comment'])->middleware('permission:compensation.proposals.view');

    // COM-7 · Cuadro de categorías, política salarial y evidencia de comunicación (Ley 30709).
    Route::get('/pay-equity/category-chart', [PayEquityController::class, 'categoryChart'])->middleware('permission:compensation.pay_equity.view');
    Route::get('/salary-policies', [PayEquityController::class, 'policies'])->middleware('permission:compensation.pay_equity.view');
    Route::post('/salary-policies', [PayEquityController::class, 'storePolicy'])->middleware('permission:compensation.pay_equity.create');
    Route::patch('/salary-policies/{id}', [PayEquityController::class, 'updatePolicy'])->middleware('permission:compensation.pay_equity.update');
    Route::post('/salary-policies/{id}/publish', [PayEquityController::class, 'publish'])->middleware('permission:compensation.pay_equity.update');
    Route::get('/salary-policy-communications', [PayEquityController::class, 'communications'])->middleware('permission:compensation.pay_equity.view');
    Route::get('/me/salary-policy-communications', [PayEquityController::class, 'myCommunications']);
    Route::post('/me/salary-policy-communications/{id}/acknowledge', [PayEquityController::class, 'acknowledge']);

    // COM-8 · Brecha salarial por categoría y sexo.
    Route::get('/pay-equity/report', [PayEquityController::class, 'liveReport'])->middleware('permission:compensation.pay_equity.view');
    Route::get('/pay-equity-reports', [PayEquityController::class, 'reports'])->middleware('permission:compensation.pay_equity.view');
    Route::post('/pay-equity-reports', [PayEquityController::class, 'storeReport'])->middleware('permission:compensation.pay_equity.create');
    Route::get('/pay-equity-reports/{id}', [PayEquityController::class, 'showReport'])->middleware('permission:compensation.pay_equity.view');
    Route::patch('/pay-equity-report-lines/{id}', [PayEquityController::class, 'justifyLine'])->middleware('permission:compensation.pay_equity.update');
    Route::post('/pay-equity-reports/{id}/finalize', [PayEquityController::class, 'finalize'])->middleware('permission:compensation.pay_equity.update');
});
