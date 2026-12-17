<?php

use App\Modules\Payroll\Http\Controllers\AccountingController;
use App\Modules\Payroll\Http\Controllers\ContractorController;
use App\Modules\Payroll\Http\Controllers\DeclarationComplianceController as Compliance;
use App\Modules\Payroll\Http\Controllers\DeclarationController;
use App\Modules\Payroll\Http\Controllers\FifthCategoryLedgerController;
use App\Modules\Payroll\Http\Controllers\LegalParametersController;
use App\Modules\Payroll\Http\Controllers\LoanController;
use App\Modules\Payroll\Http\Controllers\MyAdvanceController;
use App\Modules\Payroll\Http\Controllers\MyPayslipController;
use App\Modules\Payroll\Http\Controllers\ParallelPayrollController;
use App\Modules\Payroll\Http\Controllers\PayrollConceptController;
use App\Modules\Payroll\Http\Controllers\PayrollEngineController;
use App\Modules\Payroll\Http\Controllers\PayrollIncidentController;
use App\Modules\Payroll\Http\Controllers\PayrollOpeningBalanceController;
use App\Modules\Payroll\Http\Controllers\PayrollPeriodController;
use App\Modules\Payroll\Http\Controllers\PayrollReviewController;
use App\Modules\Payroll\Http\Controllers\PayrollRunController;
use App\Modules\Payroll\Http\Controllers\PayslipController;
use App\Modules\Payroll\Http\Controllers\PublicLaborCostController;
use App\Modules\Payroll\Http\Controllers\SettlementController;
use App\Modules\Payroll\Http\Controllers\SmallBusinessController;
use App\Modules\Payroll\Http\Controllers\SocialBenefitsController;
use App\Modules\Payroll\Http\Controllers\SpecialRegimesController as SpecialRegimes;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // NOM-2 · Regímenes laborales del país (estrategia del paquete) y régimen de cada relación con vigencia.
    Route::get('/payroll-regimes', [PayrollEngineController::class, 'regimes'])->middleware('permission:payroll.regimes.view');
    Route::get('/payroll-regimes/{id}', [PayrollEngineController::class, 'regime'])->middleware('permission:payroll.regimes.view');
    Route::get('/employments/{employment_id}/payroll-regime', [PayrollEngineController::class, 'employmentRegime'])->middleware('permission:payroll.regimes.view');
    Route::post('/employments/{employment_id}/payroll-regime', [PayrollEngineController::class, 'changeEmploymentRegime'])->middleware('permission:people.employments.update');

    // NOM-3 · Revisión de una fórmula antes de guardarla; NOM-4 · orden de cálculo; NOM-5 · banco de pruebas.
    Route::post('/payroll-formulas/validate', [PayrollEngineController::class, 'validateFormula'])->middleware('permission:payroll.concepts.test');
    Route::get('/payroll-calculation-order', [PayrollEngineController::class, 'order'])->middleware('permission:payroll.concepts.view');
    Route::post('/payroll-test-bench', [PayrollEngineController::class, 'bench'])->middleware('permission:payroll.concepts.test');

    // NOM-8 · Corridas en segundo plano con avance, reanudación y descarte; NOM-6 · resultado por relación,
    // líneas y explicación de cada monto; NOM-7 · recálculo retroactivo de una relación.
    Route::get('/payroll-runs', [PayrollRunController::class, 'index'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-runs', [PayrollRunController::class, 'store'])->middleware('permission:payroll.periods.calculate');
    Route::get('/payroll-runs/{id}', [PayrollRunController::class, 'show'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-runs/{id}/resume', [PayrollRunController::class, 'resume'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-runs/{id}/discard', [PayrollRunController::class, 'discard'])->middleware('permission:payroll.periods.calculate');
    Route::get('/payroll-runs/{id}/employments', [PayrollRunController::class, 'employments'])->middleware('permission:payroll.periods.view');
    Route::get('/payroll-run-employments/{id}/lines', [PayrollRunController::class, 'lines'])->middleware('permission:payroll.results.view');
    Route::get('/payroll-run-lines/{id}/explanation', [PayrollRunController::class, 'explanation'])->middleware('permission:payroll.results.trace.view');
    Route::post('/employments/{employment_id}/payroll-retroactive', [PayrollRunController::class, 'retroactive'])->middleware('permission:payroll.periods.calculate');

    // NOM-10 · Micro y pequeña empresa: ventas y dotación anuales, estado del régimen y cambio masivo.
    Route::get('/legal-entity-annual-figures', [SmallBusinessController::class, 'index'])->middleware('permission:payroll.entity_annual_figures.view');
    Route::post('/legal-entity-annual-figures', [SmallBusinessController::class, 'store'])->middleware('permission:payroll.entity_annual_figures.create');
    Route::get('/legal-entity-annual-figures/{id}', [SmallBusinessController::class, 'show'])->middleware('permission:payroll.entity_annual_figures.view');
    Route::patch('/legal-entity-annual-figures/{id}', [SmallBusinessController::class, 'update'])->middleware('permission:payroll.entity_annual_figures.update');
    Route::get('/legal-entities/{id}/small-business-status', [SmallBusinessController::class, 'status'])->middleware('permission:payroll.entity_annual_figures.view');
    Route::post('/legal-entities/{id}/labor-regime-change', [SmallBusinessController::class, 'changeRegime'])->middleware('permission:org.legal_entities.update');

    // NOM-11 · Construcción civil: obras (costo en UIT y si aplica el régimen) y categoría del trabajador por obra con vigencia.
    Route::get('/construction-works', [SpecialRegimes::class, 'works'])->middleware('permission:payroll.construction_works.view');
    Route::post('/construction-works', [SpecialRegimes::class, 'storeWork'])->middleware('permission:payroll.construction_works.create');
    Route::get('/construction-works/{id}', [SpecialRegimes::class, 'work'])->middleware('permission:payroll.construction_works.view');
    Route::patch('/construction-works/{id}', [SpecialRegimes::class, 'updateWork'])->middleware('permission:payroll.construction_works.update');
    Route::post('/construction-works/{id}/finish', [SpecialRegimes::class, 'finishWork'])->middleware('permission:payroll.construction_works.finish');
    Route::get('/construction-assignments', [SpecialRegimes::class, 'assignments'])->middleware('permission:payroll.construction_assignments.view');
    Route::post('/construction-assignments', [SpecialRegimes::class, 'storeAssignment'])->middleware('permission:payroll.construction_assignments.create');
    Route::get('/construction-assignments/{id}', [SpecialRegimes::class, 'assignment'])->middleware('permission:payroll.construction_assignments.view');
    Route::post('/construction-assignments/{id}/cancel', [SpecialRegimes::class, 'cancelAssignment'])->middleware('permission:payroll.construction_assignments.cancel');

    // NOM-12 · Agrario: opción del trabajador sobre gratificación y CTS (vigencia y documento) y convocatorias de temporada.
    Route::get('/agrarian-benefit-options', [SpecialRegimes::class, 'agrarianOptions'])->middleware('permission:payroll.agrarian_benefit_options.view');
    Route::post('/agrarian-benefit-options', [SpecialRegimes::class, 'storeAgrarianOption'])->middleware('permission:payroll.agrarian_benefit_options.create');
    Route::get('/agrarian-benefit-options/{id}', [SpecialRegimes::class, 'agrarianOption'])->middleware('permission:payroll.agrarian_benefit_options.view');
    Route::get('/legal-entities/{id}/agrarian-preferential-workers', [SpecialRegimes::class, 'preferentialWorkers'])->middleware('permission:payroll.agrarian_season_calls.view');
    Route::get('/agrarian-season-calls', [SpecialRegimes::class, 'seasonCalls'])->middleware('permission:payroll.agrarian_season_calls.view');
    Route::post('/agrarian-season-calls', [SpecialRegimes::class, 'storeSeasonCall'])->middleware('permission:payroll.agrarian_season_calls.create');
    Route::get('/agrarian-season-calls/{id}', [SpecialRegimes::class, 'seasonCall'])->middleware('permission:payroll.agrarian_season_calls.view');
    Route::post('/agrarian-season-calls/{id}/send', [SpecialRegimes::class, 'sendSeasonCall'])->middleware('permission:payroll.agrarian_season_calls.send');
    Route::post('/agrarian-season-calls/{id}/close', [SpecialRegimes::class, 'closeSeasonCall'])->middleware('permission:payroll.agrarian_season_calls.close');

    // PER-1 · Grupos y periodos de planilla (ME-19); calcular, simular y registrar el pago llegan con PER-4, PER-7 y PER-10.
    Route::get('/payroll-groups', [PayrollPeriodController::class, 'groups'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-groups', [PayrollPeriodController::class, 'storeGroup'])->middleware('permission:payroll.payroll_groups.update');
    Route::get('/payroll-groups/{id}', [PayrollPeriodController::class, 'group'])->middleware('permission:payroll.periods.view');
    Route::patch('/payroll-groups/{id}', [PayrollPeriodController::class, 'updateGroup'])->middleware('permission:payroll.payroll_groups.update');
    Route::post('/payroll-groups/{id}/members', [PayrollPeriodController::class, 'assignMember'])->middleware('permission:payroll.payroll_groups.update');
    Route::get('/payroll-periods', [PayrollPeriodController::class, 'index'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-periods', [PayrollPeriodController::class, 'store'])->middleware('permission:payroll.periods.create');
    Route::get('/payroll-periods/{id}', [PayrollPeriodController::class, 'show'])->middleware('permission:payroll.periods.view');
    Route::get('/payroll-periods/{id}/population', [PayrollPeriodController::class, 'population'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-periods/{id}/close-incidents', [PayrollPeriodController::class, 'closeIncidents'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-periods/{id}/reopen-incidents', [PayrollPeriodController::class, 'reopenIncidents'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-periods/{id}/submit', [PayrollPeriodController::class, 'submit'])->middleware('permission:payroll.periods.submit');
    Route::post('/payroll-periods/{id}/approve', [PayrollPeriodController::class, 'approve'])->middleware('permission:payroll.periods.approve');
    Route::post('/payroll-periods/{id}/reject', [PayrollPeriodController::class, 'reject'])->middleware('permission:payroll.periods.reject');
    Route::post('/payroll-periods/{id}/close', [PayrollPeriodController::class, 'close'])->middleware('permission:payroll.periods.close');
    Route::post('/payroll-periods/{id}/reopen', [PayrollPeriodController::class, 'reopen'])->middleware('permission:payroll.periods.reopen');
    Route::post('/payroll-periods/{id}/calculate', [PayrollPeriodController::class, 'calculate'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-periods/{id}/reopen-calculation', [PayrollPeriodController::class, 'reopenCalculation'])->middleware('permission:payroll.periods.calculate');

    // PER-2 · Incidencias del periodo.
    Route::get('/payroll-incidents', [PayrollIncidentController::class, 'index'])->middleware('permission:payroll.incidents.view');
    Route::post('/payroll-incidents', [PayrollIncidentController::class, 'store'])->middleware('permission:payroll.incidents.create');
    Route::get('/payroll-incidents/{id}', [PayrollIncidentController::class, 'show'])->middleware('permission:payroll.incidents.view');
    Route::patch('/payroll-incidents/{id}', [PayrollIncidentController::class, 'update'])->middleware('permission:payroll.incidents.update');
    Route::delete('/payroll-incidents/{id}', [PayrollIncidentController::class, 'destroy'])->middleware('permission:payroll.incidents.delete');
    Route::post('/payroll-incidents/{id}/approve', [PayrollIncidentController::class, 'approve'])->middleware('permission:payroll.incidents.approve');
    Route::post('/payroll-incidents/{id}/reject', [PayrollIncidentController::class, 'reject'])->middleware('permission:payroll.incidents.approve');
    Route::post('/payroll-periods/{id}/incidents/bulk', [PayrollIncidentController::class, 'bulk'])->middleware('permission:payroll.incidents.create');

    // PER-3 · Consumo de ausencias y vacaciones con corte registrado.
    Route::post('/payroll-periods/{id}/consume-time', [PayrollPeriodController::class, 'consumeTime'])->middleware('permission:payroll.incidents.create');
    Route::get('/payroll-periods/{id}/time-summary', [PayrollPeriodController::class, 'timeSummary'])->middleware('permission:payroll.periods.view');

    // PER-7 · Simulación, comparación con el periodo anterior, anomalías explicadas y umbrales de variación.
    Route::post('/payroll-periods/{id}/simulate', [PayrollPeriodController::class, 'simulate'])->middleware('permission:payroll.periods.simulate');
    Route::get('/payroll-periods/{id}/variance', [PayrollReviewController::class, 'variance'])->middleware('permission:payroll.periods.view');
    Route::get('/payroll-periods/{id}/anomalies', [PayrollReviewController::class, 'anomalies'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-run-anomalies/{id}/review', [PayrollReviewController::class, 'reviewAnomaly'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-run-anomalies/{id}/dismiss', [PayrollReviewController::class, 'dismissAnomaly'])->middleware('permission:payroll.periods.calculate');
    Route::get('/payroll-variance-thresholds', [PayrollReviewController::class, 'thresholds'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-variance-thresholds', [PayrollReviewController::class, 'storeThreshold'])->middleware('permission:payroll.periods.calculate');
    Route::delete('/payroll-variance-thresholds/{id}', [PayrollReviewController::class, 'destroyThreshold'])->middleware('permission:payroll.periods.calculate');
    // PER-9 · Planilla complementaria de un periodo cerrado.
    Route::post('/payroll-periods/{id}/complementary', [PayrollPeriodController::class, 'complementary'])->middleware('permission:payroll.periods.create');
    // PER-10 · Lotes de pago por banco, archivo bancario, confirmación y registro del pago del periodo.
    // BSO-2 y BSO-3 · Depósitos de CTS y distribución de utilidades.
    Route::get('/payroll-periods/{id}/cts-deposits', [SocialBenefitsController::class, 'ctsDeposits'])->middleware('permission:payroll.benefit_runs.view');
    Route::post('/cts-deposits/{id}/deposit', [SocialBenefitsController::class, 'deposit'])->middleware('permission:payroll.benefit_runs.manage_cts');
    Route::get('/profit-sharing-distributions', [SocialBenefitsController::class, 'index'])->middleware('permission:payroll.benefit_runs.view');
    Route::post('/profit-sharing-distributions', [SocialBenefitsController::class, 'store'])->middleware('permission:payroll.benefit_runs.configure_profit_sharing');
    Route::get('/profit-sharing-distributions/{id}', [SocialBenefitsController::class, 'show'])->middleware('permission:payroll.benefit_runs.view');
    Route::post('/profit-sharing-distributions/{id}/calculate', [SocialBenefitsController::class, 'calculate'])->middleware('permission:payroll.benefit_runs.configure_profit_sharing');
    Route::post('/profit-sharing-distributions/{id}/approve', [SocialBenefitsController::class, 'approve'])->middleware('permission:payroll.benefit_runs.approve');

    // LIQ-1 a LIQ-4 · Liquidación de beneficios sociales (ME-23) y su simulador.
    Route::get('/settlements', [SettlementController::class, 'index'])->middleware('permission:payroll.settlements.view');
    Route::post('/settlements', [SettlementController::class, 'store'])->middleware('permission:payroll.settlements.create');
    Route::post('/settlements/simulate', [SettlementController::class, 'simulate'])->middleware('permission:payroll.settlements.simulate');
    Route::get('/settlements/{id}', [SettlementController::class, 'show'])->middleware('permission:payroll.settlements.view');
    Route::patch('/settlements/{id}', [SettlementController::class, 'update'])->middleware('permission:payroll.settlements.update');
    Route::post('/settlements/{id}/calculate', [SettlementController::class, 'calculate'])->middleware('permission:payroll.settlements.calculate');
    Route::post('/settlements/{id}/submit', [SettlementController::class, 'submit'])->middleware('permission:payroll.settlements.calculate');
    Route::post('/settlements/{id}/approve', [SettlementController::class, 'approve'])->middleware('permission:payroll.settlements.approve');
    Route::post('/settlements/{id}/return', [SettlementController::class, 'return'])->middleware('permission:payroll.settlements.approve');
    Route::post('/settlements/{id}/mark-paid', [SettlementController::class, 'markPaid'])->middleware('permission:payroll.settlements.mark_paid');
    Route::post('/settlements/{id}/documents', [SettlementController::class, 'documents'])->middleware('permission:payroll.settlements.mark_paid');
    Route::post('/settlements/{id}/deliver-documents', [SettlementController::class, 'deliverDocuments'])->middleware('permission:payroll.settlements.mark_paid');
    Route::post('/settlements/{id}/void', [SettlementController::class, 'void'])->middleware('permission:payroll.settlements.void');
    Route::get('/payroll-periods/{id}/payment-batches', [PayrollReviewController::class, 'batches'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-periods/{id}/payment-batches', [PayrollReviewController::class, 'prepareBatches'])->middleware('permission:payroll.periods.mark_paid');
    Route::post('/payroll-periods/{id}/mark-paid', [PayrollPeriodController::class, 'markPaid'])->middleware('permission:payroll.periods.mark_paid');
    Route::get('/payroll-payment-batches/{id}', [PayrollReviewController::class, 'batch'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-payment-batches/{id}/generate', [PayrollReviewController::class, 'generateBatch'])->middleware('permission:payroll.periods.mark_paid');
    Route::get('/payroll-payment-batches/{id}/file', [PayrollReviewController::class, 'downloadBatch'])->middleware('permission:payroll.periods.mark_paid');
    Route::post('/payroll-payment-batches/{id}/confirm', [PayrollReviewController::class, 'confirmBatch'])->middleware('permission:payroll.periods.mark_paid');
    Route::post('/payroll-payment-batches/{id}/cancel', [PayrollReviewController::class, 'cancelBatch'])->middleware('permission:payroll.periods.mark_paid');
    // INT-3 · Envío por la conexión directa del banco con doble aprobación; el archivo sigue como alternativa.
    Route::post('/payroll-payment-batches/{id}/request-transmission', [PayrollReviewController::class, 'requestTransmission'])->middleware('permission:integrations.bank.request_transmission');
    Route::post('/payroll-payment-batches/{id}/approve-transmission', [PayrollReviewController::class, 'approveTransmission'])->middleware('permission:integrations.bank.approve_transmission');
    Route::post('/payroll-payment-batches/{id}/fetch-results', [PayrollReviewController::class, 'fetchTransmissionResults'])->middleware('permission:integrations.bank.request_transmission');
    // CPT-1 a CPT-4 · Conceptos: catálogo con versiones, borrador, revisión, probador, publicación, retiro,
    // duplicado, afectaciones por base y contabilización por concepto.
    Route::get('/payroll-concepts', [PayrollConceptController::class, 'index'])->middleware('permission:payroll.concepts.view');
    Route::post('/payroll-concepts', [PayrollConceptController::class, 'store'])->middleware('permission:payroll.concepts.create');
    Route::get('/payroll-concepts/{id}', [PayrollConceptController::class, 'show'])->whereUuid('id')->middleware('permission:payroll.concepts.view');
    Route::patch('/payroll-concepts/{id}', [PayrollConceptController::class, 'update'])->whereUuid('id')->middleware('permission:payroll.concepts.update');
    Route::post('/payroll-concepts/{id}/validate', [PayrollConceptController::class, 'validateDraft'])->whereUuid('id')->middleware('permission:payroll.concepts.update');
    Route::post('/payroll-concepts/{id}/test', [PayrollConceptController::class, 'test'])->whereUuid('id')->middleware('permission:payroll.concepts.test');
    Route::post('/payroll-concepts/{id}/publish', [PayrollConceptController::class, 'publish'])->whereUuid('id')->middleware('permission:payroll.concepts.publish');
    Route::post('/payroll-concepts/{id}/retire', [PayrollConceptController::class, 'retire'])->whereUuid('id')->middleware('permission:payroll.concepts.retire');
    Route::post('/payroll-concepts/{id}/duplicate', [PayrollConceptController::class, 'duplicate'])->whereUuid('id')->middleware('permission:payroll.concepts.create');
    Route::put('/payroll-concepts/{id}/accounting', [PayrollConceptController::class, 'replaceAccounting'])->whereUuid('id')->middleware('permission:payroll.concepts.map');
    Route::get('/payroll-concept-bases', [PayrollConceptController::class, 'bases'])->middleware('permission:payroll.concepts.view');
    Route::get('/payroll-affectation-matrix', [PayrollConceptController::class, 'matrix'])->middleware('permission:payroll.concepts.view');
    Route::get('/payroll-accounting-check', [PayrollConceptController::class, 'accountingCheck'])->middleware('permission:payroll.concepts.view');
    Route::get('/accounting-accounts', [PayrollConceptController::class, 'accounts'])->middleware('permission:payroll.concepts.view');
    Route::post('/accounting-accounts', [PayrollConceptController::class, 'storeAccount'])->middleware('permission:payroll.accounting_accounts.update');
    Route::patch('/accounting-accounts/{id}', [PayrollConceptController::class, 'updateAccount'])->whereUuid('id')->middleware('permission:payroll.accounting_accounts.update');
    // PAR-1 · Parámetros legales con vigencia (valores del país: solo lectura; la organización registra los propios).
    Route::get('/legal-parameters', [LegalParametersController::class, 'index'])->middleware('permission:payroll.legal_parameters.view');
    Route::get('/legal-parameters/{id}', [LegalParametersController::class, 'show'])->middleware('permission:payroll.legal_parameters.view');
    Route::post('/legal-parameters/{id}/add-value', [LegalParametersController::class, 'addValue'])->middleware('permission:payroll.legal_parameters.add_value');
    Route::post('/legal-parameters/{id}/confirm', [LegalParametersController::class, 'confirm'])->middleware('permission:payroll.legal_parameters.confirm');
    // PAR-2 · PAR-3 · PAR-5 · Tablas por AFP, escala de quinta y parámetros de cada régimen.
    Route::get('/pension-fund-rates', [LegalParametersController::class, 'pensionFundRates'])->middleware('permission:payroll.legal_parameters.view');
    Route::get('/fifth-category-scale', [LegalParametersController::class, 'fifthCategory'])->middleware('permission:payroll.legal_parameters.view');
    Route::get('/payroll-regimes/{id}/parameters', [LegalParametersController::class, 'regimeParameters'])->middleware('permission:payroll.regimes.view');
    // PAR-6 · Tablas salariales por convenio (lotes de parámetros) y su verificación contra el acta.
    Route::get('/wage-tables', [LegalParametersController::class, 'wageTables'])->middleware('permission:payroll.wage_tables.view');
    Route::get('/wage-tables/{id}', [LegalParametersController::class, 'wageTable'])->middleware('permission:payroll.wage_tables.view');
    Route::post('/wage-tables/{id}/verify', [LegalParametersController::class, 'verifyWageTable'])->middleware('permission:payroll.wage_tables.verify');
    // PAR-7 · Novedades normativas con los periodos que tocan.
    Route::get('/legal-updates', [LegalParametersController::class, 'legalUpdates'])->middleware('permission:payroll.legal_parameters.view');
    // PER-11 · Libro de retenciones de quinta (solo lectura) y resumen del ejercicio con su conciliación.
    Route::get('/fifth-category-ledger', [FifthCategoryLedgerController::class, 'index'])->middleware('permission:payroll.fifth_category_ledger.view');
    Route::get('/fifth-category-ledger/{id}', [FifthCategoryLedgerController::class, 'show'])->whereUuid('id')->middleware('permission:payroll.fifth_category_ledger.view');
    Route::get('/employments/{employment_id}/fifth-category-summary', [FifthCategoryLedgerController::class, 'summary'])->middleware('permission:payroll.fifth_category_ledger.view');
    // PER-12 · Acumulados del ejercicio traídos del sistema anterior (se cargan con el importador payroll_balances).
    Route::get('/payroll-opening-balances', [PayrollOpeningBalanceController::class, 'index'])->middleware('permission:payroll.incidents.view');
    // PER-13 · Planilla en paralelo: comparación con el resultado del sistema anterior (importación legacy_payroll_results).
    Route::get('/payroll-periods/{id}/parallel-comparisons', [ParallelPayrollController::class, 'index'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-periods/{id}/parallel-comparisons', [ParallelPayrollController::class, 'store'])->middleware('permission:payroll.periods.calculate');
    Route::get('/payroll-parallel-comparisons/{id}', [ParallelPayrollController::class, 'show'])->middleware('permission:payroll.periods.view');
    Route::get('/payroll-parallel-comparisons/{id}/download', [ParallelPayrollController::class, 'export'])->middleware('permission:payroll.periods.view');
    Route::post('/payroll-parallel-comparisons/{id}/mark-ready', [ParallelPayrollController::class, 'markReady'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-parallel-comparisons/{id}/reopen', [ParallelPayrollController::class, 'reopen'])->middleware('permission:payroll.periods.calculate');
    Route::post('/payroll-parallel-differences/{id}/explain', [ParallelPayrollController::class, 'explain'])->middleware('permission:payroll.periods.calculate');
    // CUM-9 · Tablero mínimo de obligaciones de planilla y su responsable por empresa.
    Route::get('/payroll-obligations', [ParallelPayrollController::class, 'obligations'])->middleware('permission:payroll.periods.view');
    Route::put('/payroll-obligations/{code}/responsible', [ParallelPayrollController::class, 'assign'])->middleware('permission:payroll.payroll_groups.update');
    // BOL-1 a BOL-5 · Boletas de pago: generación y publicación del periodo, historial, PDF, entrega y explicación.
    Route::post('/payroll-periods/{id}/payslips', [PayslipController::class, 'generate'])->middleware('permission:payroll.payslips.publish');
    Route::post('/payroll-periods/{id}/payslips/publish', [PayslipController::class, 'publishPeriod'])->middleware('permission:payroll.payslips.publish');
    Route::get('/payroll-periods/{id}/payslip-summary', [PayslipController::class, 'summary'])->middleware('permission:payroll.payslips.view');
    Route::get('/payslips', [PayslipController::class, 'index'])->middleware('permission:payroll.payslips.view');
    Route::post('/payslips/bulk-download', [PayslipController::class, 'bulkDownload'])->middleware('permission:payroll.payslips.bulk_download');
    Route::get('/payslips/{id}', [PayslipController::class, 'show'])->middleware('permission:payroll.payslips.view');
    Route::get('/payslips/{id}/file', [PayslipController::class, 'file'])->middleware('permission:payroll.payslips.view');
    Route::get('/payslips/{id}/explanation', [PayslipController::class, 'explanation'])->middleware('permission:payroll.payslips.view');
    Route::get('/payslips/{id}/deliveries', [PayslipController::class, 'deliveries'])->middleware('permission:payroll.payslips.view');
    Route::post('/payslips/{id}/publish', [PayslipController::class, 'publish'])->middleware('permission:payroll.payslips.publish');
    Route::post('/payslips/{id}/void', [PayslipController::class, 'void'])->middleware('permission:payroll.payslips.void');
    Route::post('/payslips/{id}/deliver-printed', [PayslipController::class, 'deliverPrinted'])->middleware('permission:payroll.payslips.publish');
    Route::get('/me/payslips', [MyPayslipController::class, 'index']);
    Route::get('/me/payslips/{id}', [MyPayslipController::class, 'show']);
    Route::get('/me/payslips/{id}/file', [MyPayslipController::class, 'file']);
    Route::post('/me/payslips/{id}/acknowledge', [MyPayslipController::class, 'acknowledge']);
    Route::get('/me/payslips/{id}/explanation', [MyPayslipController::class, 'explanation']);
    // DEC-1 · Mapeo de conceptos a la Tabla 22 (vigencia) y verificación de los conceptos usados en un periodo.
    Route::get('/statutory-mapping-check', [DeclarationController::class, 'mappingCheck'])->middleware('permission:payroll.declaration_files.view');
    Route::get('/payroll-concepts/{id}/statutory-mappings', [DeclarationController::class, 'conceptMappings'])->middleware('permission:payroll.concepts.view');
    Route::get('/statutory-file-layouts', [DeclarationController::class, 'layouts'])->middleware('permission:payroll.file_layouts.view');
    Route::get('/statutory-file-layouts/{id}', [DeclarationController::class, 'layoutShow'])->middleware('permission:payroll.file_layouts.view');
    // DEC-2 · DEC-3 · DEC-4 · Declaraciones (PLAME, T-Registro, AFPnet): validación previa, archivos, presentación y rectificatoria (ME-24).
    Route::get('/declaration-files', [DeclarationController::class, 'index'])->middleware('permission:payroll.declaration_files.view');
    Route::post('/declaration-files', [DeclarationController::class, 'store'])->middleware('permission:payroll.declaration_files.create');
    Route::post('/declaration-files/preview', [DeclarationController::class, 'preview'])->middleware('permission:payroll.declaration_files.create');
    Route::get('/declaration-files/{id}', [DeclarationController::class, 'show'])->whereUuid('id')->middleware('permission:payroll.declaration_files.view');
    Route::post('/declaration-files/{id}/validate', [DeclarationController::class, 'validateFiling'])->middleware('permission:payroll.declaration_files.validate');
    Route::post('/declaration-files/{id}/mark-submitted', [DeclarationController::class, 'markSubmitted'])->middleware('permission:payroll.declaration_files.mark_submitted');
    Route::post('/declaration-files/{id}/accept', [DeclarationController::class, 'accept'])->middleware('permission:payroll.declaration_files.mark_submitted');
    Route::post('/declaration-files/{id}/observe', [DeclarationController::class, 'observe'])->middleware('permission:payroll.declaration_files.mark_submitted');
    Route::post('/declaration-files/{id}/rectify', [DeclarationController::class, 'rectify'])->middleware('permission:payroll.declaration_files.rectify');
    Route::get('/declaration-files/{id}/files', [DeclarationController::class, 'files'])->middleware('permission:payroll.declaration_files.view');
    Route::get('/declaration-files/{id}/files/{file_id}/file', [DeclarationController::class, 'download'])->middleware('permission:payroll.declaration_files.view');
    Route::get('/registry-events', [DeclarationController::class, 'registryEvents'])->middleware('permission:payroll.declaration_files.view');
    Route::post('/registry-events/sync', [DeclarationController::class, 'syncRegistry'])->middleware('permission:payroll.declaration_files.create');
    Route::get('/registry-reconciliation', [DeclarationController::class, 'reconciliation'])->middleware('permission:payroll.declaration_files.view');
    // DEC-7 · Bitácora de declaraciones: lo que falta por empresa y periodo, responsable, pago y constancia.
    Route::get('/declaration-log', [Compliance::class, 'log'])->middleware('permission:payroll.declaration_files.view');
    Route::patch('/declaration-files/{id}', [Compliance::class, 'updateFiling'])->middleware('permission:payroll.declaration_files.mark_submitted');
    Route::post('/declaration-files/{id}/register-payment', [Compliance::class, 'registerPayment'])->middleware('permission:payroll.declaration_files.mark_submitted');
    // DEC-8 · Ficha del registro laboral con vigencia y validación previa al alta (TR-01 a TR-22).
    Route::get('/employments/{employment_id}/registry-profiles', [Compliance::class, 'profiles'])->middleware('permission:payroll.registry_profiles.view');
    Route::post('/employments/{employment_id}/registry-profiles', [Compliance::class, 'saveProfile'])->middleware('permission:payroll.registry_profiles.create');
    Route::get('/employments/{employment_id}/registry-profiles/{id}', [Compliance::class, 'profile'])->middleware('permission:payroll.registry_profiles.view');
    Route::post('/employments/{employment_id}/registry-profiles/{id}/validate', [Compliance::class, 'validateProfile'])->middleware('permission:payroll.registry_profiles.validate');
    Route::post('/employments/{employment_id}/registry-validation', [Compliance::class, 'registryValidation'])->middleware('permission:payroll.registry_profiles.view');
    // DEC-9 · Declaración jurada de rentas de otros empleadores (RRHH y portal).
    Route::get('/external-income-declarations', [Compliance::class, 'incomeIndex'])->middleware('permission:payroll.external_income_declarations.view');
    Route::post('/external-income-declarations', [Compliance::class, 'incomeStore'])->middleware('permission:payroll.external_income_declarations.create');
    Route::get('/external-income-declarations/{id}', [Compliance::class, 'incomeShow'])->middleware('permission:payroll.external_income_declarations.view');
    Route::post('/external-income-declarations/{id}/validate', [Compliance::class, 'incomeValidate'])->middleware('permission:payroll.external_income_declarations.validate');
    Route::post('/external-income-declarations/{id}/reject', [Compliance::class, 'incomeReject'])->middleware('permission:payroll.external_income_declarations.reject');
    Route::post('/external-income-declarations/{id}/supersede', [Compliance::class, 'incomeSupersede'])->middleware('permission:payroll.external_income_declarations.supersede');
    Route::get('/me/external-income-declarations', [Compliance::class, 'myIncome']);
    Route::post('/me/external-income-declarations', [Compliance::class, 'myIncomeStore']);
    // DEC-11 · Devoluciones de excesos de retención de quinta (ME-49).
    Route::get('/fifth-category-refunds', [Compliance::class, 'refundIndex'])->middleware('permission:payroll.fifth_category_refunds.view');
    Route::post('/fifth-category-refunds', [Compliance::class, 'refundStore'])->middleware('permission:payroll.fifth_category_refunds.create');
    Route::get('/fifth-category-refunds/{id}', [Compliance::class, 'refundShow'])->middleware('permission:payroll.fifth_category_refunds.view');
    Route::post('/fifth-category-refunds/{id}/refund', [Compliance::class, 'refundRefund'])->middleware('permission:payroll.fifth_category_refunds.refund');
    Route::post('/fifth-category-refunds/{id}/compensate', [Compliance::class, 'refundCompensate'])->middleware('permission:payroll.fifth_category_refunds.compensate');
    Route::post('/fifth-category-refunds/{id}/request-authority-refund', [Compliance::class, 'refundRequestAuthority'])->middleware('permission:payroll.fifth_category_refunds.request_authority_refund');
    Route::post('/fifth-category-refunds/{id}/close', [Compliance::class, 'refundClose'])->middleware('permission:payroll.fifth_category_refunds.close');
    // DEC-5 · Plantillas de archivo bancario (ADR 0020): un banco nuevo es una plantilla, sin programar.
    Route::get('/bank-file-templates', [DeclarationController::class, 'bankTemplates'])->middleware('permission:payroll.declaration_files.view');
    Route::post('/bank-file-templates', [DeclarationController::class, 'createBankTemplate'])->middleware('permission:payroll.file_formats.update');
    Route::patch('/bank-file-templates/{id}', [DeclarationController::class, 'updateBankTemplate'])->middleware('permission:payroll.file_formats.update');
    // DEC-6 · Certificados de rentas y retenciones de quinta desde el libro (PER-11).
    Route::get('/withholding-certificates', [DeclarationController::class, 'certificates'])->middleware('permission:payroll.fifth_category_ledger.view');
    Route::post('/withholding-certificates', [DeclarationController::class, 'issueCertificate'])->middleware('permission:payroll.declaration_files.create');
    Route::get('/withholding-certificates/{id}/certificate', [DeclarationController::class, 'downloadCertificate'])->middleware('permission:payroll.fifth_category_ledger.view');

    // PRV-1 · Provisiones mensuales de gratificación, CTS y vacaciones; conciliación provisión frente a pago.
    Route::get('/provision-runs', [AccountingController::class, 'provisionRuns'])->middleware('permission:payroll.provisions.view');
    Route::post('/provision-runs', [AccountingController::class, 'calculateProvisions'])->middleware('permission:payroll.accounting_entries.create');
    Route::get('/provision-runs/{id}', [AccountingController::class, 'provisionRun'])->middleware('permission:payroll.provisions.view');
    Route::get('/provision-runs/{id}/reconciliation', [AccountingController::class, 'reconciliation'])->middleware('permission:payroll.provisions.view');
    Route::get('/provisions', [AccountingController::class, 'provisions'])->middleware('permission:payroll.provisions.view');
    // PRV-2 · PRV-3 · Asientos contables con detalle hasta concepto y trabajador; exportación y contabilización.
    Route::get('/accounting-entries', [AccountingController::class, 'entries'])->middleware('permission:payroll.accounting_entries.view');
    Route::post('/accounting-entries', [AccountingController::class, 'storeEntry'])->middleware('permission:payroll.accounting_entries.create');
    Route::get('/accounting-entries/{id}', [AccountingController::class, 'entry'])->middleware('permission:payroll.accounting_entries.view');
    Route::get('/accounting-entries/{id}/drilldown', [AccountingController::class, 'drilldown'])->middleware('permission:payroll.accounting_entries.view');
    Route::post('/accounting-entries/{id}/post', [AccountingController::class, 'post'])->middleware('permission:payroll.accounting_entries.post');
    Route::post('/accounting-entries/{id}/export', [AccountingController::class, 'export'])->middleware('permission:payroll.accounting_entries.export');
    Route::post('/accounting-entries/{id}/reverse', [AccountingController::class, 'reverse'])->middleware('permission:payroll.accounting_entries.create');
    Route::get('/accounting-entries/{id}/exports', [AccountingController::class, 'exportHistory'])->middleware('permission:payroll.accounting_entries.view');
    Route::get('/accounting-exports/{id}/download', [AccountingController::class, 'download'])->middleware('permission:payroll.accounting_entries.export');
    Route::get('/accounting-export-templates', [AccountingController::class, 'templates'])->middleware('permission:payroll.accounting_entries.view');
    Route::post('/accounting-export-templates', [AccountingController::class, 'storeTemplate'])->middleware('permission:payroll.accounting_accounts.update');
    Route::patch('/accounting-export-templates/{id}', [AccountingController::class, 'updateTemplate'])->middleware('permission:payroll.accounting_accounts.update');
    // PRV-4 · Costo laboral del mes por empresa, unidad y centro de costo.
    Route::get('/labor-cost', [AccountingController::class, 'laborCost'])->middleware('permission:payroll.accounting_entries.view');

    // LOC-1 · Prestadores de servicios (locadores), contratos de servicios y suspensión de retenciones.
    Route::get('/contractors', [ContractorController::class, 'index'])->middleware('permission:payroll.contractors.view');
    Route::post('/contractors', [ContractorController::class, 'store'])->middleware('permission:payroll.contractors.create');
    Route::get('/contractors/{id}', [ContractorController::class, 'show'])->middleware('permission:payroll.contractors.view');
    Route::patch('/contractors/{id}', [ContractorController::class, 'update'])->middleware('permission:payroll.contractors.update');
    Route::post('/contractors/{id}/end', [ContractorController::class, 'end'])->middleware('permission:payroll.contractors.end');
    Route::post('/contractors/{id}/engagements', [ContractorController::class, 'storeEngagement'])->middleware('permission:payroll.contractors.create');
    Route::patch('/contractor-engagements/{id}', [ContractorController::class, 'updateEngagement'])->middleware('permission:payroll.contractors.update');
    Route::post('/contractor-engagements/{id}/activate', [ContractorController::class, 'activateEngagement'])->middleware('permission:payroll.contractors.update');
    Route::post('/contractor-engagements/{id}/end', [ContractorController::class, 'endEngagement'])->middleware('permission:payroll.contractors.end');
    Route::post('/contractor-engagements/{id}/cancel', [ContractorController::class, 'cancelEngagement'])->middleware('permission:payroll.contractors.update');
    Route::post('/contractor-engagements/{id}/renew', [ContractorController::class, 'renewEngagement'])->middleware('permission:payroll.contractors.create');
    Route::post('/contractors/{id}/withholding-suspensions', [ContractorController::class, 'storeSuspension'])->middleware('permission:payroll.contractors.update');
    Route::post('/contractor-withholding-suspensions/{id}/revoke', [ContractorController::class, 'revokeSuspension'])->middleware('permission:payroll.contractors.update');
    // LOC-2 · Recibos por honorarios con conformidad del responsable o del flujo (WFL-2).
    Route::get('/contractor-invoices', [ContractorController::class, 'invoices'])->middleware('permission:payroll.contractor_invoices.view');
    Route::post('/contractor-invoices', [ContractorController::class, 'storeInvoice'])->middleware('permission:payroll.contractor_invoices.create');
    Route::get('/contractor-invoices/{id}', [ContractorController::class, 'invoice'])->middleware('permission:payroll.contractor_invoices.view');
    Route::patch('/contractor-invoices/{id}', [ContractorController::class, 'updateInvoice'])->middleware('permission:payroll.contractor_invoices.update');
    Route::post('/contractor-invoices/{id}/approve', [ContractorController::class, 'approveInvoice'])->middleware('permission:payroll.contractor_invoices.approve');
    Route::post('/contractor-invoices/{id}/reject', [ContractorController::class, 'rejectInvoice'])->middleware('permission:payroll.contractor_invoices.reject');
    Route::post('/contractor-invoices/{id}/void', [ContractorController::class, 'voidInvoice'])->middleware('permission:payroll.contractor_invoices.update');
    Route::post('/contractor-invoices/{id}/mark-paid', [ContractorController::class, 'markInvoicePaid'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    Route::get('/contractor-invoices/{id}/file', [ContractorController::class, 'invoiceFile'])->middleware('permission:payroll.contractor_invoices.view');
    // LOC-3 · Pago de recibos por los mismos lotes y archivos bancarios que la planilla.
    Route::get('/contractor-payment-batches', [ContractorController::class, 'batches'])->middleware('permission:payroll.contractor_invoices.view');
    Route::post('/contractor-payment-batches', [ContractorController::class, 'prepareBatches'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    Route::get('/contractor-payment-batches/{id}', [ContractorController::class, 'batch'])->middleware('permission:payroll.contractor_invoices.view');
    Route::post('/contractor-payment-batches/{id}/generate', [ContractorController::class, 'generateBatch'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    Route::get('/contractor-payment-batches/{id}/file', [ContractorController::class, 'downloadBatch'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    Route::post('/contractor-payment-batches/{id}/confirm', [ContractorController::class, 'confirmBatch'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    Route::post('/contractor-payment-batches/{id}/cancel', [ContractorController::class, 'cancelBatch'])->middleware('permission:payroll.contractor_invoices.mark_paid');
    // LOC-4 · Cuarta categoría del mes (con los archivos de la PLAME para prestadores) e indicios de laboralidad.
    Route::get('/contractor-reports/fourth-category', [ContractorController::class, 'fourthCategory'])->middleware('permission:payroll.contractor_invoices.view');
    Route::get('/contractor-labor-indicators', [ContractorController::class, 'laborIndicators'])->middleware('permission:payroll.contractors.view');

    // PRE-1 · Préstamos con cronograma, refinanciación y pago anticipado.
    Route::get('/loans', [LoanController::class, 'index'])->middleware('permission:payroll.loans.view');
    Route::post('/loans', [LoanController::class, 'store'])->middleware('permission:payroll.loans.create');
    Route::get('/loans/{id}', [LoanController::class, 'show'])->middleware('permission:payroll.loans.view');
    Route::patch('/loans/{id}', [LoanController::class, 'update'])->middleware('permission:payroll.loans.update');
    Route::post('/loans/{id}/approve', [LoanController::class, 'approve'])->middleware('permission:payroll.loans.approve');
    Route::post('/loans/{id}/reject', [LoanController::class, 'reject'])->middleware('permission:payroll.loans.reject');
    Route::post('/loans/{id}/disburse', [LoanController::class, 'disburse'])->middleware('permission:payroll.loans.disburse');
    Route::post('/loans/{id}/cancel', [LoanController::class, 'cancel'])->middleware('permission:payroll.loans.cancel');
    Route::post('/loans/{id}/refinance', [LoanController::class, 'refinance'])->middleware('permission:payroll.loans.update');
    Route::post('/loans/{id}/prepay', [LoanController::class, 'prepay'])->middleware('permission:payroll.loans.update');
    // PRE-4 · Adelanto de sueldo desde el portal (solo lo propio).
    Route::get('/me/salary-advances', [MyAdvanceController::class, 'index'])->middleware('permission:payroll.salary_advances.view');
    Route::get('/me/salary-advances/available', [MyAdvanceController::class, 'available'])->middleware('permission:payroll.salary_advances.create');
    Route::post('/me/salary-advances', [MyAdvanceController::class, 'store'])->middleware('permission:payroll.salary_advances.create');
    // PRE-2 · Adelantos y saldo pendiente del trabajador.
    Route::get('/salary-advances', [LoanController::class, 'advances'])->middleware('permission:payroll.salary_advances.view');
    Route::post('/salary-advances', [LoanController::class, 'storeAdvance'])->middleware('permission:payroll.salary_advances.create');
    Route::get('/salary-advances/{id}', [LoanController::class, 'advance'])->middleware('permission:payroll.salary_advances.view');
    Route::post('/salary-advances/{id}/approve', [LoanController::class, 'approveAdvance'])->middleware('permission:payroll.salary_advances.approve');
    Route::post('/salary-advances/{id}/reject', [LoanController::class, 'rejectAdvance'])->middleware('permission:payroll.salary_advances.reject');
    Route::post('/salary-advances/{id}/pay', [LoanController::class, 'payAdvance'])->middleware('permission:payroll.salary_advances.pay');
    Route::post('/salary-advances/{id}/cancel', [LoanController::class, 'cancelAdvance'])->middleware('permission:payroll.salary_advances.cancel');
    Route::get('/employments/{employment_id}/advance-balance', [LoanController::class, 'balance'])->middleware('permission:payroll.salary_advances.view');
    // PRE-3 · Cuotas y adelantos descontados (o reprogramados por el tope) en un periodo.
    Route::get('/payroll-periods/{id}/loan-deductions', [LoanController::class, 'periodDeductions'])->middleware('permission:payroll.loans.view');
});

/*
 * PRV-5 · Simulador público de costo laboral del sitio comercial: sin sesión ni organización, captcha por el
 * puerto y límite por dirección de red. Desde el host de una organización responde 404 (como la consola).
 */
Route::prefix('api/v1/public')->middleware(['api', 'platform.console', 'throttle:labor-cost-simulator'])->group(function (): void {
    Route::post('/labor-cost-simulations', [PublicLaborCostController::class, 'simulate']);
});
