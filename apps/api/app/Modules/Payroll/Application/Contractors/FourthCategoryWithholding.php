<?php

namespace App\Modules\Payroll\Application\Contractors;

use App\Modules\Payroll\Infrastructure\PayrollParameters;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Money\CurrencyConverter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * LOC-3 · RN-LOC-02 · Retención de renta de cuarta categoría de un recibo por honorarios a una fecha (la de pago; al
 * registrar el recibo se calcula una vista previa con la fecha de emisión).
 *
 * - Domiciliado: se retiene la tasa vigente (cuarta_retencion_tasa_pct) solo si el recibo supera el monto mínimo
 *   (cuarta_monto_minimo_retencion, en moneda nacional) y el prestador no tiene una constancia de suspensión
 *   vigente a la fecha. Un recibo en moneda extranjera se compara con el mínimo al tipo de cambio de la fecha.
 * - No domiciliado: se retiene la tasa de no domiciliados (cuarta_no_domiciliado_tasa_pct), sin mínimo ni suspensión.
 *
 * Ningún número legal vive aquí: todo sale de los parámetros con vigencia (primero el valor propio de la empresa o de
 * la organización, luego el del país, como en la planilla), y si alguno está «por validar» la traza lo dice para que
 * el especialista lo confirme antes del pago real.
 */
final class FourthCategoryWithholding
{
    public function __construct(
        private readonly LegalParameters $parameters,
        private readonly CurrencyConverter $converter,
    ) {}

    /**
     * @param  bool  $strict  true al pagar: sin parámetro o sin tipo de cambio no se puede calcular (422)
     * @return array{rate: string|null, applies: bool, withholding: string, net: string, detail: array<string, mixed>}
     */
    public function compute(string $contractorId, string $gross, string $currency, string $date, bool $strict): array
    {
        $c = DB::table('contractors AS c')->join('legal_entities AS le', 'le.id', '=', 'c.legal_entity_id')->where('c.id', $contractorId)
            ->first(['c.id', 'c.is_tax_resident', 'c.legal_entity_id', 'le.country_code']);
        $resident = $c === null || (bool) $c->is_tax_resident;
        $amount = BigDecimal::of($gross);
        $detail = ['date' => $date, 'tax_resident' => $resident, 'pending_validation' => [], 'reason' => null];
        $params = new PayrollParameters($this->parameters, (string) ($c->country_code ?? 'PE'), null, $c === null ? null : (string) $c->legal_entity_id, $date);

        $rateParam = $params->resolve($resident ? 'cuarta_retencion_tasa_pct' : 'cuarta_no_domiciliado_tasa_pct');
        if ($rateParam === null || $rateParam['value'] === null) {
            if ($strict) {
                throw new AyniException('business_rule_violated', 422, (string) trans('contractors.withholding_parameter_missing'), [], ['rule' => 'legal_parameter_missing']);
            }
            $detail['reason'] = 'parameter_missing';

            return ['rate' => null, 'applies' => false, 'withholding' => (string) BigDecimal::zero()->toScale(2), 'net' => (string) $amount->toScale(2), 'detail' => $detail];
        }
        if ($rateParam['pending_validation']) {
            $detail['pending_validation'][] = (string) $rateParam['code'];
        }
        $rate = BigDecimal::of((string) $rateParam['value']);
        $detail['rate_parameter'] = ['code' => $rateParam['code'], 'value' => (string) $rate, 'valid_from' => $rateParam['valid_from'], 'legal_source' => $rateParam['legal_source']];

        $applies = true;
        if ($resident) {
            $min = $params->resolve('cuarta_monto_minimo_retencion');
            if ($min !== null && $min['value'] !== null) {
                if ($min['pending_validation']) {
                    $detail['pending_validation'][] = (string) $min['code'];
                }
                $comparable = $amount;
                if ($currency !== 'PEN') {
                    try {
                        $rateFx = $this->converter->rate($currency, 'PEN', $date);
                        $comparable = $amount->multipliedBy(BigDecimal::of($rateFx['rate']))->toScale(2, RoundingMode::HALF_UP);
                        $detail['exchange_rate'] = ['rate' => $rateFx['rate'], 'rate_date' => $rateFx['rate_date']];
                    } catch (AyniException $e) {
                        if ($strict) {
                            throw $e;
                        }
                        $detail['pending_validation'][] = 'exchange_rate';
                    }
                }
                $detail['minimum'] = ['code' => $min['code'], 'value' => (string) $min['value'], 'compared_amount' => (string) $comparable->toScale(2)];
                if ($comparable->isLessThanOrEqualTo(BigDecimal::of((string) $min['value']))) {
                    $applies = false;
                    $detail['reason'] = 'below_minimum';
                }
            } elseif ($strict) {
                throw new AyniException('business_rule_violated', 422, (string) trans('contractors.withholding_parameter_missing'), [], ['rule' => 'legal_parameter_missing']);
            }
            if ($applies) {
                $suspension = $this->activeSuspension($contractorId, $date);
                if ($suspension !== null) {
                    $applies = false;
                    $detail['reason'] = 'suspension';
                    $detail['suspension'] = ['id' => (string) $suspension->id, 'fiscal_year' => (int) $suspension->fiscal_year, 'reference' => (string) $suspension->reference];
                }
            }
        }

        $withholding = $applies ? $amount->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HALF_UP) : BigDecimal::zero()->toScale(2);
        $detail['applies'] = $applies;

        return ['rate' => (string) $rate, 'applies' => $applies, 'withholding' => (string) $withholding->toScale(2),
            'net' => (string) $amount->minus($withholding)->toScale(2), 'detail' => $detail];
    }

    /** Constancia de suspensión vigente a la fecha (no revocada). */
    public function activeSuspension(string $contractorId, string $date): ?\stdClass
    {
        /** @var \stdClass|null $row */
        $row = DB::table('contractor_withholding_suspensions')->where('contractor_id', $contractorId)->where('status', 'active')
            ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
            ->orderByDesc('valid_from')->first();

        return $row;
    }
}
