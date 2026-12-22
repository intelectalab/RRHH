<?php

namespace App\Modules\Payroll\Application;

use App\Modules\Payroll\Infrastructure\Country\DataPayrollCountryPack;
use App\Modules\Payroll\Infrastructure\Country\SpecialRegimeContext;
use App\Modules\Payroll\Infrastructure\PayrollParameters;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * NOM-11 · Obras de construcción civil y categoría del trabajador por obra con vigencia (docs/18 §4.3).
 *
 * - El costo de la obra se convierte a UIT con la UIT vigente al inicio de la obra y se compara con el parámetro
 *   del régimen `cc_costo_obra_min_uit` (RN-PE-CC-01): solo por encima del umbral la obra aplica el régimen; en
 *   otra, la relación se calcula en el régimen por defecto del país. Ningún umbral está en el código (regla 4).
 * - La categoría (operario, oficial, peón) y la especialidad tienen vigencia: asignar desde una fecha cierra la
 *   vigente el día anterior e inserta otra (regla 2); un cambio a mitad de semana parte la semana en tramos.
 * - Terminar una obra es una acción (regla 3): cierra las asignaciones vigentes al día de término.
 */
final class ConstructionWorks
{
    public function __construct(
        private readonly LegalParameters $legal,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $legalEntityId, ?string $status): array
    {
        $q = DB::table('pe_construction_works')->whereNull('deleted_at')->orderBy('code');
        if ($legalEntityId !== null) {
            $q->where('legal_entity_id', $legalEntityId);
        }
        if ($status !== null) {
            $q->where('status', $status);
        }

        return array_values($q->get()->map(fn ($r) => $this->present($r))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return $this->present($this->row($id));
    }

    /**
     * @param  array{legal_entity_id: string, site_id?: string|null, code: string, name: string, budget?: array{amount: string, currency: string}|null, starts_on: string, ends_on?: string|null}  $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        if (DB::table('pe_construction_works')->where('legal_entity_id', $input['legal_entity_id'])->where('code', $input['code'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('conflict', 409, (string) trans('payroll.construction.code_exists'));
        }
        $this->checkSite($input['legal_entity_id'], $input['site_id'] ?? null);
        $evaluation = $this->evaluate($input['legal_entity_id'], $input['budget'] ?? null, $input['starts_on']);
        $id = DB::transaction(function () use ($input, $evaluation): string {
            $values = [
                'tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $input['legal_entity_id'], 'site_id' => $input['site_id'] ?? null,
                'code' => $input['code'], 'name' => $input['name'], 'starts_on' => $input['starts_on'], 'ends_on' => $input['ends_on'] ?? null,
            ] + $evaluation;
            $id = (string) DB::table('pe_construction_works')->insertGetId($values);
            $this->audit->record('construction_work.created', 'construction_work', $id, null, array_diff_key($values, ['tenant_id' => true]));

            return $id;
        });

        return $this->show($id);
    }

    /**
     * @param  array{site_id?: string|null, name?: string, budget?: array{amount: string, currency: string}|null, starts_on?: string, ends_on?: string|null}  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->row($id);
        if ($before->status === 'finished') {
            throw new AyniException('invalid_transition', 409, (string) trans('payroll.construction.finished'));
        }
        $entity = (string) $before->legal_entity_id;
        if (array_key_exists('site_id', $input)) {
            $this->checkSite($entity, $input['site_id']);
        }
        $values = array_intersect_key($input, array_flip(['site_id', 'name', 'starts_on', 'ends_on']));
        $startsOn = (string) ($values['starts_on'] ?? substr((string) $before->starts_on, 0, 10));
        $endsOn = array_key_exists('ends_on', $values) ? $values['ends_on'] : ($before->ends_on === null ? null : substr((string) $before->ends_on, 0, 10));
        if ($endsOn !== null && $endsOn < $startsOn) {
            throw self::invalid('ends_on', 'after_or_equal', (string) trans('payroll.construction.ends_before_start'));
        }
        if (array_key_exists('budget', $input) || isset($values['starts_on'])) {
            $budget = array_key_exists('budget', $input) ? $input['budget']
                : ($before->budget_amount === null ? null : ['amount' => (string) $before->budget_amount, 'currency' => (string) $before->currency]);
            $values += $this->evaluate($entity, $budget, $startsOn);
        }
        DB::transaction(function () use ($id, $before, $values): void {
            DB::table('pe_construction_works')->where('id', $id)->update($values + ['updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('construction_work.updated', 'construction_work', $id, array_intersect_key((array) $before, $values), $values);
        });

        return $this->show($id);
    }

    /** @return array<string, mixed> */
    public function finish(string $id, ?string $endsOn, ?string $reason): array
    {
        $work = $this->row($id);
        if ($work->status === 'finished') {
            throw new AyniException('invalid_transition', 409, (string) trans('payroll.construction.finished'));
        }
        $end = $endsOn ?? LocalDate::string();
        if ($end < substr((string) $work->starts_on, 0, 10)) {
            throw self::invalid('effective_on', 'after_or_equal', (string) trans('payroll.construction.ends_before_start'));
        }
        DB::transaction(function () use ($id, $work, $end, $reason): void {
            DB::table('pe_construction_works')->where('id', $id)->update(['status' => 'finished', 'ends_on' => $end, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            // RN-PE-CC-12 · Las asignaciones vigentes terminan con la obra; la liquidación sigue su propio flujo (LIQ).
            DB::table('pe_construction_assignments')->where('construction_work_id', $id)->where('valid_from', '<=', $end)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $end))
                ->update(['valid_to' => $end, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('construction_work.finished', 'construction_work', $id, ['status' => $work->status, 'ends_on' => $work->ends_on],
                ['status' => 'finished', 'ends_on' => $end, 'reason' => $reason]);
        });

        return $this->show($id);
    }

    /** @return list<array<string, mixed>> */
    public function assignments(?string $employmentId, ?string $workId, ?string $asOf): array
    {
        $q = DB::table('pe_construction_assignments')->orderBy('employment_id')->orderBy('valid_from');
        if ($employmentId !== null) {
            $q->where('employment_id', $employmentId);
        }
        if ($workId !== null) {
            $q->where('construction_work_id', $workId);
        }
        if ($asOf !== null) {
            $q->where('valid_from', '<=', $asOf)->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $asOf));
        }

        return array_values($q->get()->map(fn ($r) => $this->presentAssignment($r))->all());
    }

    /** @return array<string, mixed> */
    public function assignment(string $id): array
    {
        return $this->presentAssignment($this->assignmentRow($id));
    }

    /**
     * RN-PE-CC-02 · Asigna la categoría desde una fecha: cierra la vigente el día anterior e inserta otra. Una
     * asignación que empieza después de la fecha no se pisa (409).
     *
     * @param  array{employment_id: string, construction_work_id: string, category: string, specialty_code?: string|null, valid_from: string}  $input
     * @return array<string, mixed>
     */
    public function assign(array $input, ?string $userId): array
    {
        $work = $this->row($input['construction_work_id']);
        $emp = DB::table('employments')->where('id', $input['employment_id'])->whereNull('deleted_at')->first(['id', 'legal_entity_id', 'hire_date', 'termination_date']);
        if ($emp === null) {
            throw new AyniException('not_found', 404);
        }
        $from = $input['valid_from'];
        if ((string) $emp->legal_entity_id !== (string) $work->legal_entity_id) {
            throw self::invalid('construction_work_id', 'same_legal_entity', (string) trans('payroll.construction.other_entity'));
        }
        if ($work->status === 'finished' || $from < substr((string) $work->starts_on, 0, 10) || ($work->ends_on !== null && $from > substr((string) $work->ends_on, 0, 10))) {
            throw self::invalid('valid_from', 'within_work', (string) trans('payroll.construction.outside_work'));
        }
        if ($from < substr((string) $emp->hire_date, 0, 10) || ($emp->termination_date !== null && $from > substr((string) $emp->termination_date, 0, 10))) {
            throw self::invalid('valid_from', 'within_employment', (string) trans('payroll.construction.outside_employment'));
        }
        $specialty = isset($input['specialty_code']) && $input['specialty_code'] !== '' ? $input['specialty_code'] : null;
        if ($specialty !== null && $input['category'] !== 'operario') {
            throw self::invalid('specialty_code', 'operario_only', (string) trans('payroll.construction.specialty_operario'));
        }
        if (DB::table('pe_construction_assignments')->where('employment_id', $input['employment_id'])->where('valid_from', '>=', $from)->exists()) {
            throw new AyniException('conflict', 409, (string) trans('payroll.construction.later_assignment'));
        }
        $id = DB::transaction(function () use ($input, $from, $specialty, $userId): string {
            $current = DB::table('pe_construction_assignments')->where('employment_id', $input['employment_id'])->where('valid_from', '<', $from)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->first();
            $previousEnd = CarbonImmutable::parse($from)->subDay()->toDateString();
            if ($current !== null) {
                DB::table('pe_construction_assignments')->where('id', $current->id)
                    ->update(['valid_to' => $previousEnd, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            }
            $values = ['tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $input['employment_id'], 'construction_work_id' => $input['construction_work_id'],
                'category' => $input['category'], 'specialty_code' => $specialty, 'valid_from' => $from];
            $id = (string) DB::table('pe_construction_assignments')->insertGetId($values);
            $this->audit->record('construction_assignment.created', 'construction_assignment', $id,
                $current === null ? null : ['assignment_id' => (string) $current->id, 'category' => $current->category, 'valid_to' => $current->valid_to],
                array_diff_key($values, ['tenant_id' => true]) + ['closed_assignment_id' => $current?->id, 'recorded_by_user_id' => $userId]);

            return $id;
        });

        return $this->assignment($id);
    }

    /**
     * Termina una asignación en una fecha (último día en la obra con esa categoría).
     *
     * @return array<string, mixed>
     */
    public function cancelAssignment(string $id, ?string $effectiveOn, ?string $reason): array
    {
        $a = $this->assignmentRow($id);
        $end = $effectiveOn ?? LocalDate::string();
        $from = substr((string) $a->valid_from, 0, 10);
        if ($a->valid_to !== null && substr((string) $a->valid_to, 0, 10) <= $end) {
            throw new AyniException('invalid_transition', 409, (string) trans('payroll.construction.already_ended'));
        }
        if ($end < $from) {
            throw self::invalid('effective_on', 'after_or_equal', (string) trans('payroll.construction.cancel_before_start'));
        }
        DB::transaction(function () use ($id, $a, $end, $reason): void {
            DB::table('pe_construction_assignments')->where('id', $id)->update(['valid_to' => $end, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('construction_assignment.ended', 'construction_assignment', $id, ['valid_to' => $a->valid_to], ['valid_to' => $end, 'reason' => $reason]);
        });

        return $this->assignment($id);
    }

    /**
     * RN-PE-CC-01 · Costo de la obra en UIT (UIT vigente al inicio) y si aplica el régimen. Sin presupuesto, o sin
     * los parámetros con valor, queda sin evaluar (null) y la relación no se calcula en el régimen especial.
     *
     * @param  array{amount: string, currency: string}|null  $budget
     * @return array{budget_amount: string|null, currency: string|null, budget_in_uit: string|null, special_regime_applies: bool|null}
     */
    private function evaluate(string $legalEntityId, ?array $budget, string $startsOn): array
    {
        if ($budget === null) {
            return ['budget_amount' => null, 'currency' => null, 'budget_in_uit' => null, 'special_regime_applies' => null];
        }
        $country = (string) DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code');
        $params = new PayrollParameters($this->legal, $country, SpecialRegimeContext::regimeFor($country, SpecialRegimeContext::CONSTRUCTION), $legalEntityId, $startsOn);
        $uit = $params->resolve('uit');
        $min = $params->resolve('cc_costo_obra_min_uit');
        $inUit = null;
        $applies = null;
        if ($uit !== null && is_numeric($uit['value']) && BigDecimal::of($uit['value'])->isPositive()) {
            $inUit = BigDecimal::of($budget['amount'])->dividedBy(BigDecimal::of($uit['value']), 4, RoundingMode::HALF_UP);
            if ($min !== null && is_numeric($min['value'])) {
                $applies = $inUit->isGreaterThan(BigDecimal::of($min['value']));
            }
        }

        return ['budget_amount' => (string) BigDecimal::of($budget['amount'])->toScale(2, RoundingMode::HALF_UP), 'currency' => $budget['currency'],
            'budget_in_uit' => $inUit === null ? null : (string) $inUit, 'special_regime_applies' => $applies];
    }

    private function checkSite(string $legalEntityId, ?string $siteId): void
    {
        if ($siteId !== null && ! DB::table('sites')->where('id', $siteId)->exists()) {
            throw self::invalid('site_id', 'exists', (string) trans('payroll.construction.site_unknown'));
        }
    }

    private function row(string $id): \stdClass
    {
        $row = DB::table('pe_construction_works')->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }

    private function assignmentRow(string $id): \stdClass
    {
        $row = DB::table('pe_construction_assignments')->where('id', $id)->first();
        if ($row === null) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $r): array
    {
        $applies = $r->special_regime_applies === null ? null : (bool) $r->special_regime_applies;
        $country = (string) DB::table('legal_entities')->where('id', $r->legal_entity_id)->value('country_code');
        $pack = new DataPayrollCountryPack($country);

        return [
            'id' => (string) $r->id, 'legal_entity_id' => (string) $r->legal_entity_id, 'site_id' => $r->site_id === null ? null : (string) $r->site_id,
            'code' => (string) $r->code, 'name' => (string) $r->name,
            'budget' => $r->budget_amount === null ? null : ['amount' => (string) BigDecimal::of((string) $r->budget_amount)->toScale(2), 'currency' => (string) $r->currency],
            'budget_in_uit' => $r->budget_in_uit === null ? null : (float) $r->budget_in_uit,
            'special_regime_applies' => $applies,
            // RN-PE-CC-01 · Régimen con el que se calcula a los trabajadores asignados a la obra.
            'regime_applied' => $applies === true ? SpecialRegimeContext::regimeFor($country, SpecialRegimeContext::CONSTRUCTION) : $pack->defaultRegime(),
            'starts_on' => substr((string) $r->starts_on, 0, 10), 'ends_on' => $r->ends_on === null ? null : substr((string) $r->ends_on, 0, 10),
            'status' => (string) $r->status,
            'assigned_workers' => DB::table('pe_construction_assignments')->where('construction_work_id', $r->id)
                ->where('valid_from', '<=', LocalDate::string())
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', LocalDate::string()))->count(),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601ZuluString(),
            'updated_at' => CarbonImmutable::parse((string) $r->updated_at)->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentAssignment(\stdClass $r): array
    {
        $work = DB::table('pe_construction_works')->where('id', $r->construction_work_id)->first(['code', 'name']);

        $person = DB::table('employments AS e')->join('people AS p', 'p.id', '=', 'e.person_id')->where('e.id', $r->employment_id)
            ->first(['e.employee_code', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return [
            'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname.' '.($person->maternal_surname ?? '')),
            'employee_code' => $person?->employee_code,
            'id' => (string) $r->id, 'employment_id' => (string) $r->employment_id, 'construction_work_id' => (string) $r->construction_work_id,
            'construction_work_code' => (string) ($work->code ?? ''), 'construction_work_name' => (string) ($work->name ?? ''),
            'category' => (string) $r->category, 'specialty_code' => $r->specialty_code === null ? null : (string) $r->specialty_code,
            'valid_from' => substr((string) $r->valid_from, 0, 10), 'valid_to' => $r->valid_to === null ? null : substr((string) $r->valid_to, 0, 10),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601ZuluString(),
            'updated_at' => CarbonImmutable::parse((string) $r->updated_at)->toIso8601ZuluString(),
        ];
    }

    private static function invalid(string $field, string $rule, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => $rule, 'message' => $message]]);
    }
}
