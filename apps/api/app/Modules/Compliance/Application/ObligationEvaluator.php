<?php

namespace App\Modules\Compliance\Application;

use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CUM-1 · CUM-2 · CUM-4 · CUM-5 · Evaluación de las obligaciones del catálogo del país para una empresa.
 *
 * Cada obligación aplicable queda en compliance_obligations (una fila por empresa y clave; el lactario, una por sede)
 * con su semáforo y la explicación con los datos y la regla que lo producen (RN-CUM-02). Si faltan datos el estado es
 * «sin datos» con la lista de lo que falta, nunca «cumple» por omisión (RN-CUM-03); si no aplica, «no aplica» con la
 * razón (RN-CUM-11). Los umbrales son parámetros legales con vigencia (RN-CUM-01): si el parámetro aún no tiene valor
 * confirmado, la aplicabilidad también queda «sin datos».
 *
 * Donde el sistema tiene datos (pólizas, comités, política salarial, dotación, discapacidad con consentimiento,
 * mujeres en edad fértil por sede) los usa; donde no, se basa en la evidencia cargada con su vigencia (RN-CUM-10).
 * Cada cambio de estado se asienta en el libro de cumplimiento (cadena obligation:{id}) y sale por outbox.
 */
final class ObligationEvaluator
{
    public function __construct(
        private readonly LegalParameters $legal,
        private readonly ParameterResolver $parameters,
        private readonly ComplianceLedger $ledger,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Evalúa todas las obligaciones de una empresa a una fecha. Devuelve cuántas cambiaron de estado.
     */
    public function evaluateEntity(string $entityId, ?string $asOf = null): int
    {
        $date = $asOf ?? LocalDate::string();
        $changed = 0;
        foreach (DB::table('compliance_obligation_templates')->where('country_code', CountryPackData::tenantCountry())->orderBy('code')->get() as $tpl) {
            $rule = json_decode((string) $tpl->applicability_rule, true) ?: [];
            foreach ($this->evaluateTemplate($entityId, (string) $tpl->code, $rule, $date) as $result) {
                $changed += $this->store($entityId, $tpl, $result, $date) ? 1 : 0;
            }
        }

        return $changed;
    }

    /** Reevalúa una sola obligación (su empresa y su plantilla). */
    public function evaluateObligation(string $obligationId, ?string $asOf = null): bool
    {
        $o = DB::table('compliance_obligations')->where('id', $obligationId)->whereNull('deleted_at')->first();
        if ($o === null) {
            return false;
        }
        $tpl = DB::table('compliance_obligation_templates')->where('code', $o->template_code)->first();
        if ($tpl === null) {
            return false;
        }
        $rule = json_decode((string) $tpl->applicability_rule, true) ?: [];
        $date = $asOf ?? LocalDate::string();
        $changed = false;
        foreach ($this->evaluateTemplate((string) $o->legal_entity_id, (string) $tpl->code, $rule, $date) as $result) {
            if ($result['key'] === (string) $o->obligation_key) {
                $changed = $this->store((string) $o->legal_entity_id, $tpl, $result, $date);
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return list<array{key: string, site_id: string|null, name_suffix: string|null, applies: bool|null, applicability: string, status: string, explanation: string, data: array<string, mixed>, missing: list<string>}>
     */
    private function evaluateTemplate(string $entityId, string $code, array $rule, string $date): array
    {
        $headcount = $this->headcount($entityId, $date);
        if ($code === 'lactation_room') {
            return $this->lactation($entityId, $rule, $date);
        }
        [$applies, $applicability, $data, $missing] = $this->applicability($entityId, $rule, $date, $headcount);
        $base = ['key' => $code, 'site_id' => null, 'name_suffix' => null, 'applies' => $applies, 'applicability' => $applicability];
        if ($applies === false) {
            return [$base + ['status' => 'not_applicable', 'explanation' => $applicability, 'data' => $data, 'missing' => []]];
        }
        if ($applies === null) {
            return [$base + ['status' => 'unknown', 'explanation' => (string) trans('compliance.explain.missing_data'), 'data' => $data, 'missing' => $missing]];
        }
        $evaluated = match ((string) ($rule['evaluator'] ?? '')) {
            'sst_committee' => $this->sstCommittee($entityId, $date, $headcount),
            'harassment_committee' => $this->harassment($entityId, $date),
            'salary_policy' => $this->salaryPolicy($entityId, $date),
            'life_insurance' => $this->lifeInsurance($entityId, $date),
            'life_insurance_registration' => $this->lifeRegistration($entityId, $date),
            'sctr' => $this->sctr($entityId, $date),
            'disability_quota' => $this->disabilityQuota($entityId, $rule, $date),
            default => null,
        };
        $evaluated ??= ['status' => null, 'explanation' => '', 'data' => [], 'missing' => []];
        // Sin datos del sistema (o con datos que no bastan), la evidencia cargada decide (RN-CUM-10).
        if ($evaluated['status'] === null) {
            $evaluated = $this->byEvidence($entityId, $code, null, $date, $evaluated);
        }

        return [$base + ['status' => (string) $evaluated['status'], 'explanation' => (string) $evaluated['explanation'],
            'data' => $data + $evaluated['data'], 'missing' => $evaluated['missing']]];
    }

    /**
     * Aplicabilidad por umbral de trabajadores (RN-CUM-01).
     *
     * @param  array<string, mixed>  $rule
     * @return array{0: bool|null, 1: string, 2: array<string, mixed>, 3: list<string>}
     */
    private function applicability(string $entityId, array $rule, string $date, int $headcount): array
    {
        $param = $rule['threshold_parameter'] ?? null;
        if (! is_string($param) || $param === '' || ($rule['evaluator'] ?? null) === 'sst_committee' || ($rule['evaluator'] ?? null) === 'disability_quota') {
            return [true, (string) trans('compliance.explain.always_applies'), ['headcount' => $headcount], []];
        }
        $threshold = $this->legalNumber($param, $date);
        if ($threshold === null) {
            return [null, '', ['headcount' => $headcount], [(string) trans('compliance.missing.parameter', ['code' => $param])]];
        }
        $applies = $headcount >= $threshold;

        return [$applies, (string) trans($applies ? 'compliance.explain.threshold_reached' : 'compliance.explain.threshold_not_reached',
            ['count' => $headcount, 'threshold' => $threshold]), ['headcount' => $headcount, 'threshold' => $threshold, 'threshold_parameter' => $param], []];
    }

    /** @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>} */
    private function sstCommittee(string $entityId, string $date, int $headcount): array
    {
        $min = $this->legalNumber('sst_comite_minimo_trabajadores', $date);
        if ($min === null) {
            return ['status' => 'unknown', 'explanation' => (string) trans('compliance.explain.missing_data'), 'data' => ['headcount' => $headcount],
                'missing' => [(string) trans('compliance.missing.parameter', ['code' => 'sst_comite_minimo_trabajadores'])]];
        }
        $kind = $headcount >= $min ? 'committee' : 'supervisor';
        $body = DB::table('sst_committees')->where('legal_entity_id', $entityId)->whereNull('deleted_at')->where('status', 'active')
            ->where('kind', $kind === 'committee' ? '!=' : '=', 'supervisor')->where('term_start', '<=', $date)
            ->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $date))->orderByDesc('term_start')->first(['id', 'term_end']);
        $data = ['headcount' => $headcount, 'threshold' => $min, 'required_body' => $kind];
        if ($body === null) {
            return ['status' => null, 'explanation' => (string) trans('compliance.explain.sst_body_missing', ['body' => trans('compliance.body.'.$kind), 'count' => $headcount]),
                'data' => $data, 'missing' => [(string) trans('compliance.missing.sst_body', ['body' => trans('compliance.body.'.$kind)])]];
        }

        return $this->expiring((string) ($body->term_end ?? ''), $entityId, $date, 'compliance.explain.sst_body_ok', ['body' => trans('compliance.body.'.$kind)], $data);
    }

    /** @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>} */
    private function harassment(string $entityId, string $date): array
    {
        $body = DB::table('harassment_committees')->where('legal_entity_id', $entityId)->whereNull('deleted_at')->where('status', 'active')
            ->where('term_start', '<=', $date)->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $date))->orderByDesc('term_start')->first(['kind', 'term_end']);
        if ($body === null) {
            return ['status' => null, 'explanation' => (string) trans('compliance.explain.harassment_missing'), 'data' => [], 'missing' => [(string) trans('compliance.missing.harassment')]];
        }

        return $this->expiring((string) ($body->term_end ?? ''), $entityId, $date, 'compliance.explain.harassment_ok', ['body' => (string) trans('compliance.body.'.$body->kind)], ['body' => (string) $body->kind]);
    }

