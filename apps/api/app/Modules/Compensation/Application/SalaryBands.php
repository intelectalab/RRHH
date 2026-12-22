<?php

namespace App\Modules\Compensation\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * COM-2 · Bandas salariales por puesto, nivel, familia o categoría, con variantes por sede, razón social o país.
 *
 * - Una banda se identifica por band_key; cada cambio de montos o criterios es una versión nueva con fecha efectiva:
 *   se cierra la vigente el día anterior y se inserta otra (regla 2, EffectiveDated). Nada se sobrescribe.
 * - Cerrar (archivar) una banda es fijar el último día de su vigencia; la historia se conserva.
 * - Auditoría con antes y después y evento salary_band.changed (M-COM §11).
 */
final class SalaryBands
{
    public const CRITERIA = ['job_level_id', 'job_family_id', 'job_category_id', 'job_profile_id', 'legal_entity_id', 'site_id', 'country_code'];

    public function __construct(
        private readonly EffectiveDated $validity,
        private readonly BandResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    public function find(string $id): \stdClass
    {
        $band = DB::table('salary_bands')->where('id', $id)->whereNull('deleted_at')->first();
        if ($band === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.bands.not_found'));
        }

        return $band;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, string $userId): \stdClass
    {
        $values = $this->values($input, null);
        $from = (string) $input['valid_from'];
        $key = (string) Str::uuid();

        return DB::transaction(function () use ($values, $from, $key, $userId, $input): \stdClass {
            $id = $this->validity->change('salary_bands', ['tenant_id' => TenancyScope::requireTenant(), 'band_key' => $key],
                $values + ['created_by_user_id' => $userId, 'change_reason' => $input['change_reason'] ?? null], $from);
            if (isset($input['valid_to'])) {
                $this->closeAt($key, (string) $input['valid_to'], $from);
            }
            $band = $this->find($id);
            $this->audit->record('salary_band.created', 'salary_band', $id, null, $this->snapshot($band));
            $this->event($band);

            return $band;
        });
    }

    /**
     * Cambio con fecha efectiva (effective_on, por defecto hoy): nueva versión con los valores combinados.
     *
     * @param  array<string, mixed>  $input
     */
    public function change(\stdClass $band, array $input, string $userId): \stdClass
    {
        $from = (string) ($input['effective_on'] ?? $input['valid_from'] ?? LocalDate::string());
        $current = $this->resolver->versionAt((string) $band->id, $from);
        if ($current === null) {
            throw new AyniException('invalid_transition', 409, (string) trans('compensation.bands.not_in_force'));
        }
        $values = $this->values($input, $current);

        return DB::transaction(function () use ($current, $values, $from, $userId, $input): \stdClass {
            $id = $this->validity->change('salary_bands', ['tenant_id' => TenancyScope::requireTenant(), 'band_key' => (string) $current->band_key],
                $values + ['created_by_user_id' => $userId, 'change_reason' => $input['change_reason'] ?? null], $from);
            $band = $this->find($id);
            $this->audit->record('salary_band.changed', 'salary_band', $id, $this->snapshot($current), $this->snapshot($band), $input['change_reason'] ?? null);
            $this->event($band);

            return $band;
        });
    }

    public function archive(\stdClass $band, string $lastDay, ?string $reason): \stdClass
    {
        return DB::transaction(function () use ($band, $lastDay, $reason): \stdClass {
            $current = $this->resolver->versionAt((string) $band->id, $lastDay);
            if ($current === null) {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.bands.not_in_force'));
            }
            $this->closeAt((string) $current->band_key, $lastDay, substr((string) $current->valid_from, 0, 10));
            $closed = $this->find((string) $current->id);
            $this->audit->record('salary_band.archived', 'salary_band', (string) $current->id, ['valid_to' => $current->valid_to], ['valid_to' => $lastDay], $reason);
            $this->event($closed);

            return $closed;
        });
    }

    /**
     * @return list<\stdClass>
     */
    public function history(\stdClass $band): array
    {
        return $this->validity->history('salary_bands', ['band_key' => (string) $band->band_key, 'deleted_at' => null]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $band): array
    {
        return $this->resolver->presentBand($band);
    }

    private function closeAt(string $key, string $lastDay, string $from): void
    {
        if ($lastDay < $from) {
            throw ValidationException::withMessages(['valid_to' => [(string) trans('compensation.bands.valid_to_before')]]);
        }
        $this->validity->close('salary_bands', ['tenant_id' => TenancyScope::requireTenant(), 'band_key' => $key, 'deleted_at' => null], $lastDay);
    }

    /**
     * Valores de la versión: los del pedido sobre los de la versión vigente. Montos en decimal exacto y coherentes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function values(array $input, ?\stdClass $current): array
    {
        $pick = fn (string $k) => array_key_exists($k, $input) ? $input[$k] : ($current === null ? null : $current->{$k});
        $money = function (string $field, string $column) use ($input, $current): ?string {
            if (array_key_exists($field, $input)) {
                return $input[$field] === null ? null : (string) BigDecimal::of((string) $input[$field]['amount'])->toScale(2, RoundingMode::HALF_UP);
            }

            return $current === null || $current->{$column} === null ? null : (string) $current->{$column};
        };
        $currency = strtoupper((string) ($input['min']['currency'] ?? $input['max']['currency'] ?? ($current === null ? '' : $current->currency)));
        foreach (['min', 'mid', 'max'] as $f) {
            if (isset($input[$f]['currency']) && strtoupper((string) $input[$f]['currency']) !== $currency) {
                throw ValidationException::withMessages([$f.'.currency' => [(string) trans('compensation.bands.same_currency')]]);
            }
        }
        $min = $money('min', 'min_amount');
        $mid = $money('mid', 'mid_amount');
        $max = $money('max', 'max_amount');
        if ($min === null || $max === null || $currency === '') {
            throw ValidationException::withMessages(['min' => [(string) trans('compensation.bands.amounts_required')]]);
        }
        if (BigDecimal::of($min)->isNegative() || BigDecimal::of($max)->isLessThan($min)) {
            throw ValidationException::withMessages(['max' => [(string) trans('compensation.bands.max_below_min')]]);
        }
        if ($mid !== null && (BigDecimal::of($mid)->isLessThan($min) || BigDecimal::of($mid)->isGreaterThan($max))) {
            throw ValidationException::withMessages(['mid' => [(string) trans('compensation.bands.mid_outside')]]);
        }
        $values = ['name' => (string) $pick('name'), 'min_amount' => $min, 'mid_amount' => $mid, 'max_amount' => $max, 'currency' => $currency];
        foreach (self::CRITERIA as $c) {
            $values[$c] = $pick($c);
        }
        if ($values['job_level_id'] === null && $values['job_family_id'] === null && $values['job_category_id'] === null && $values['job_profile_id'] === null) {
            throw ValidationException::withMessages(['job_profile_id' => [(string) trans('compensation.bands.criteria_required')]]);
        }
        $this->checkExists('job_levels', $values['job_level_id'], 'job_level_id');
        $this->checkExists('job_families', $values['job_family_id'], 'job_family_id');
        $this->checkExists('job_categories', $values['job_category_id'], 'job_category_id');
        $this->checkExists('job_profiles', $values['job_profile_id'], 'job_profile_id');
        $this->checkExists('legal_entities', $values['legal_entity_id'], 'legal_entity_id');
        $this->checkExists('sites', $values['site_id'], 'site_id');

        return $values;
    }

    private function checkExists(string $table, mixed $id, string $field): void
    {
        if ($id !== null && ! DB::table($table)->where('id', $id)->exists()) {
            throw ValidationException::withMessages([$field => [(string) trans('compensation.bands.invalid_reference')]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(\stdClass $b): array
    {
        return ['name' => $b->name, 'min_amount' => (string) $b->min_amount, 'mid_amount' => $b->mid_amount === null ? null : (string) $b->mid_amount,
            'max_amount' => (string) $b->max_amount, 'currency' => $b->currency, 'valid_from' => substr((string) $b->valid_from, 0, 10),
            'valid_to' => $b->valid_to === null ? null : substr((string) $b->valid_to, 0, 10)];
    }

    private function event(\stdClass $band): void
    {
        $this->outbox->record(DomainEventTypes::SALARY_BAND_CHANGED, 'salary_band', (string) $band->id, [
            'band_key' => (string) $band->band_key,
            'salary_band_id' => (string) $band->id,
            'valid_from' => substr((string) $band->valid_from, 0, 10),
            'valid_to' => $band->valid_to === null ? null : substr((string) $band->valid_to, 0, 10),
        ]);
    }
}
