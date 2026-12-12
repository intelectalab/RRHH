<?php

use App\Modules\Expenses\Http\Controllers\ExpensePaymentController;
use App\Modules\Expenses\Http\Controllers\ExpensePolicyController;
use App\Modules\Expenses\Http\Controllers\ExpenseReportController;
use App\Modules\Expenses\Http\Controllers\TravelAdvanceController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // GAS-2 · Categorías (las ve quien registra gastos) y políticas con topes.
    Route::get('/expense-categories', [ExpensePolicyController::class, 'categories'])->middleware('permission:expenses.reports.create');
    Route::post('/expense-categories', [ExpensePolicyController::class, 'storeCategory'])->middleware('permission:expenses.policies.create');
    Route::get('/expense-categories/{id}', [ExpensePolicyController::class, 'showCategory'])->middleware('permission:expenses.policies.view');
    Route::patch('/expense-categories/{id}', [ExpensePolicyController::class, 'updateCategory'])->middleware('permission:expenses.policies.update');
    Route::post('/expense-categories/{id}/archive', [ExpensePolicyController::class, 'archiveCategory'])->middleware('permission:expenses.policies.archive');
    Route::post('/expense-categories/{id}/restore', [ExpensePolicyController::class, 'restoreCategory'])->middleware('permission:expenses.policies.archive');
    Route::get('/expense-policies', [ExpensePolicyController::class, 'index'])->middleware('permission:expenses.policies.view');
    Route::post('/expense-policies', [ExpensePolicyController::class, 'store'])->middleware('permission:expenses.policies.create');
    Route::get('/expense-policies/{id}', [ExpensePolicyController::class, 'show'])->middleware('permission:expenses.policies.view');
    Route::patch('/expense-policies/{id}', [ExpensePolicyController::class, 'update'])->middleware('permission:expenses.policies.update');
    Route::post('/expense-policies/{id}/archive', [ExpensePolicyController::class, 'archive'])->middleware('permission:expenses.policies.archive');

    // GAS-1 · Informes y gastos con comprobante.
    Route::get('/expense-reports', [ExpenseReportController::class, 'index'])->middleware('permission:expenses.reports.view');
    Route::post('/expense-reports', [ExpenseReportController::class, 'store'])->middleware('permission:expenses.reports.create');
    Route::get('/expense-reports/{id}', [ExpenseReportController::class, 'show'])->middleware('permission:expenses.reports.view');
    Route::patch('/expense-reports/{id}', [ExpenseReportController::class, 'update'])->middleware('permission:expenses.reports.update');
    Route::post('/expense-reports/{id}/items', [ExpenseReportController::class, 'storeItem'])->middleware('permission:expenses.reports.update');
    Route::patch('/expense-reports/{id}/items/{item_id}', [ExpenseReportController::class, 'updateItem'])->middleware('permission:expenses.reports.update');
    Route::delete('/expense-reports/{id}/items/{item_id}', [ExpenseReportController::class, 'destroyItem'])->middleware('permission:expenses.reports.update');
    Route::post('/expense-reports/{id}/items/{item_id}/receipt', [ExpenseReportController::class, 'attachReceipt'])->middleware('permission:expenses.reports.update');
    Route::get('/expense-reports/{id}/items/{item_id}/receipt', [ExpenseReportController::class, 'receipt'])->middleware('permission:expenses.reports.view');

    // GAS-3 · ME-32 · Acciones del informe (regla 3).
    Route::post('/expense-reports/{id}/submit', [ExpenseReportController::class, 'submit'])->middleware('permission:expenses.reports.submit');
    Route::post('/expense-reports/{id}/cancel', [ExpenseReportController::class, 'cancel'])->middleware('permission:expenses.reports.update');
    Route::post('/expense-reports/{id}/approve', [ExpenseReportController::class, 'approve'])->middleware('permission:expenses.reports.approve');
    Route::post('/expense-reports/{id}/finance-approve', [ExpenseReportController::class, 'financeApprove'])->middleware('permission:expenses.reports.review');
    Route::post('/expense-reports/{id}/observe', [ExpenseReportController::class, 'observe'])->middleware('permission:expenses.reports.reject');
    Route::post('/expense-reports/{id}/reject', [ExpenseReportController::class, 'reject'])->middleware('permission:expenses.reports.reject');
    Route::post('/expense-reports/{id}/mark-paid', [ExpenseReportController::class, 'markPaid'])->middleware('permission:expenses.reports.mark_paid');

    // GAS-4 · GAS-5 · ME-33 · Viáticos y anticipos.
    Route::get('/travel-advances', [TravelAdvanceController::class, 'index'])->middleware('permission:expenses.advances.view');
    Route::post('/travel-advances/simulate', [TravelAdvanceController::class, 'simulate'])->middleware('permission:expenses.advances.create');
    Route::post('/travel-advances', [TravelAdvanceController::class, 'store'])->middleware('permission:expenses.advances.create');
    Route::get('/travel-advances/{id}', [TravelAdvanceController::class, 'show'])->middleware('permission:expenses.advances.view');
    Route::post('/travel-advances/{id}/approve', [TravelAdvanceController::class, 'approve'])->middleware('permission:expenses.advances.approve');
    Route::post('/travel-advances/{id}/reject', [TravelAdvanceController::class, 'reject'])->middleware('permission:expenses.advances.reject');
    Route::post('/travel-advances/{id}/deliver', [TravelAdvanceController::class, 'deliver'])->middleware('permission:expenses.advances.mark_paid');
    Route::post('/travel-advances/{id}/authorize-deduction', [TravelAdvanceController::class, 'authorizeDeduction'])->middleware('permission:expenses.advances.settle');
    Route::post('/travel-advances/{id}/close', [TravelAdvanceController::class, 'close'])->middleware('permission:expenses.advances.mark_paid');

    // GAS-6 · Reembolso por lote de pagos y asiento contable.
    Route::get('/expense-payment-batches', [ExpensePaymentController::class, 'index'])->middleware('permission:expenses.reports.mark_paid');
    Route::post('/expense-payment-batches', [ExpensePaymentController::class, 'store'])->middleware('permission:expenses.reports.mark_paid');
    Route::get('/expense-payment-batches/{id}', [ExpensePaymentController::class, 'show'])->middleware('permission:expenses.reports.mark_paid');
    Route::post('/expense-payment-batches/{id}/generate', [ExpensePaymentController::class, 'generate'])->middleware('permission:expenses.reports.mark_paid');
    Route::get('/expense-payment-batches/{id}/file', [ExpensePaymentController::class, 'file'])->middleware('permission:expenses.reports.mark_paid');
    Route::post('/expense-payment-batches/{id}/confirm', [ExpensePaymentController::class, 'confirm'])->middleware('permission:expenses.reports.mark_paid');
    Route::post('/expense-payment-batches/{id}/cancel', [ExpensePaymentController::class, 'cancel'])->middleware('permission:expenses.reports.mark_paid');
    Route::post('/expense-accounting-entries', [ExpensePaymentController::class, 'accountingEntry'])->middleware('permission:expenses.reports.review');
});
