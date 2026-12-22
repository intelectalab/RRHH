<?php

namespace App\Modules\Payroll\Application\Loans;

use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRE-3 · Descuento automático de cuotas y adelantos en la planilla regular, sin intervención manual.
 *
 * Al calcular una relación en un periodo regular se programan como incidencias (source loan / advance, con su
 * origen) los adelantos pagados del periodo —completos, RN-PRE-02— y las cuotas vencidas a la fecha de fin. Las
 * cuotas respetan el tope de descuentos sobre el neto (parámetro «planilla_descuento_tope_pct», por validar):
 * lo que no entra se descuenta en parte y el saldo pasa a una cuota nueva al final del cronograma, registrada
 * e informada (RN-PRE-04). Es idempotente: recalcular no vuelve a programar lo ya programado.
 * Al cerrar el periodo las cuotas quedan descontadas, baja el saldo y el préstamo pasa a «En pago» o «Pagado».
 */
final class LoanDeductions
{
    public function __construct(
        private readonly DeductionCapacity $capacity,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return list<array<string, mixed>> avisos de reprogramación generados
     */
    public function prepare(string $employmentId, string $periodId): array
    {
        $p = DB::table('payroll_periods')->where('id', $periodId)->first(['id', 'kind', 'status', 'starts_on', 'ends_on', 'period_year', 'period_number']);
        if ($p === null || (string) $p->kind !== 'regular' || in_array((string) $p->status, ['approved', 'closed', 'paid', 'accounted'], true)) {
            return [];
        }
        $code = sprintf('%04d-%02d', (int) $p->period_year, (int) $p->period_number);
        $from = substr((string) $p->starts_on, 0, 10);
        $to = substr((string) $p->ends_on, 0, 10);
        $advances = DB::table('salary_advances')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('status', 'paid')
            ->whereNull('payroll_incident_id')->where(fn ($w) => $w->where('payroll_period_id', $periodId)->orWhere(fn ($x) => $x->whereNull('payroll_period_id')->where('period_code', '<=', $code)))
            ->orderBy('period_code')->orderBy('created_at')->get();
        $installments = DB::table('loan_installments AS i')->join('loans AS l', 'l.id', '=', 'i.loan_id')->where('l.employment_id', $employmentId)
            ->whereNull('l.deleted_at')->whereIn('l.status', ['disbursed', 'active'])->where('i.status', 'pending')->whereNull('i.payroll_incident_id')
            ->where('i.due_on', '<=', $to)->orderBy('i.due_on')->orderBy('l.number')->orderBy('i.installment_number')
            ->get(['i.*', 'l.number AS loan_number']);
        if ($advances->isEmpty() && $installments->isEmpty()) {
            return [];
        }
        $concepts = DB::table('payroll_concepts')->whereNull('deleted_at')->whereIn('code', DeductionCapacity::DEDUCTION_CODES)->pluck('id', 'code');
        $already = BigDecimal::of((string) (DB::table('payroll_incidents')->where('payroll_period_id', $periodId)->where('employment_id', $employmentId)
            ->whereNull('deleted_at')->whereIn('source', ['loan', 'advance'])->whereIn('status', ['pending', 'approved', 'applied'])->sum('amount') ?: '0'));
        $cap = $this->capacity->capacity($employmentId, $from, $to, $periodId);
        $available = $cap['cap']->minus($already);
        $notices = [];

        DB::transaction(function () use ($advances, $installments, $concepts, $periodId, $employmentId, $code, &$available, &$notices, $cap): void {
            $tenant = TenancyScope::requireTenant();
            foreach ($advances as $a) {
                if (! isset($concepts['dscto_adelanto'])) {
                    break;
                }
                $amount = BigDecimal::of((string) ($a->approved_amount ?? $a->requested_amount));
                $incident = $this->incident($tenant, $periodId, $employmentId, (string) $concepts['dscto_adelanto'], $amount, (string) $a->currency, 'advance', 'salary_advance', (string) $a->id,
                    (string) trans('payroll.advances.incident_note', ['period' => (string) $a->period_code]));
                DB::table('salary_advances')->where('id', $a->id)->update(['payroll_incident_id' => $incident, 'payroll_period_id' => $periodId]);
                $available = $available->minus($amount);
            }
            foreach ($installments as $i) {
                if (! isset($concepts['dscto_prestamo'])) {
                    break;
                }
                $amount = BigDecimal::of((string) $i->amount);
                $take = BigDecimal::max(BigDecimal::min($amount, $available), BigDecimal::zero());
                $rest = $amount->minus($take);
                $incident = null;
                if ($take->isPositive()) {
                    $incident = $this->incident($tenant, $periodId, $employmentId, (string) $concepts['dscto_prestamo'], $take, (string) $i->currency, 'loan', 'loan_installment', (string) $i->id,
                        (string) trans('payroll.loans.incident_note', ['number' => (string) $i->loan_number, 'installment' => (int) $i->installment_number]));
                    $available = $available->minus($take);
                }
                if ($rest->isPositive()) {
                    // RN-PRE-04 · Lo que no entra en el tope se reprograma al final del cronograma y se informa.
                    $last = DB::table('loan_installments')->where('loan_id', $i->loan_id)->orderByDesc('installment_number')->first(['installment_number', 'due_on']) ?? $i;
                    $interest = BigDecimal::of((string) ($i->interest_part ?? '0'));
                    $principalTaken = BigDecimal::max($take->minus($interest), BigDecimal::zero());
                    $principalRest = BigDecimal::of((string) ($i->principal_part ?? $i->amount))->minus($principalTaken);
                    $newId = (string) DB::table('loan_installments')->insertGetId(['tenant_id' => $tenant, 'loan_id' => $i->loan_id,
                        'installment_number' => (int) $last->installment_number + 1, 'due_on' => self::nextDue((string) $last->due_on),
                        'amount' => (string) $rest, 'principal_part' => (string) BigDecimal::max($principalRest, BigDecimal::zero()), 'interest_part' => (string) $rest->minus(BigDecimal::max($principalRest, BigDecimal::zero())),
                        'currency' => $i->currency, 'status' => 'pending', 'rescheduled_from_installment_id' => $i->id,
                        'notes' => (string) trans('payroll.loans.rescheduled_note', ['installment' => (int) $i->installment_number, 'period' => $code])]);
                    DB::table('loan_installments')->where('id', $i->id)->update([
                        'status' => $take->isPositive() ? 'scheduled' : 'skipped', 'payroll_period_id' => $periodId, 'payroll_incident_id' => $incident,
                        'deducted_amount' => (string) $take, 'principal_part' => (string) $principalTaken,
                        'interest_part' => (string) $take->minus($principalTaken),
                        'notes' => (string) trans('payroll.loans.partial_note', ['amount' => (string) $take, 'rest' => (string) $rest])]);
                    $notice = ['loan_id' => (string) $i->loan_id, 'loan_number' => (string) $i->loan_number, 'installment_id' => (string) $i->id,
                        'installment_number' => (int) $i->installment_number, 'deducted' => ['amount' => (string) $take->toScale(2), 'currency' => (string) $i->currency],
                        'pending_amount' => ['amount' => (string) $rest->toScale(2), 'currency' => (string) $i->currency], 'new_installment_id' => $newId,
                        'cap_percentage' => $cap['percentage'], 'pending_validation' => $cap['pending_validation']];
                    $notices[] = $notice;
                    $this->audit->record('loan.installment_rescheduled', 'loan', (string) $i->loan_id, ['installment_id' => (string) $i->id, 'amount' => (string) $amount],
                        ['deducted' => (string) $take, 'rescheduled' => (string) $rest, 'new_installment_id' => $newId, 'period' => $code]);
                    $this->outbox->record(DomainEventTypes::LOAN_INSTALLMENT_RESCHEDULED, 'loan', (string) $i->loan_id,
                        ['loan_id' => (string) $i->loan_id, 'installment_id' => (string) $i->id, 'pending_amount' => (string) $rest, 'employment_id' => $employmentId, 'period' => $code]);
                } else {
                    DB::table('loan_installments')->where('id', $i->id)->update(['status' => 'scheduled', 'payroll_period_id' => $periodId,
                        'payroll_incident_id' => $incident, 'deducted_amount' => (string) $take]);
                }
            }
        });

        return $notices;
    }

    /** Un mes después de la última cuota; si vencía a fin de mes, también a fin de mes. */
    private static function nextDue(string $last): string
    {
        $d = CarbonImmutable::parse($last);
        $next = $d->addMonthNoOverflow();

        return ($d->isLastOfMonth() ? $next->endOfMonth() : $next)->toDateString();
    }

    private function incident(string $tenant, string $periodId, string $employmentId, string $conceptId, BigDecimal $amount, string $currency, string $source, string $type, string $sourceId, string $note): string
    {
        return (string) DB::table('payroll_incidents')->insertGetId(['tenant_id' => $tenant, 'payroll_period_id' => $periodId, 'employment_id' => $employmentId,
            'payroll_concept_id' => $conceptId, 'amount' => (string) $amount->toScale(2), 'currency' => $currency, 'source' => $source,
            'source_type' => $type, 'source_id' => $sourceId, 'notes' => $note, 'status' => 'approved']);
    }

    /**
     * Cierre del periodo: cuotas descontadas, saldo del préstamo y adelantos descontados (idempotente).
     */
    public function onPeriodClosed(string $periodId): void
    {
        DB::transaction(function () use ($periodId): void {
            $loans = [];
            foreach (DB::table('loan_installments')->where('payroll_period_id', $periodId)->whereIn('status', ['scheduled', 'skipped'])->lockForUpdate()->get() as $i) {
                if ((string) $i->status === 'scheduled') {
                    DB::table('loan_installments')->where('id', $i->id)->update(['status' => 'deducted']);
                    $loans[(string) $i->loan_id] = ($loans[(string) $i->loan_id] ?? BigDecimal::zero())->plus(BigDecimal::of((string) ($i->principal_part ?? $i->deducted_amount ?? '0')));
                } else {
                    $loans[(string) $i->loan_id] ??= BigDecimal::zero();
                }
            }
            foreach ($loans as $loanId => $paid) {
                $l = DB::table('loans')->where('id', $loanId)->lockForUpdate()->first();
                if ($l === null) {
                    continue;
                }
                $balance = BigDecimal::max(BigDecimal::of((string) $l->balance)->minus($paid), BigDecimal::zero());
                $pending = DB::table('loan_installments')->where('loan_id', $loanId)->whereIn('status', ['pending', 'scheduled'])->exists();
                $status = ! $pending && $balance->isZero() ? 'paid' : 'active';
                DB::table('loans')->where('id', $loanId)->update(['balance' => (string) $balance, 'status' => $status] + ($status === 'paid' ? ['closed_on' => LocalDate::string()] : []));
                $this->audit->record('loan.installments_deducted', 'loan', $loanId, ['status' => (string) $l->status, 'balance' => (string) $l->balance], ['status' => $status, 'balance' => (string) $balance]);
                if ($status === 'paid') {
                    $this->outbox->record(DomainEventTypes::LOAN_PAID_OFF, 'loan', $loanId, ['loan_id' => $loanId, 'employment_id' => (string) $l->employment_id]);
                }
            }
            foreach (DB::table('salary_advances')->where('payroll_period_id', $periodId)->where('status', 'paid')->whereNotNull('payroll_incident_id')->lockForUpdate()->get(['id']) as $a) {
                DB::table('salary_advances')->where('id', $a->id)->update(['status' => 'deducted']);
                $this->audit->record('salary_advance.deducted', 'salary_advance', (string) $a->id, ['status' => 'paid'], ['status' => 'deducted']);
                $this->outbox->record(DomainEventTypes::ADVANCE_DEDUCTED, 'salary_advance', (string) $a->id, ['advance_id' => (string) $a->id, 'period_id' => $periodId]);
            }
        });
    }

    /**
     * Lo programado en un periodo y lo reprogramado por el tope (lo que se informa a Payroll).
     *
     * @return array<string, mixed>
     */
    public function forPeriod(string $periodId): array
    {
        $installments = DB::table('loan_installments AS i')->join('loans AS l', 'l.id', '=', 'i.loan_id')->where('i.payroll_period_id', $periodId)
            ->orderBy('l.number')->orderBy('i.installment_number')->get(['i.id', 'i.loan_id', 'l.number', 'l.employment_id', 'i.installment_number', 'i.amount', 'i.deducted_amount', 'i.status', 'i.currency', 'i.notes']);
        $rescheduled = DB::table('loan_installments AS n')->join('loan_installments AS o', 'o.id', '=', 'n.rescheduled_from_installment_id')
            ->where('o.payroll_period_id', $periodId)->get(['n.id', 'n.loan_id', 'n.installment_number', 'n.due_on', 'n.amount', 'n.currency', 'o.id AS from_id']);
        $advances = DB::table('salary_advances')->where('payroll_period_id', $periodId)->whereNotNull('payroll_incident_id')->get(['id', 'employment_id', 'approved_amount', 'requested_amount', 'status', 'currency']);
        $m = fn ($v, $c) => ['amount' => (string) BigDecimal::of((string) ($v ?? '0'))->toScale(2), 'currency' => (string) $c];

        return [
            'payroll_period_id' => $periodId,
            'installments' => $installments->map(fn ($i) => ['installment_id' => (string) $i->id, 'loan_id' => (string) $i->loan_id, 'loan_number' => (string) $i->number,
                'employment_id' => (string) $i->employment_id, 'installment_number' => (int) $i->installment_number, 'amount' => $m($i->deducted_amount ?? $i->amount, $i->currency),
                'status' => (string) $i->status, 'notes' => $i->notes])->values()->all(),
            'rescheduled' => $rescheduled->map(fn ($r) => ['installment_id' => (string) $r->id, 'loan_id' => (string) $r->loan_id, 'installment_number' => (int) $r->installment_number,
                'due_on' => substr((string) $r->due_on, 0, 10), 'amount' => $m($r->amount, $r->currency), 'rescheduled_from_installment_id' => (string) $r->from_id])->values()->all(),
            'advances' => $advances->map(fn ($a) => ['advance_id' => (string) $a->id, 'employment_id' => (string) $a->employment_id,
                'amount' => $m($a->approved_amount ?? $a->requested_amount, $a->currency), 'status' => (string) $a->status])->values()->all(),
        ];
    }
}