    /** @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>} */
    private function salaryPolicy(string $entityId, string $date): array
    {
        $policy = DB::table('salary_policies')->where('legal_entity_id', $entityId)->whereNull('deleted_at')->where('status', 'published')
            ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))->orderByDesc('valid_from')->first(['title', 'valid_to', 'version']);
        if ($policy === null) {
            return ['status' => null, 'explanation' => (string) trans('compliance.explain.salary_policy_missing'), 'data' => [], 'missing' => [(string) trans('compliance.missing.salary_policy')]];
        }

        return $this->expiring((string) ($policy->valid_to ?? ''), $entityId, $date, 'compliance.explain.salary_policy_ok', ['title' => (string) $policy->title, 'version' => (int) $policy->version], ['policy' => (string) $policy->title]);
    }

    /**
     * CUM-4 · RN-CUM-06 · Todo trabajador activo debe figurar en la póliza Vida Ley desde su primer día.
     *
     * @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    public function lifeInsurance(string $entityId, string $date): array
    {
        $uncovered = $this->uncovered($entityId, ['life'], $date, false);
        $policies = $this->activePolicies($entityId, ['life'], $date);
        $data = ['uncovered' => count($uncovered), 'policies' => count($policies)];
        if ($policies === []) {
            return ['status' => 'non_compliant', 'explanation' => (string) trans('compliance.explain.life_no_policy'), 'data' => $data, 'missing' => []];
        }
        if ($uncovered !== []) {
            return ['status' => 'non_compliant', 'explanation' => trans_choice('compliance.explain.life_uncovered', count($uncovered), ['count' => count($uncovered)]), 'data' => $data, 'missing' => []];
        }

        return $this->expiring((string) (collect($policies)->min('ends_on') ?? ''), $entityId, $date, 'compliance.explain.life_ok', ['count' => $this->headcount($entityId, $date)], $data);
    }

    /**
     * CUM-4 · RN-CUM-07 · La póliza Vida Ley se registra ante la autoridad dentro del plazo (parámetro con vigencia).
     *
     * @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    private function lifeRegistration(string $entityId, string $date): array
    {
        $days = $this->legalNumber('vida_ley_registro_poliza_dias', $date);
        if ($days === null) {
            return ['status' => 'unknown', 'explanation' => (string) trans('compliance.explain.missing_data'), 'data' => [],
                'missing' => [(string) trans('compliance.missing.parameter', ['code' => 'vida_ley_registro_poliza_dias'])]];
        }
        $pending = [];
        $late = [];
        foreach ($this->activePolicies($entityId, ['life'], $date) as $p) {
            if ($p['registered_with_authority_on'] !== null) {
                continue;
            }
            $due = CarbonImmutable::parse($p['starts_on'])->addDays($days)->toDateString();
            $due < $date ? $late[] = $p['policy_number'] : $pending[] = ['policy' => $p['policy_number'], 'due_on' => $due];
        }
        $data = ['days' => $days, 'pending' => $pending, 'late' => $late];
        if ($late !== []) {
            return ['status' => 'non_compliant', 'explanation' => (string) trans('compliance.explain.life_registration_late', ['policies' => implode(', ', $late), 'days' => $days]), 'data' => $data, 'missing' => []];
        }
        if ($pending !== []) {
            return ['status' => 'at_risk', 'explanation' => (string) trans('compliance.explain.life_registration_pending', ['policy' => $pending[0]['policy'], 'due_on' => $pending[0]['due_on']]), 'data' => $data, 'missing' => []];
        }

        return ['status' => 'compliant', 'explanation' => (string) trans('compliance.explain.life_registration_ok'), 'data' => $data, 'missing' => []];
    }

    /**
     * CUM-4 · SCTR de salud y de pensión para los trabajadores de puestos o sedes de riesgo.
     *
     * @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    public function sctr(string $entityId, string $date): array
    {
        $atRisk = count($this->riskEmployments($entityId, $date));
        if ($atRisk === 0) {
            return ['status' => 'not_applicable', 'explanation' => (string) trans('compliance.explain.sctr_no_risk'), 'data' => ['at_risk' => 0], 'missing' => []];
        }
        $health = count($this->uncovered($entityId, ['risk_health'], $date, true));
        $pension = count($this->uncovered($entityId, ['risk_pension'], $date, true));
        $data = ['at_risk' => $atRisk, 'without_health' => $health, 'without_pension' => $pension];
        if ($health > 0 || $pension > 0) {
            return ['status' => 'non_compliant', 'explanation' => (string) trans('compliance.explain.sctr_uncovered', ['health' => $health, 'pension' => $pension, 'count' => $atRisk]), 'data' => $data, 'missing' => []];
        }

        return ['status' => 'compliant', 'explanation' => (string) trans('compliance.explain.sctr_ok', ['count' => $atRisk]), 'data' => $data, 'missing' => []];
    }

    /**
     * CUM-5 · RN-CUM-04 · Cuota de discapacidad sobre el promedio anual de trabajadores; solo cuenta a las personas con
     * la condición registrada con consentimiento y el resultado es agregado (nunca nombres).
     *
     * @param  array<string, mixed>  $rule
     * @return array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    private function disabilityQuota(string $entityId, array $rule, string $date): array
    {
        $average = $this->averageHeadcount($entityId, $date);
        $threshold = $this->legalNumber('discapacidad_cuota_minimo_trabajadores', $date);
        $rate = $this->legalNumber('discapacidad_cuota_pct', $date);
        $missing = [];
        foreach (['discapacidad_cuota_minimo_trabajadores' => $threshold, 'discapacidad_cuota_pct' => $rate] as $code => $value) {
            if ($value === null) {
                $missing[] = (string) trans('compliance.missing.parameter', ['code' => $code]);
            }
        }
        $registered = $this->disabilityCount($entityId, $date);
        $data = ['average_headcount' => $average, 'registered_with_consent' => $registered];
        $this->indicator($entityId, null, 'disability_quota', $date, (string) $registered, $threshold === null ? null : (string) $threshold, $data);
        if ($missing !== []) {
            return ['status' => 'unknown', 'explanation' => (string) trans('compliance.explain.missing_data'), 'data' => $data, 'missing' => $missing];
        }
        if ($average < $threshold) {
            return ['status' => 'not_applicable', 'explanation' => (string) trans('compliance.explain.threshold_not_reached', ['count' => $average, 'threshold' => $threshold]), 'data' => $data, 'missing' => []];
        }
        $required = (int) ceil($average * $rate / 100);
        $data['required'] = $required;
        if ($registered >= $required) {
            return ['status' => 'compliant', 'explanation' => (string) trans('compliance.explain.quota_ok', ['registered' => $registered, 'required' => $required, 'average' => $average]), 'data' => $data, 'missing' => []];
        }

        // Sin la cuota cubierta, la evidencia de convocatorias y ajustes razonables puede sustentarla.
        $evidence = $this->byEvidence($entityId, 'disability_quota', null, $date, ['status' => null, 'explanation' => '', 'data' => [], 'missing' => []]);
        if ($evidence['status'] === 'compliant' || $evidence['status'] === 'at_risk') {
            return ['status' => $evidence['status'], 'explanation' => (string) trans('compliance.explain.quota_with_evidence', ['registered' => $registered, 'required' => $required]), 'data' => $data, 'missing' => []];
        }

        return ['status' => 'non_compliant', 'explanation' => (string) trans('compliance.explain.quota_short', ['registered' => $registered, 'required' => $required, 'average' => $average]), 'data' => $data, 'missing' => []];
    }

    /**
     * CUM-5 · RN-CUM-05 · Lactario por centro de trabajo: cuenta las mujeres en edad fértil de cada sede y, si alcanza
     * el umbral, pide evidencia de su implementación.
     *
     * @param  array<string, mixed>  $rule
     * @return list<array{key: string, site_id: string|null, name_suffix: string|null, applies: bool|null, applicability: string, status: string, explanation: string, data: array<string, mixed>, missing: list<string>}>
     */
    private function lactation(string $entityId, array $rule, string $date): array
    {
        $threshold = $this->legalNumber('lactario_minimo_mujeres_edad_fertil', $date);
        $min = $this->legalNumber('lactario_edad_fertil_min_anios', $date);
        $max = $this->legalNumber('lactario_edad_fertil_max_anios', $date);
        $missing = [];
        foreach (['lactario_minimo_mujeres_edad_fertil' => $threshold, 'lactario_edad_fertil_min_anios' => $min, 'lactario_edad_fertil_max_anios' => $max] as $code => $value) {
            if ($value === null) {
                $missing[] = (string) trans('compliance.missing.parameter', ['code' => $code]);
            }
        }
        $out = [];
        foreach (DB::table('sites')->where('legal_entity_id', $entityId)->whereNull('deleted_at')->where('status', 'active')->orderBy('name')->get(['id', 'name']) as $site) {
            $women = ($min === null || $max === null) ? null : $this->fertileWomen((string) $site->id, $date, $min, $max);
            $data = ['site' => (string) $site->name, 'women_fertile_age' => $women, 'threshold' => $threshold];
            $this->indicator($entityId, (string) $site->id, 'fertile_age_women', $date, $women === null ? null : (string) $women, $threshold === null ? null : (string) $threshold, $data);
            $base = ['key' => 'lactation_room:'.$site->id, 'site_id' => (string) $site->id, 'name_suffix' => (string) $site->name];
            if ($missing !== []) {
                $out[] = $base + ['applies' => null, 'applicability' => '', 'status' => 'unknown', 'explanation' => (string) trans('compliance.explain.missing_data'), 'data' => $data, 'missing' => $missing];

                continue;
            }
            if ($women < $threshold) {
                $text = (string) trans('compliance.explain.lactation_not_required', ['count' => $women, 'threshold' => $threshold, 'site' => $site->name]);
                $out[] = $base + ['applies' => false, 'applicability' => $text, 'status' => 'not_applicable', 'explanation' => $text, 'data' => $data, 'missing' => []];

                continue;
            }
            $applicability = (string) trans('compliance.explain.lactation_required', ['count' => $women, 'threshold' => $threshold, 'site' => $site->name]);
            $ev = $this->byEvidence($entityId, 'lactation_room', (string) $site->id, $date, ['status' => null, 'explanation' => $applicability, 'data' => [], 'missing' => []]);
            $out[] = $base + ['applies' => true, 'applicability' => $applicability, 'status' => (string) $ev['status'], 'explanation' => $applicability.' '.$ev['explanation'], 'data' => $data, 'missing' => $ev['missing']];
        }

        return $out;
    }

    /**
     * Estado según la evidencia cargada y su vigencia (RN-CUM-10): vigente → cumple; por vencer → en riesgo; solo
     * vencida → incumple; ninguna → sin datos con lo que falta.
     *
     * @param  array{status: string|null, explanation: string, data: array<string, mixed>, missing: list<string>}  $fallback
     * @return array{status: string, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    private function byEvidence(string $entityId, string $code, ?string $siteId, string $date, array $fallback): array
    {
        $key = $siteId === null ? $code : $code.':'.$siteId;
        $obligation = DB::table('compliance_obligations')->where('legal_entity_id', $entityId)->where('obligation_key', $key)->whereNull('deleted_at')->value('id');
        $evidences = $obligation === null ? collect() : DB::table('compliance_evidences')->where('compliance_obligation_id', $obligation)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date))->get(['valid_until']);
        $missing = $fallback['missing'];
        if ($evidences->isEmpty()) {
            $missing[] = (string) trans('compliance.missing.evidence');

            return ['status' => 'unknown', 'explanation' => trim($fallback['explanation'].' '.trans('compliance.explain.no_evidence')), 'data' => $fallback['data'], 'missing' => array_values(array_unique($missing))];
        }
        $open = $evidences->first(fn (\stdClass $e): bool => $e->valid_until === null);
        $latest = $evidences->max('valid_until');
        if ($open === null && (string) $latest < $date) {
            return ['status' => 'non_compliant', 'explanation' => (string) trans('compliance.explain.evidence_expired', ['date' => $latest]), 'data' => $fallback['data'], 'missing' => []];
        }
        if ($open !== null) {
            return ['status' => 'compliant', 'explanation' => (string) trans('compliance.explain.evidence_valid'), 'data' => $fallback['data'], 'missing' => []];
        }

        return $this->expiring((string) $latest, $entityId, $date, 'compliance.explain.evidence_valid_until', ['date' => $latest], $fallback['data']);
    }

    /**
     * Vigente hasta una fecha: en riesgo si vence dentro del aviso (parámetro cumplimiento.aviso_vencimiento_dias).
     *
     * @param  array<string, mixed>  $replace
     * @param  array<string, mixed>  $data
     * @return array{status: string, explanation: string, data: array<string, mixed>, missing: list<string>}
     */
    private function expiring(string $until, string $entityId, string $date, string $key, array $replace, array $data): array
    {
        $notice = (int) ($this->parameters->value('cumplimiento.aviso_vencimiento_dias', $entityId) ?? 15);
        if ($until !== '' && $until <= CarbonImmutable::parse($date)->addDays($notice)->toDateString()) {
            return ['status' => 'at_risk', 'explanation' => (string) trans($key, $replace).' '.trans('compliance.explain.expires_on', ['date' => $until]), 'data' => $data + ['valid_until' => $until], 'missing' => []];
        }

        return ['status' => 'compliant', 'explanation' => (string) trans($key, $replace), 'data' => $data + ($until !== '' ? ['valid_until' => $until] : []), 'missing' => []];
    }

    /**
     * @param  array{key: string, site_id: string|null, name_suffix: string|null, applies: bool|null, applicability: string, status: string, explanation: string, data: array<string, mixed>, missing: list<string>}  $r
     */
    private function store(string $entityId, \stdClass $tpl, array $r, string $date): bool
    {
        $tenant = TenancyScope::requireTenant();
        $current = DB::table('compliance_obligations')->where('legal_entity_id', $entityId)->where('obligation_key', $r['key'])->whereNull('deleted_at')->first(['id', 'status']);
        $name = (string) $tpl->name.($r['name_suffix'] !== null ? ' · '.$r['name_suffix'] : '');
        $values = ['template_code' => (string) $tpl->code, 'site_id' => $r['site_id'], 'name' => $name, 'applies' => $r['applies'],
            'applicability_explanation' => $r['applicability'] !== '' ? $r['applicability'] : null, 'status_explanation' => $r['explanation'],
            'evaluation_data' => json_encode($r['data'], JSON_UNESCAPED_UNICODE), 'missing_data' => json_encode($r['missing'], JSON_UNESCAPED_UNICODE),
            'last_checked_at' => now()];

        return DB::transaction(function () use ($current, $values, $r, $entityId, $tenant, $date): bool {
            if ($current === null) {
                $id = (string) DB::table('compliance_obligations')->insertGetId($values + ['tenant_id' => $tenant, 'legal_entity_id' => $entityId,
                    'obligation_key' => $r['key'], 'status' => $r['status'], 'status_changed_at' => now()]);
                $previous = null;
            } else {
                $id = (string) $current->id;
                $previous = (string) $current->status;
                if ($previous !== $r['status']) {
                    $values += ['status' => $r['status'], 'status_changed_at' => now()];
                }
                DB::table('compliance_obligations')->where('id', $id)->update($values);
                if ($previous === $r['status']) {
                    return false;
                }
            }
            $this->ledger->append('obligation:'.$id, 'obligation.status_changed', 'compliance_obligation', $id,
                ['obligation_key' => $r['key'], 'from' => $previous, 'to' => $r['status'], 'explanation' => $r['explanation'], 'data' => $r['data'], 'as_of' => $date]);
            $this->outbox->record(DomainEventTypes::COMPLIANCE_STATUS_CHANGED, 'compliance_obligation', $id,
                ['obligation_id' => $id, 'legal_entity_id' => $entityId, 'obligation_key' => $r['key'], 'from_status' => $previous, 'to_status' => $r['status']]);
            if ($r['status'] === 'non_compliant') {
                $this->outbox->record(DomainEventTypes::COMPLIANCE_OBLIGATION_OVERDUE, 'compliance_obligation', $id,
                    ['obligation_id' => $id, 'legal_entity_id' => $entityId, 'obligation_key' => $r['key']]);
            }

            return true;
        });
    }

    // ---------------------------------------------------------------- indicadores

    /** Trabajadores con relación vigente a la fecha. */
    public function headcount(string $entityId, string $date): int
    {
        return (int) $this->activeAt($entityId, $date)->count();
    }

    /** Promedio de los cierres de mes de los últimos doce meses (RN-CUM-04). */
    public function averageHeadcount(string $entityId, string $date): int
    {
        $sum = 0;
        $end = CarbonImmutable::parse($date);
        for ($i = 0; $i < 12; $i++) {
            $sum += $this->headcount($entityId, $end->subMonthsNoOverflow($i)->endOfMonth()->min($end)->toDateString());
        }

        return (int) round($sum / 12);
    }

    private function activeAt(string $entityId, string $date): Builder
    {
        return DB::table('employments as e')->where('e.legal_entity_id', $entityId)->whereNull('e.deleted_at')
            ->whereIn('e.status', ['active', 'suspended', 'terminating', 'terminated'])->where('e.hire_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $date));
    }

    /**
     * Trabajadores activos sin cobertura en una póliza vigente del tipo indicado (solo los de riesgo si $riskOnly).
     *
     * @param  list<string>  $kinds
     * @return list<array{employment_id: string, employee_code: string, person_name: string, hire_date: string}>
     */
    public function uncovered(string $entityId, array $kinds, string $date, bool $riskOnly): array
    {
        $q = $this->activeAt($entityId, $date)->join('people as p', 'p.id', '=', 'e.person_id')
            ->whereNotExists(fn ($s) => $s->from('insurance_policy_members as m')->join('insurance_policies as ip', 'ip.id', '=', 'm.insurance_policy_id')
                ->whereColumn('m.employment_id', 'e.id')->whereIn('ip.kind', $kinds)->whereNull('ip.deleted_at')->where('ip.status', 'active')
                ->where('m.covered_from', '<=', $date)->where(fn ($w) => $w->whereNull('m.covered_to')->orWhere('m.covered_to', '>=', $date)));
        if ($riskOnly) {
            $q->whereIn('e.id', $this->riskEmployments($entityId, $date) ?: ['00000000-0000-0000-0000-000000000000']);
        }

        return array_values($q->orderBy('p.paternal_surname')->get(['e.id', 'e.employee_code', 'e.hire_date', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname'])
            ->map(fn (\stdClass $r): array => ['employment_id' => (string) $r->id, 'employee_code' => (string) $r->employee_code,
                'person_name' => trim($r->first_names.' '.$r->paternal_surname.' '.($r->maternal_surname ?? '')), 'hire_date' => substr((string) $r->hire_date, 0, 10)])->all());
    }

    /**
     * Relaciones vigentes en un puesto o una sede de riesgo (asignación vigente).
     *
     * @return list<string>
     */
    public function riskEmployments(string $entityId, string $date): array
    {
        return array_values($this->activeAt($entityId, $date)->join('employment_assignments as a', 'a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')
            ->where('a.valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')->leftJoin('sites as s', 's.id', '=', 'a.site_id')
            ->where(fn ($q) => $q->where('jp.is_risk_job', true)->orWhere('s.is_risk_site', true))
            ->distinct()->pluck('e.id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * @param  list<string>  $kinds
     * @return list<array{id: string, policy_number: string, starts_on: string, ends_on: string|null, registered_with_authority_on: string|null}>
     */
    private function activePolicies(string $entityId, array $kinds, string $date): array
    {
        return array_values(DB::table('insurance_policies')->where('legal_entity_id', $entityId)->whereIn('kind', $kinds)->whereNull('deleted_at')->where('status', 'active')
            ->where('starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->get()
            ->map(fn (\stdClass $p): array => ['id' => (string) $p->id, 'policy_number' => (string) $p->policy_number, 'starts_on' => substr((string) $p->starts_on, 0, 10),
                'ends_on' => $p->ends_on === null ? null : substr((string) $p->ends_on, 0, 10),
                'registered_with_authority_on' => $p->registered_with_authority_on === null ? null : (string) $p->registered_with_authority_on])->all());
    }

    /** Personas con la condición de discapacidad registrada con consentimiento (solo el conteo). */
    private function disabilityCount(string $entityId, string $date): int
    {
        return (int) $this->activeAt($entityId, $date)->join('person_sensitive_data as d', 'd.person_id', '=', 'e.person_id')
            ->whereNotNull('d.disability_enc')->whereNotNull('d.consent_id')
            ->whereExists(fn ($q) => $q->from('consents as c')->whereColumn('c.id', 'd.consent_id')->where('c.status', 'granted'))
            ->distinct()->count('e.person_id');
    }

    private function fertileWomen(string $siteId, string $date, int $min, int $max): int
    {
        $d = CarbonImmutable::parse($date);

        return (int) DB::table('employments as e')->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating'])
            ->where('e.hire_date', '<=', $date)->where(fn ($q) => $q->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $date))
            ->join('employment_assignments as a', 'a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')->where('a.site_id', $siteId)
            ->where('a.valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->join('people as p', 'p.id', '=', 'e.person_id')->where('p.sex', 'female')->whereNotNull('p.birth_date')
            ->where('p.birth_date', '<=', $d->subYears($min)->toDateString())->where('p.birth_date', '>', $d->subYears($max + 1)->toDateString())
            ->distinct()->count('e.person_id');
    }

    /**
     * Guarda el indicador del periodo (compliance_indicators) con su explicación; uno por empresa, sede, código y mes.
     *
     * @param  array<string, mixed>  $data
     */
    private function indicator(string $entityId, ?string $siteId, string $code, string $date, ?string $value, ?string $threshold, array $data): void
    {
        if ($value === null) {
            return;
        }
        $period = substr($date, 0, 7);
        $row = ['value' => $value, 'threshold' => $threshold, 'explanation' => json_encode($data, JSON_UNESCAPED_UNICODE), 'computed_at' => now()];
        // El indicador del mes se recalcula en su misma fila (un cálculo, no un dato laboral).
        $updated = DB::table('compliance_indicators')->where('legal_entity_id', $entityId)->where('indicator_code', $code)->where('period_code', $period)
            ->where(fn ($q) => $siteId === null ? $q->whereNull('site_id') : $q->where('site_id', $siteId))->update($row);
        if ($updated === 0) {
            DB::table('compliance_indicators')->insert($row + ['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entityId, 'site_id' => $siteId,
                'indicator_code' => $code, 'period_code' => $period]);
        }
    }

    private function legalNumber(string $code, string $date): ?int
    {
        $row = $this->legal->at(CountryPackData::tenantCountry(), $code, $date);
        $value = $row['value'] ?? null;

        return is_numeric($value) ? (int) round((float) $value) : null;
    }
}
