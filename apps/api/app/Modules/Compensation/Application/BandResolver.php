<?php

namespace App\Modules\Compensation\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Money\CurrencyConverter;
use App\Shared\Money\Money;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * COM-2 · COM-3 · RN-COM-12 · Banda vigente de una relación laboral y posición de su sueldo dentro de ella.
 *
 * - Una banda tiene versiones (misma band_key); a una fecha rige una sola (restricción de exclusión).
 * - La banda de la relación es la de su posición; si la posición no tiene banda, la más específica que calce con su
 *   puesto (puesto > nivel > familia > categoría), prefiriendo la variante de su sede, razón social o país.
 * - El sueldo se lleva a mensual (un jornal por compensaciones.dias_mes_equivalente; un sueldo por hora no se compara)
 *   y se convierte a la moneda de la banda con el tipo de cambio de la fecha (CurrencyConverter, CFG-7).
 * - Todo en decimales exactos; el cálculo es del servidor (regla 11).
 */
final class BandResolver
{
    public function __construct(
        private readonly CurrencyConverter $fx,
        private readonly ParameterResolver $parameters,
        private readonly MasterData $masterData,
    ) {}

    /** Versión vigente a la fecha de la banda a la que pertenece $bandId (cualquier versión). */
    public function versionAt(string $bandId, string $date): ?\stdClass
    {
        $key = DB::table('salary_bands')->where('id', $bandId)->value('band_key');
        if ($key === null) {
            return null;
        }
        $q = DB::table('salary_bands')->where('band_key', $key)->whereNull('deleted_at');
        EffectiveDated::applyAsOf($q, $date);

        /** @var \stdClass|null */
        return $q->first();
    }

    /**
     * Asignación vigente de la relación a la fecha (puesto, posición, unidad, sede).
     */
    public function assignmentAt(string $employmentId, string $date): ?\stdClass
    {
        $q = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at');
        EffectiveDated::applyAsOf($q, $date);

        /** @var \stdClass|null */
        return $q->first(['job_profile_id', 'position_id', 'org_unit_id', 'site_id', 'manager_employment_id']);
    }

    /**
     * @return array{band: \stdClass, source: string}|null
     */
    public function forEmployment(string $employmentId, string $date): ?array
    {
        $assignment = $this->assignmentAt($employmentId, $date);
        if ($assignment === null) {
            return null;
        }
        if ($assignment->position_id !== null) {
            $bandId = DB::table('positions')->where('id', $assignment->position_id)->value('salary_band_id');
            if ($bandId !== null && ($band = $this->versionAt((string) $bandId, $date)) !== null) {
                return ['band' => $band, 'source' => 'position'];
            }
        }
        $profile = DB::table('job_profiles')->where('id', $assignment->job_profile_id)->first(['id', 'job_level_id', 'job_family_id', 'job_category_id']);
        if ($profile === null) {
            return null;
        }
        $employment = DB::table('employments as e')->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')
            ->where('e.id', $employmentId)->first(['e.legal_entity_id', 'l.country_code']);
        $q = DB::table('salary_bands')->whereNull('deleted_at')
            ->where(fn ($w) => $w->where('job_profile_id', $profile->id)
                ->orWhere(fn ($x) => $x->whereNull('job_profile_id')->where(fn ($y) => $y
                    ->when($profile->job_level_id !== null, fn ($z) => $z->orWhere('job_level_id', $profile->job_level_id))
                    ->when($profile->job_family_id !== null, fn ($z) => $z->orWhere('job_family_id', $profile->job_family_id))
                    ->when($profile->job_category_id !== null, fn ($z) => $z->orWhere('job_category_id', $profile->job_category_id)))));
        EffectiveDated::applyAsOf($q, $date);
        $best = null;
        $bestScore = -1.0;
        foreach ($q->get() as $band) {
            // Una variante de otra sede, razón social o país no aplica.
            if (($band->site_id !== null && $band->site_id !== $assignment->site_id)
                || ($band->legal_entity_id !== null && $band->legal_entity_id !== $employment?->legal_entity_id)
                || ($band->country_code !== null && $band->country_code !== $employment?->country_code)) {
                continue;
            }
            // Un criterio fijado en la banda que no calza con el puesto la descarta.
            if (($band->job_level_id !== null && $band->job_level_id !== $profile->job_level_id)
                || ($band->job_family_id !== null && $band->job_family_id !== $profile->job_family_id)
                || ($band->job_category_id !== null && $band->job_category_id !== $profile->job_category_id)) {
                continue;
            }
            $score = ($band->job_profile_id !== null ? 8 : 0) + ($band->job_level_id !== null ? 4 : 0)
                + ($band->job_family_id !== null ? 2 : 0) + ($band->job_category_id !== null ? 1 : 0)
                + ($band->site_id !== null ? 0.4 : 0) + ($band->legal_entity_id !== null ? 0.2 : 0) + ($band->country_code !== null ? 0.1 : 0);
            if ($best === null || $score > $bestScore || ($score === $bestScore && (string) $band->valid_from > (string) $best->valid_from)) {
                $best = $band;
                $bestScore = $score;
            }
        }

        return $best === null ? null : ['band' => $best, 'source' => 'job_profile'];
    }

