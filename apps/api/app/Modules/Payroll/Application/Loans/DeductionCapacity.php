<?php

namespace App\Modules\Payroll\Application\Loans;

use App\Modules\Payroll\Application\PayrollEngine;
use App\Modules\Payroll\Infrastructure\PayrollParameters;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Capacidad de descuento de préstamos y adelantos sobre el neto (RN-PRE-03, RN-PRE-04) y elegibilidad
 * (RN-PRE-06). El tope es el parámetro legal «planilla_descuento_tope_pct» (por validar): mientras no tenga valor
 * (ni la organización fije el suyo) el descuento llega como máximo al neto y se advierte. El neto se obtiene del
 * mismo motor de planilla, sin los descuentos de préstamos y adelantos.
 */
final class DeductionCapacity
{
    public const CAP_PARAMETER = 'planilla_descuento_tope_pct';

    public const DEDUCTION_CODES = ['dscto_prestamo', 'dscto_adelanto'];

    public function __construct(
        private readonly PayrollEngine $engine,
        private readonly LegalParameters $legal,
    ) {}

    /** RN-PRE-06 · Periodo de prueba y antigüedad mínima de la política de adelantos vigente. */
    public function assertEligible(\stdClass $employment): void
    {
        $today = LocalDate::string();
        if ($employment->probation_ends_on !== null && substr((string) $employment->probation_ends_on, 0, 10) >= $today) {
            throw new AyniException('not_eligible', 422, (string) trans('payroll.loans.in_probation'));
        }
        $q = DB::table('advance_policies')->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $employment->legal_entity_id));
        EffectiveDated::applyAsOf($q, $today, 'valid_from', 'valid_to');
        $min = $q->orderByRaw('legal_entity_id IS NULL')->value('min_tenure_days');
        if ($min !== null && CarbonImmutable::parse((string) $employment->hire_date)->diffInDays(CarbonImmutable::parse($today)) < (int) $min) {
            throw new AyniException('not_eligible', 422, (string) trans('payroll.loans.min_tenure', ['days' => (int) $min]));
        }
    }

    /**
     * Neto estimado de un periodo sin préstamos ni adelantos, y el tope aplicable.
     *
     * @return array{net: BigDecimal, cap: BigDecimal, percentage: string|null, pending_validation: bool, currency: string}
     */
    public function capacity(string $employmentId, string $from, string $to, ?string $periodId): array
    {
        $zero = array_fill_keys(self::DEDUCTION_CODES, ['amount' => '0']);
        $calc = $this->engine->calculate($employmentId, $from, $to, 'regular', $periodId, [], $zero);
        $net = ($calc['result']['status'] ?? '') === 'calculated' ? BigDecimal::of((string) $calc['result']['totals']['net']) : BigDecimal::zero();
        $net = BigDecimal::max($net, BigDecimal::zero());
        $emp = DB::table('employments AS e')->join('legal_entities AS le', 'le.id', '=', 'e.legal_entity_id')->where('e.id', $employmentId)
            ->first(['e.legal_entity_id', 'le.country_code']);
        $params = new PayrollParameters($this->legal, (string) ($emp->country_code ?? 'PE'), null, $emp?->legal_entity_id === null ? null : (string) $emp->legal_entity_id, $to, $employmentId);
        $p = $params->resolve(self::CAP_PARAMETER);
        $pct = $p === null || $p['value'] === null ? null : (string) $p['value'];
        $cap = $pct === null ? $net : $net->multipliedBy(BigDecimal::of($pct))->dividedBy(100, 2, RoundingMode::DOWN);

        return ['net' => $net, 'cap' => $cap, 'percentage' => $pct, 'pending_validation' => $pct === null || $p['pending_validation'],
            'currency' => (string) ($calc['context']['currency'] ?? 'PEN')];
    }

    /** RN-PRE-03 · La cuota nueva más las vigentes no pueden superar el tope sobre el neto estimado del mes. */
    public function assertCapacity(string $employmentId, BigDecimal $newInstallment, ?string $excludeLoanId): void
    {
        $month = LocalDate::today()->startOfMonth();
        $c = $this->capacity($employmentId, $month->toDateString(), $month->endOfMonth()->toDateString(), null);
        $current = BigDecimal::zero();
        $loans = DB::table('loans')->where('employment_id', $employmentId)->whereNull('deleted_at')->whereIn('status', ['disbursed', 'active'])
            ->when($excludeLoanId !== null, fn ($q) => $q->where('id', '<>', $excludeLoanId))->pluck('id');
        foreach ($loans as $loanId) {
            $next = DB::table('loan_installments')->where('loan_id', $loanId)->whereIn('status', ['pending', 'scheduled'])->orderBy('due_on')->value('amount');
            $current = $current->plus(BigDecimal::of((string) ($next ?? '0')));
        }
        if ($current->plus($newInstallment)->isGreaterThan($c['cap'])) {
            throw new AyniException('exceeds_discount_capacity', 422, (string) trans('payroll.loans.exceeds_capacity'), [], [
                'capacity' => ['amount' => (string) $c['cap']->toScale(2), 'currency' => $c['currency']],
                'committed' => ['amount' => (string) $current->toScale(2), 'currency' => $c['currency']],
                'cap_percentage' => $c['percentage'], 'pending_validation' => $c['pending_validation']]);
        }
    }
}
