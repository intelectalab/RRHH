<?php

namespace App\Modules\Payroll;

use App\Modules\Payroll\Application\Accounting\JournalEntries;
use App\Modules\Payroll\Application\ConceptAccounting;
use App\Modules\Payroll\Application\PayrollOpeningBalances;
use App\Modules\Payroll\Application\PayrollPayments;
use App\Modules\Payroll\Application\ServicePeriodFindings;
use App\Modules\Payroll\Application\Settlements\SettlementDocuments;
use App\Modules\Payroll\Console\AlertSettlementDeadlines;
use App\Modules\Payroll\Console\NotifyPayrollObligations;
use App\Modules\Payroll\Console\ReconcileWalletPayouts;
use App\Modules\Payroll\Console\RemindPayslipAcknowledgement;
use App\Modules\Payroll\Infrastructure\Channels\ServicePayslipDelivery;
use App\Modules\Payroll\Infrastructure\Exports\FifthCategoryLedgerExportSource;
use App\Modules\Payroll\Infrastructure\Imports\LegacyPayrollResultsImporter;
use App\Modules\Payroll\Infrastructure\Imports\PayrollBalancesImporter;
use App\Modules\Payroll\Infrastructure\Imports\PayrollConceptsImporter;
use App\Modules\Payroll\Infrastructure\Imports\PayrollIncidentsImporter;
use App\Modules\Payroll\Infrastructure\Integrations\AccountingSyncHandler;
use App\Modules\Payroll\Infrastructure\Integrations\BankSyncHandler;
use App\Modules\Payroll\Infrastructure\Integrations\TransmitPaymentBatch;
use App\Modules\Payroll\Infrastructure\Partners\PayrollPartnerOperations;
use App\Modules\Payroll\Infrastructure\Setup\LegalValuesSetupStep;
use App\Modules\Payroll\Infrastructure\Setup\PayrollConceptsPackComponent;
use App\Modules\Payroll\Infrastructure\Subscribers\AccountForClosedPeriod;
use App\Modules\Payroll\Infrastructure\Subscribers\GeneratePayslips;
use App\Modules\Payroll\Infrastructure\Subscribers\OpenSettlementOnTermination;
use App\Modules\Payroll\Infrastructure\Subscribers\PayAdvanceByWallet;
use App\Modules\Payroll\Infrastructure\Subscribers\ProcessPayrollRun;
use App\Modules\Payroll\Infrastructure\Subscribers\RecalculateRetroactively;
use App\Modules\Payroll\Infrastructure\Subscribers\SendAccountingExport;
use App\Modules\Payroll\Infrastructure\Subscribers\SettleLoanDeductions;
use App\Modules\Payroll\Infrastructure\Workflow\ContractorInvoiceOutcome;
use App\Modules\Payroll\Infrastructure\Workflow\PayrollPeriodOutcome;
use App\Modules\Payroll\Infrastructure\Workflow\SettlementOutcome;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Imports\ImportRegistry;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Partners\PartnerPayrollOperations;
use App\Shared\Payroll\ConceptAccounts;
use App\Shared\Payroll\JournalEntryViews;
use App\Shared\Payroll\OpeningBalances;
use App\Shared\Payroll\PaymentBatches;
use App\Shared\Payroll\PayslipDelivery;
use App\Shared\Payroll\PeriodFindings;
use App\Shared\Setup\CountryPackRegistry;
use App\Shared\Setup\SetupStepRegistry;
use App\Shared\Signatures\SignatureSubjectRegistry;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo NOM · Motor de nómina (kit/docs/modulos/M-NOM.md). Módulo comercial payroll.
 * Núcleo genérico (Domain: fórmulas, dependencias y cálculo) + paquete de país (packages/country-xx/data/
 * motor_planilla.php) + régimen laboral por empresa y por trabajador. Se usa solo por servicios y por la API.
 * NOM-8: corridas en segundo plano; NOM-7: recálculo retroactivo al cambiar datos con fecha pasada.
 * Módulo CPT · Conceptos y fórmulas (M-CPT): catálogo con versiones, borrador y publicación, afectaciones,
 * contabilización por concepto (puerto ConceptAccounts) y conceptos del paquete de país.
 */