    /** Compensación vigente (sueldo base) de la relación a la fecha. */
    public function compensationAt(string $employmentId, string $date): ?\stdClass
    {
        // HIS-6 · C-11: el sueldo vigente se pide al servicio de datos maestros, no a la tabla fuente.
        $s = $this->masterData->salaryAt($employmentId, $date);

        return $s === null ? null : (object) ['id' => $s['id'], 'base_salary' => $s['amount'], 'currency' => $s['currency'], 'salary_basis' => $s['salary_basis'], 'valid_from' => $s['valid_from']];
    }

    /**
     * Sueldo mensual equivalente (string) o null si no se puede comparar (por hora).
     */
    public function monthlyEquivalent(string $amount, string $basis, ?string $legalEntityId): ?string
    {
        return match ($basis) {
            'monthly' => $amount,
            'daily' => (string) BigDecimal::of($amount)->multipliedBy((string) ($this->parameters->value('compensaciones.dias_mes_equivalente', $legalEntityId) ?? 30))->toScale(2, RoundingMode::HALF_UP),
            default => null,
        };
    }

    /**
     * Posición de un monto (en la moneda de origen) dentro de la banda, a la fecha.
     *
     * @return array{band_position: string, salary_in_band_currency: array{amount: string, currency: string}|null, compa_ratio: string|null, penetration_pct: string|null, exchange_rate: string|null, referential_rate: bool}
     */
    public function place(\stdClass $band, string $amount, string $currency, string $date): array
    {
        $rate = null;
        $referential = false;
        try {
            $converted = $this->fx->convert(new Money($amount, $currency), (string) $band->currency, $date);
            $value = $converted['converted']->amount;
            $rate = $converted['rate'];
            $referential = $converted['referential'];
        } catch (AyniException) {
            return ['band_position' => 'no_exchange_rate', 'salary_in_band_currency' => null, 'compa_ratio' => null, 'penetration_pct' => null, 'exchange_rate' => null, 'referential_rate' => false];
        }
        $v = BigDecimal::of($value);
        $min = BigDecimal::of((string) $band->min_amount);
        $max = BigDecimal::of((string) $band->max_amount);
        $mid = $band->mid_amount !== null ? BigDecimal::of((string) $band->mid_amount) : $min->plus($max)->dividedBy(2, 2, RoundingMode::HALF_UP);
        $position = $v->isLessThan($min) ? 'below' : ($v->isGreaterThan($max) ? 'above' : 'within');

        return [
            'band_position' => $position,
            'salary_in_band_currency' => ['amount' => (string) $v->toScale(2, RoundingMode::HALF_UP), 'currency' => (string) $band->currency],
            'compa_ratio' => $mid->isZero() ? null : (string) $v->dividedBy($mid, 3, RoundingMode::HALF_UP),
            'penetration_pct' => $max->isEqualTo($min) ? null : (string) $v->minus($min)->multipliedBy(100)->dividedBy($max->minus($min), 2, RoundingMode::HALF_UP),
            'exchange_rate' => $rate,
            'referential_rate' => $referential,
        ];
    }

    /**
     * Banda y posición del sueldo vigente de la relación a la fecha.
     *
     * @return array<string, mixed>
     */
    public function positionOf(string $employmentId, string $date): array
    {
        $found = $this->forEmployment($employmentId, $date);
        $comp = $this->compensationAt($employmentId, $date);
        $legalEntity = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
        $out = [
            'employment_id' => $employmentId,
            'as_of' => $date,
            'band' => $found === null ? null : $this->presentBand($found['band']),
            'band_source' => $found['source'] ?? null,
            'base_salary' => $comp === null ? null : ['amount' => (string) BigDecimal::of((string) $comp->base_salary)->toScale(2), 'currency' => (string) $comp->currency],
            'salary_basis' => $comp?->salary_basis,
            'band_position' => $found === null ? 'no_band' : ($comp === null ? 'no_salary' : 'not_comparable'),
            'salary_in_band_currency' => null,
            'compa_ratio' => null,
            'penetration_pct' => null,
            'exchange_rate' => null,
            'referential_rate' => false,
        ];
        if ($found === null || $comp === null) {
            return $out;
        }
        $monthly = $this->monthlyEquivalent((string) $comp->base_salary, (string) $comp->salary_basis, $legalEntity === null ? null : (string) $legalEntity);
        if ($monthly === null) {
            return $out;
        }

        return array_merge($out, $this->place($found['band'], $monthly, (string) $comp->currency, $date));
    }

    /**
     * @return array<string, mixed>
     */
    public function presentBand(\stdClass $b): array
    {
        $money = fn ($v): ?array => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => (string) $b->currency];

        // Un Money opcional sin valor se omite (el contrato no admite null en una referencia a Money).
        return array_filter([
            'id' => $b->id,
            'band_key' => $b->band_key,
            'name' => $b->name,
            'job_level_id' => $b->job_level_id,
            'job_family_id' => $b->job_family_id,
            'job_category_id' => $b->job_category_id,
            'job_profile_id' => $b->job_profile_id,
            'legal_entity_id' => $b->legal_entity_id,
            'site_id' => $b->site_id,
            'country_code' => $b->country_code,
            'min' => $money($b->min_amount),
            'mid' => $money($b->mid_amount),
            'max' => $money($b->max_amount),
            'valid_from' => substr((string) $b->valid_from, 0, 10),
            'valid_to' => $b->valid_to === null ? null : substr((string) $b->valid_to, 0, 10),
            'change_reason' => $b->change_reason,
            'created_at' => $b->created_at === null ? null : (string) $b->created_at,
            'updated_at' => $b->updated_at === null ? null : (string) $b->updated_at,
        ], fn ($v, string $k): bool => $k !== 'mid' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }
}
