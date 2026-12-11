<?php

use App\Modules\Unions\Http\Controllers\UnionController as U;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // SIN-1 · Sindicatos; archivar es una acción (regla 3).
    Route::get('/unions', [U::class, 'index'])->middleware('permission:unions.unions.view');
    Route::post('/unions', [U::class, 'store'])->middleware('permission:unions.unions.create');
    Route::get('/unions/{id}', [U::class, 'show'])->middleware('permission:unions.unions.view');
    Route::patch('/unions/{id}', [U::class, 'update'])->middleware('permission:unions.unions.update');
    Route::post('/unions/{id}/archive', [U::class, 'archive'])->middleware('permission:unions.unions.archive');
    // SIN-3 · Cupos de licencia sindical; SIN-2 · relación de aportes del periodo.
    Route::get('/unions/{id}/leave-balances', [U::class, 'leaveBalances'])->middleware('permission:unions.unions.manage_leaves');
    Route::get('/unions/{id}/dues-report', [U::class, 'duesReport'])->middleware('permission:unions.memberships.view');

    // SIN-1 · Afiliación con vigencia (dato sensible, RN-SIN-03).
    Route::get('/union-memberships', [U::class, 'memberships'])->middleware('permission:unions.memberships.view');
    Route::post('/union-memberships', [U::class, 'storeMembership'])->middleware('permission:unions.memberships.create');
    Route::get('/union-memberships/{id}', [U::class, 'membership'])->middleware('permission:unions.memberships.view');
    Route::patch('/union-memberships/{id}', [U::class, 'updateMembership'])->middleware('permission:unions.memberships.update');

    // SIN-4 · Convenios colectivos y cláusulas.
    Route::get('/collective-agreements', [U::class, 'agreements'])->middleware('permission:unions.agreements.view');
    Route::post('/collective-agreements', [U::class, 'storeAgreement'])->middleware('permission:unions.agreements.create');
    Route::get('/collective-agreements/{id}', [U::class, 'agreement'])->middleware('permission:unions.agreements.view');
    Route::patch('/collective-agreements/{id}', [U::class, 'updateAgreement'])->middleware('permission:unions.agreements.update');
    Route::post('/collective-agreements/{id}/activate', [U::class, 'activateAgreement'])->middleware('permission:unions.agreements.activate');
});