final class PayrollServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ConceptAccounts::class, ConceptAccounting::class);
        // EST-3 · Pasos de planilla que un estudio contable ejecuta en lote dentro de cada organización cliente.
        $this->app->bind(PartnerPayrollOperations::class, PayrollPartnerOperations::class);
        $this->app->bind(OpeningBalances::class, PayrollOpeningBalances::class);
        // GAS-6 · Lote de pagos y asiento para los módulos con pagos propios (gastos).
        $this->app->bind(PaymentBatches::class, PayrollPayments::class);
        $this->app->bind(JournalEntryViews::class, JournalEntries::class);
        // WHA-3 · Entrega de la boleta por WhatsApp con enlace de un solo uso.
        $this->app->bind(PeriodFindings::class, ServicePeriodFindings::class);
        $this->app->bind(PayslipDelivery::class, ServicePayslipDelivery::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // CPT-5 · Conceptos peruanos precargados como parte del paquete de país (IMP-4).
        $this->app->make(CountryPackRegistry::class)->register($this->app->make(PayrollConceptsPackComponent::class));
        // IMP-3 · Valores legales que exige el régimen, como paso de la puesta en marcha.
        $this->app->make(SetupStepRegistry::class)->register($this->app->make(LegalValuesSetupStep::class));
        // CPT-6 · Importación de conceptos propios y de incidencias del periodo (motor de IMP-1).
        $imports = $this->app->make(ImportRegistry::class);
        $imports->register($this->app->make(PayrollConceptsImporter::class));
        $imports->register($this->app->make(PayrollIncidentsImporter::class));
        // PER-12 · Acumulados del ejercicio traídos del sistema anterior.
        $imports->register($this->app->make(PayrollBalancesImporter::class));
        // PER-13 · Resultados del sistema anterior para la planilla en paralelo.
        $imports->register($this->app->make(LegacyPayrollResultsImporter::class));
        // PER-11 · Libro de retenciones de quinta exportable con el servicio común (UI-11).
        $this->app->make(ExportRegistry::class)->register($this->app->make(FifthCategoryLedgerExportSource::class));
        // PRV-5 · Simulador público: pocas simulaciones por minuto y por dirección de red.
        RateLimiter::for('labor-cost-simulator', fn (Request $request) => Limit::perMinute((int) config('payroll.simulator_per_minute', 10))->by('sim|'.$request->ip()));
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(ProcessPayrollRun::class));
        // INT-3 · Envío de lotes al banco por conexión directa; INT-2 · INT-3 · sincronización contable y bancaria.
        $outbox->subscribe($this->app->make(TransmitPaymentBatch::class));
        $registry = $this->app->make(SyncHandlerRegistry::class);
        $registry->register($this->app->make(BankSyncHandler::class));
        $registry->register($this->app->make(AccountingSyncHandler::class));
        $outbox->subscribe($this->app->make(RecalculateRetroactively::class));
        // BOL-1 · Boletas al cerrar el periodo.
        $outbox->subscribe($this->app->make(GeneratePayslips::class));
        // LIQ-1 · RN-LIQ-01 · Liquidación en borrador al registrarse el cese; anulada si se revierte.
        $outbox->subscribe($this->app->make(OpenSettlementOnTermination::class));
        // PRV-1 · PRV-2 · Asiento y provisión al cerrar; anulación o reenvío al reabrir (RN-PRV-07).
        $outbox->subscribe($this->app->make(AccountForClosedPeriod::class));
        // PRV-3 · RN-PRV-08 · Envío del asiento al ERP por el puerto.
        $outbox->subscribe($this->app->make(SendAccountingExport::class));
        // PRE-3 · Cuotas y adelantos descontados al cerrar el periodo.
        $outbox->subscribe($this->app->make(SettleLoanDeductions::class));
        // PRE-5 · Pago de adelantos por billetera digital (adaptador con idempotencia).
        $outbox->subscribe($this->app->make(PayAdvanceByWallet::class));
        if ($this->app->runningInConsole()) {
            $this->commands([RemindPayslipAcknowledgement::class, AlertSettlementDeadlines::class, NotifyPayrollObligations::class, ReconcileWalletPayouts::class]);
            $this->app->booted(function (): void {
                // PRE-5 · Conciliación de los pagos por billetera que quedaron pendientes.
                $this->app->make(Schedule::class)->command('advances:reconcile-wallet-payouts')->everyFifteenMinutes()->withoutOverlapping();
                // BOL-2 · RN-BOL-03 · Recordatorio diario del acuse pendiente.
                $this->app->make(Schedule::class)->command('payslips:remind-acknowledgement')->dailyAt('09:20')->withoutOverlapping();
                // LIQ-3 · RN-LIQ-02 · Aviso del plazo de pago de las liquidaciones.
                $this->app->make(Schedule::class)->command('settlements:alert-deadlines')->hourly()->withoutOverlapping();
                // CUM-9 · Avisos de obligaciones de planilla por vencer y vencidas (NOT-2).
                $this->app->make(Schedule::class)->command('payroll:obligation-alerts')->dailyAt('08:40')->withoutOverlapping();
            });
        }
        // PER-8 · Aprobación del periodo por el flujo configurado (WFL-2).
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(PayrollPeriodOutcome::class));
        // LIQ-3 · Aprobación de la liquidación por el flujo configurado; LIQ-4 · firma de los documentos de cese (DOC-6).
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(SettlementOutcome::class));
        $this->app->make(SignatureSubjectRegistry::class)->register($this->app->make(SettlementDocuments::class));
        // LOC-2 · Conformidad de los recibos por honorarios por el flujo publicado (WFL-2).
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(ContractorInvoiceOutcome::class));
    }
}
