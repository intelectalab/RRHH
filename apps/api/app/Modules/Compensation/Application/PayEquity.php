<?php

namespace App\Modules\Compensation\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Money\CurrencyConverter;
use App\Shared\Money\Money;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COM-7 · COM-8 · Igualdad salarial (Ley 30709, DS 002-2018-TR; docs/14 §14).
 *
 * - Cuadro de categorías y funciones: se arma del catálogo de puestos; un puesto activo sin categoría es un
 *   incumplimiento visible (RN-COM-07).
 * - Política salarial versionada por razón social; al publicarse se comunica a todos los activos, y al ingreso,
 *   cambio de puesto o de remuneración se genera la comunicación (RN-COM-08). El acuse es una firma electrónica
 *   simple: nombre escrito, fecha, IP, navegador y huella SHA-256 del texto firmado.
 * - Reporte de brecha por categoría y sexo a una fecha de corte, con criterios objetivos (antigüedad, desempeño);
 *   un grupo con menos personas que compensaciones.tamano_minimo_grupo no muestra montos y se agrega con los demás
 *   pequeños (RN-COM-10); la brecha sobre compensaciones.umbral_brecha_pct exige justificación o plan (RN-COM-09).
 */
final class PayEquity
{
    public function __construct(
        private readonly BandResolver $bands,
        private readonly CurrencyConverter $fx,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    // ------------------------------------------------------------------ COM-7 · Cuadro de categorías

    /**
     * @return array<string, mixed>
     */
    public function categoryChart(): array
    {
        $profiles = DB::table('job_profiles')->whereNull('deleted_at')->where('status', 'active')->orderBy('name')
            ->get(['id', 'code', 'name', 'job_category_id', 'functions', 'requirements']);
        $categories = DB::table('job_categories')->whereNull('deleted_at')->where('status', 'active')->orderByRaw('rank NULLS LAST')->orderBy('name')
            ->get(['id', 'code', 'name', 'description', 'functions', 'responsibility_level', 'requirements', 'rank']);
        $byCategory = $profiles->groupBy('job_category_id');
        $rows = [];
        foreach ($categories as $c) {
            $rows[] = [
                'id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'description' => $c->description, 'functions' => $c->functions,
                'responsibility_level' => $c->responsibility_level, 'requirements' => $c->requirements, 'rank' => $c->rank,
                'job_profiles' => array_values(($byCategory->get($c->id) ?? collect())->map(fn ($p): array => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])->all()),
                'complete' => trim((string) $c->functions) !== '' && trim((string) $c->responsibility_level) !== '' && trim((string) $c->requirements) !== '',
            ];
        }
        $missing = array_values($profiles->whereNull('job_category_id')->map(fn ($p): array => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])->all());

        return [
            'categories' => $rows,
            'profiles_without_category' => $missing,
            'issues' => array_merge(
                array_map(fn (array $p): array => ['code' => 'profile_without_category', 'job_profile_id' => $p['id'], 'message' => (string) trans('compensation.equity.profile_without_category', ['name' => $p['name']])], $missing),
                array_map(fn (array $c): array => ['code' => 'category_incomplete', 'job_category_id' => $c['id'], 'message' => (string) trans('compensation.equity.category_incomplete', ['name' => $c['name']])], array_values(array_filter($rows, fn (array $c): bool => ! $c['complete']))),
            ),
            'compliant' => $missing === [],
        ];
    }

    // ------------------------------------------------------------------ COM-7 · Política salarial

    public function findPolicy(string $id): \stdClass
    {
        $p = DB::table('salary_policies')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.equity.policy_not_found'));
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createPolicy(array $input): \stdClass
    {
        if (! DB::table('legal_entities')->where('id', $input['legal_entity_id'])->exists()) {
            throw ValidationException::withMessages(['legal_entity_id' => [(string) trans('compensation.invalid_reference')]]);
        }
        $version = (int) DB::table('salary_policies')->where('legal_entity_id', $input['legal_entity_id'])->max('version') + 1;
        $id = (string) DB::table('salary_policies')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $input['legal_entity_id'], 'title' => (string) $input['title'],
            'criteria' => $input['criteria'] ?? null, 'document_id' => $input['document_id'] ?? null, 'valid_from' => (string) $input['valid_from'],
            'status' => 'draft', 'version' => $version,
        ]);
        $this->audit->record('salary_policy.created', 'salary_policy', $id, null, ['title' => $input['title'], 'version' => $version]);

        return $this->findPolicy($id);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updatePolicy(\stdClass $policy, array $input): \stdClass
    {
        if ($policy->status !== 'draft') {
            throw new AyniException('invalid_transition', 409, (string) trans('compensation.equity.policy_not_draft'), [], ['status' => $policy->status]);
        }
        $set = array_intersect_key($input, array_flip(['title', 'criteria', 'document_id', 'valid_from']));
        if ($set !== []) {
            DB::table('salary_policies')->where('id', $policy->id)->update($set + ['updated_at' => now()]);
            $this->audit->record('salary_policy.updated', 'salary_policy', (string) $policy->id, array_intersect_key((array) $policy, $set), $set);
        }

        return $this->findPolicy((string) $policy->id);
    }

    /**
     * Publica la política: la anterior publicada queda archivada (su vigencia cierra el día previo) y se comunica a
     * todos los colaboradores activos de la razón social para su acuse.
     */
    public function publish(\stdClass $policy, string $userId): \stdClass
    {
        return DB::transaction(function () use ($policy, $userId): \stdClass {
            $policy = DB::table('salary_policies')->where('id', $policy->id)->lockForUpdate()->first() ?? $policy;
            if ($policy->status !== 'draft') {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.equity.policy_not_draft'), [], ['status' => $policy->status]);
            }
            if (trim((string) $policy->criteria) === '' && $policy->document_id === null) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.equity.policy_empty'), [], ['rule' => 'policy_without_content']);
            }
            $from = substr((string) $policy->valid_from, 0, 10);
            foreach (DB::table('salary_policies')->where('legal_entity_id', $policy->legal_entity_id)->where('status', 'published')->where('id', '<>', $policy->id)->get() as $old) {
                $oldFrom = substr((string) $old->valid_from, 0, 10);
                $end = CarbonImmutable::parse($from)->subDay()->toDateString();
                DB::table('salary_policies')->where('id', $old->id)->update([
                    'status' => 'archived', 'valid_to' => $end < $oldFrom ? $oldFrom : $end, 'updated_at' => now(),
                ]);
            }
            DB::table('salary_policies')->where('id', $policy->id)->update(['status' => 'published', 'published_at' => now(), 'published_by_user_id' => $userId, 'updated_at' => now()]);
            $count = 0;
            foreach (DB::table('employments')->where('legal_entity_id', $policy->legal_entity_id)->whereIn('status', ['active', 'suspended', 'terminating'])->whereNull('deleted_at')->pluck('id') as $employmentId) {
                $this->communicate((string) $policy->id, (string) $employmentId, 'policy_update', null);
                $count++;
            }
            $this->audit->record('salary_policy.published', 'salary_policy', (string) $policy->id, ['status' => 'draft'], ['status' => 'published', 'communicated' => $count]);
            $this->outbox->record(DomainEventTypes::PAY_EQUITY_POLICY_PUBLISHED, 'salary_policy', (string) $policy->id, [
                'salary_policy_id' => (string) $policy->id, 'legal_entity_id' => (string) $policy->legal_entity_id, 'version' => (int) $policy->version, 'communicated' => $count,
            ]);

            return $this->findPolicy((string) $policy->id);
        });
    }

    /** Política publicada vigente de la razón social a la fecha. */
    public function currentPolicy(string $legalEntityId, string $date): ?\stdClass
    {
        $q = DB::table('salary_policies')->where('legal_entity_id', $legalEntityId)->where('status', 'published')->whereNull('deleted_at');
        EffectiveDated::applyAsOf($q, $date);

        /** @var \stdClass|null */
        return $q->orderByDesc('version')->first();
    }

    /**
     * RN-COM-08 · Genera la comunicación de la política (idempotente por evento de origen).
     */
    public function communicate(string $policyId, string $employmentId, string $trigger, ?string $sourceEventId): ?string
    {
        if ($sourceEventId !== null && DB::table('salary_policy_communications')->where('source_event_id', $sourceEventId)->exists()) {
            return null;
        }

        return (string) DB::table('salary_policy_communications')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'salary_policy_id' => $policyId, 'employment_id' => $employmentId,
            'trigger_kind' => $trigger, 'communicated_at' => now(), 'channel' => 'portal', 'source_event_id' => $sourceEventId,
        ]);
    }

    /**
     * Acuse con firma electrónica simple (nombre escrito) y evidencia. Una comunicación acusada no cambia.
     *
     * @param  list<string>  $ownEmployments
     */
    public function acknowledge(string $communicationId, array $ownEmployments, string $fullName, ?string $ip, ?string $userAgent): \stdClass
    {
        return DB::transaction(function () use ($communicationId, $ownEmployments, $fullName, $ip, $userAgent): \stdClass {
            $c = DB::table('salary_policy_communications')->where('id', $communicationId)->whereIn('employment_id', $ownEmployments)->lockForUpdate()->first();
            if ($c === null) {
                throw new AyniException('not_found', 404, (string) trans('compensation.equity.communication_not_found'));
            }
            if ($c->acknowledged_at !== null) {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.equity.already_acknowledged'));
            }
            $policy = $this->findPolicy((string) $c->salary_policy_id);
            $at = now();
            $hash = hash('sha256', implode('|', [$policy->id, $policy->version, $policy->title, (string) $policy->criteria, (string) $policy->document_id, $c->employment_id, $fullName, $at->toIso8601String()]));
            DB::table('salary_policy_communications')->where('id', $c->id)->update([
                'acknowledged_at' => $at, 'acknowledged_by_name' => $fullName, 'acknowledgement_hash' => $hash,
                'acknowledged_ip' => $ip, 'acknowledged_user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500), 'channel' => 'signature',
            ]);
            $this->audit->record('salary_policy.acknowledged', 'salary_policy_communication', (string) $c->id, null, ['acknowledged_at' => $at->toIso8601String(), 'hash' => $hash]);
            $this->outbox->record(DomainEventTypes::PAY_EQUITY_COMMUNICATION_ACKNOWLEDGED, 'salary_policy_communication', (string) $c->id, [
                'communication_id' => (string) $c->id, 'employment_id' => (string) $c->employment_id,
            ]);

            return DB::table('salary_policy_communications')->where('id', $c->id)->first() ?? $c;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function presentPolicy(\stdClass $p): array
    {
        $comms = DB::table('salary_policy_communications')->where('salary_policy_id', $p->id)
            ->selectRaw('count(*) as total, count(acknowledged_at) as acknowledged')->first();

        return [
            'id' => $p->id, 'legal_entity_id' => $p->legal_entity_id, 'title' => $p->title, 'criteria' => $p->criteria, 'document_id' => $p->document_id,
            'version' => (int) $p->version, 'status' => $p->status, 'valid_from' => substr((string) $p->valid_from, 0, 10),
            'valid_to' => $p->valid_to === null ? null : substr((string) $p->valid_to, 0, 10), 'published_at' => $p->published_at,
            'communications' => ['total' => (int) ($comms->total ?? 0), 'acknowledged' => (int) ($comms->acknowledged ?? 0)],
            'created_at' => (string) $p->created_at, 'updated_at' => (string) $p->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentCommunication(\stdClass $c): array
    {
        return [
            'id' => $c->id, 'salary_policy_id' => $c->salary_policy_id, 'employment_id' => $c->employment_id, 'trigger_kind' => $c->trigger_kind,
            'communicated_at' => (string) $c->communicated_at, 'channel' => $c->channel, 'acknowledged_at' => $c->acknowledged_at,
            'acknowledged_by_name' => $c->acknowledged_by_name, 'acknowledgement_hash' => $c->acknowledgement_hash,
            'policy_title' => $c->policy_title ?? null, 'policy_version' => isset($c->policy_version) ? (int) $c->policy_version : null,
            'policy_criteria' => $c->policy_criteria ?? null, 'full_name' => $c->full_name ?? null,
        ];
    }

    // ------------------------------------------------------------------ COM-8 · Brecha salarial

    /**
     * Calcula la brecha por categoría y sexo a la fecha de corte (sin guardar).
     *
     * @return array<string, mixed>
     */
    public function compute(string $legalEntityId, string $date): array
    {
        $entity = DB::table('legal_entities')->where('id', $legalEntityId)->first(['id', 'currency']);
        if ($entity === null) {
            throw ValidationException::withMessages(['legal_entity_id' => [(string) trans('compensation.invalid_reference')]]);
        }
        $currency = (string) ($entity->currency ?? 'PEN');
        $min = max(1, (int) ($this->parameters->value('compensaciones.tamano_minimo_grupo', $legalEntityId) ?? 3));
        $threshold = (string) ($this->parameters->value('compensaciones.umbral_brecha_pct', $legalEntityId) ?? '5');
        $q = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->join('employment_assignments as a', 'a.employment_id', '=', 'e.id')->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')
            ->where('e.legal_entity_id', $legalEntityId)->whereNull('e.deleted_at')->whereNull('a.deleted_at')
            ->where('e.hire_date', '<=', $date)->where(fn ($w) => $w->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $date))
            ->whereNotIn('e.status', ['cancelled', 'pending']);
        EffectiveDated::applyAsOf($q, $date, 'a.valid_from', 'a.valid_to');
        $groups = [];
        $excluded = ['without_category' => 0, 'without_sex' => 0, 'without_salary' => 0, 'not_comparable' => 0, 'no_exchange_rate' => 0];
        foreach ($q->get(['e.id', 'e.hire_date', 'p.sex', 'jp.job_category_id']) as $e) {
            if ($e->job_category_id === null) {
                $excluded['without_category']++;

                continue;
            }
            if (! in_array($e->sex, ['female', 'male'], true)) {
                $excluded['without_sex']++;

                continue;
            }
            $comp = $this->bands->compensationAt((string) $e->id, $date);
            if ($comp === null) {
                $excluded['without_salary']++;

                continue;
            }
            $monthly = $this->bands->monthlyEquivalent((string) $comp->base_salary, (string) $comp->salary_basis, $legalEntityId);
            if ($monthly === null) {
                $excluded['not_comparable']++;

                continue;
            }
            try {
                $amount = $this->fx->convert(new Money($monthly, (string) $comp->currency), $currency, $date)['converted']->amount;
            } catch (AyniException) {
                $excluded['no_exchange_rate']++;

                continue;
            }
            $score = DB::table('performance_cycle_participants')->where('employment_id', $e->id)->whereNotNull('results_published_at')
                ->where('results_published_at', '<=', CarbonImmutable::parse($date)->endOfDay())->orderByDesc('results_published_at')
                ->selectRaw('coalesce(calibrated_score, final_score) as score')->value('score');
            $groups[(string) $e->job_category_id][(string) $e->sex][] = [
                'amount' => $amount,
                'tenure_years' => (string) BigDecimal::of(CarbonImmutable::parse(substr((string) $e->hire_date, 0, 10))->diffInDays(CarbonImmutable::parse($date)))->dividedBy('365', 2, RoundingMode::HALF_UP),
                'score' => $score === null ? null : (string) $score,
            ];
        }
        $names = DB::table('job_categories')->whereIn('id', array_keys($groups))->pluck('name', 'id');
        $lines = [];
        $small = ['female' => [], 'male' => []];
        foreach ($groups as $category => $bySex) {
            $f = $bySex['female'] ?? [];
            $m = $bySex['male'] ?? [];
            $suppressed = count($f) < $min || count($m) < $min;
            if ($suppressed) {
                $small['female'] = array_merge($small['female'], $f);
                $small['male'] = array_merge($small['male'], $m);
            }
            $lines[] = $this->line($category, (string) ($names[$category] ?? ''), $f, $m, $currency, $suppressed, $threshold);
        }
        usort($lines, fn (array $a, array $b): int => strcmp($a['job_category_name'], $b['job_category_name']));
        $aggregated = null;
        if (count($small['female']) + count($small['male']) > 0) {
            $agg = $this->line(null, (string) trans('compensation.equity.aggregated_group'), $small['female'], $small['male'], $currency,
                count($small['female']) < $min || count($small['male']) < $min, $threshold);
            unset($agg['job_category_id']);
            $aggregated = $agg;
        }

        return [
            'legal_entity_id' => $legalEntityId,
            'reference_date' => $date,
            'currency' => $currency,
            'min_group_size' => $min,
            'threshold_pct' => $threshold,
            'lines' => $lines,
            'aggregated_line' => $aggregated,
            'excluded' => $excluded,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createReport(array $input, string $userId): \stdClass
    {
        $data = $this->compute((string) $input['legal_entity_id'], (string) $input['reference_date']);

        return DB::transaction(function () use ($data, $userId, $input): \stdClass {
            $id = (string) DB::table('pay_equity_reports')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $data['legal_entity_id'], 'reference_date' => $data['reference_date'],
                'status' => 'draft', 'generated_by_user_id' => $userId, 'min_group_size' => $data['min_group_size'], 'threshold_pct' => $data['threshold_pct'],
                'currency' => $data['currency'], 'aggregated_line' => $data['aggregated_line'] === null ? null : json_encode($data['aggregated_line']),
                'excluded' => json_encode($data['excluded']), 'notes' => $input['notes'] ?? null,
            ]);
            foreach ($data['lines'] as $l) {
                DB::table('pay_equity_report_lines')->insert([
                    'tenant_id' => TenancyScope::requireTenant(), 'pay_equity_report_id' => $id, 'job_category_id' => $l['job_category_id'],
                    'headcount_female' => $l['headcount_female'], 'headcount_male' => $l['headcount_male'],
                    'avg_salary_female' => $l['avg_salary_female']['amount'] ?? null, 'avg_salary_male' => $l['avg_salary_male']['amount'] ?? null,
                    'median_female' => $l['median_female']['amount'] ?? null, 'median_male' => $l['median_male']['amount'] ?? null,
                    'gap_pct' => $l['gap_pct'], 'currency' => $data['currency'], 'objective_criteria' => json_encode($l['objective_criteria']),
                    'is_suppressed' => $l['is_suppressed'], 'requires_justification' => $l['requires_justification'],
                ]);
            }
            $this->audit->record('pay_equity_report.generated', 'pay_equity_report', $id, null, ['reference_date' => $data['reference_date'], 'lines' => count($data['lines'])]);

            return $this->findReport($id);
        });
    }

    public function findReport(string $id): \stdClass
    {
        $r = DB::table('pay_equity_reports')->where('id', $id)->first();
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.equity.report_not_found'));
        }

        return $r;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function justify(string $lineId, array $input, string $userId): \stdClass
    {
        return DB::transaction(function () use ($lineId, $input, $userId): \stdClass {
            $line = DB::table('pay_equity_report_lines')->where('id', $lineId)->lockForUpdate()->first();
            if ($line === null) {
                throw new AyniException('not_found', 404, (string) trans('compensation.equity.report_not_found'));
            }
            $report = $this->findReport((string) $line->pay_equity_report_id);
            if ($report->status !== 'draft') {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.equity.report_final'), [], ['status' => $report->status]);
            }
            $set = array_intersect_key($input, array_flip(['justification', 'correction_plan', 'correction_due_on']));
            if (array_key_exists('objective_criteria', $input)) {
                $criteria = json_decode((string) ($line->objective_criteria ?? '{}'), true) ?: [];
                $criteria['justification_criteria'] = array_values((array) $input['objective_criteria']);
                $set['objective_criteria'] = json_encode($criteria);
            }
            $set += ['justified_by_user_id' => $userId, 'justified_at' => now()];
            DB::table('pay_equity_report_lines')->where('id', $lineId)->update($set);
            $this->audit->record('pay_equity_line.justified', 'pay_equity_report_line', $lineId,
                ['justification' => $line->justification, 'correction_plan' => $line->correction_plan], array_intersect_key($set, array_flip(['justification', 'correction_plan', 'correction_due_on'])));

            return DB::table('pay_equity_report_lines')->where('id', $lineId)->first() ?? $line;
        });
    }

    public function finalize(\stdClass $report, string $userId): \stdClass
    {
        return DB::transaction(function () use ($report, $userId): \stdClass {
            $report = DB::table('pay_equity_reports')->where('id', $report->id)->lockForUpdate()->first() ?? $report;
            if ($report->status !== 'draft') {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.equity.report_final'), [], ['status' => $report->status]);
            }
            $missing = DB::table('pay_equity_report_lines')->where('pay_equity_report_id', $report->id)->where('requires_justification', true)
                ->where(fn ($w) => $w->where(fn ($x) => $x->whereNull('justification')->orWhere('justification', ''))->where(fn ($x) => $x->whereNull('correction_plan')->orWhere('correction_plan', '')))->count();
            if ($missing > 0) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.equity.justification_required'), [], ['rule' => 'gap_over_threshold', 'lines' => $missing]);
            }
            DB::table('pay_equity_reports')->where('id', $report->id)->update(['status' => 'final', 'finalized_at' => now(), 'finalized_by_user_id' => $userId, 'updated_at' => now()]);
            $this->audit->record('pay_equity_report.finalized', 'pay_equity_report', (string) $report->id, ['status' => 'draft'], ['status' => 'final']);

            return $this->findReport((string) $report->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function presentReport(\stdClass $r, bool $withLines): array
    {
        $out = [
            'id' => $r->id, 'legal_entity_id' => $r->legal_entity_id, 'reference_date' => substr((string) $r->reference_date, 0, 10), 'status' => $r->status,
            'currency' => $r->currency, 'min_group_size' => $r->min_group_size, 'threshold_pct' => $r->threshold_pct === null ? null : (string) $r->threshold_pct,
            'excluded' => json_decode((string) ($r->excluded ?? '{}'), true), 'notes' => $r->notes, 'finalized_at' => $r->finalized_at,
            'created_at' => (string) $r->created_at,
        ];
        if (! $withLines) {
            return $out;
        }
        $names = DB::table('job_categories')->pluck('name', 'id');
        $prev = DB::table('pay_equity_reports')->where('legal_entity_id', $r->legal_entity_id)->where('reference_date', '<', $r->reference_date)->orderByDesc('reference_date')->first(['id', 'reference_date']);
        $prevGaps = $prev === null ? collect() : DB::table('pay_equity_report_lines')->where('pay_equity_report_id', $prev->id)->pluck('gap_pct', 'job_category_id');
        $money = fn ($v): ?array => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => (string) $r->currency];
        $out['lines'] = array_values(DB::table('pay_equity_report_lines')->where('pay_equity_report_id', $r->id)->get()->map(fn ($l): array => [
            'id' => $l->id, 'job_category_id' => $l->job_category_id, 'job_category_name' => $names[$l->job_category_id] ?? null,
            'headcount_female' => $l->headcount_female, 'headcount_male' => $l->headcount_male,
            'avg_salary_female' => $money($l->avg_salary_female), 'avg_salary_male' => $money($l->avg_salary_male),
            'median_female' => $money($l->median_female), 'median_male' => $money($l->median_male),
            'gap_pct' => $l->gap_pct === null ? null : (string) $l->gap_pct,
            'previous_gap_pct' => isset($prevGaps[$l->job_category_id]) ? (string) $prevGaps[$l->job_category_id] : null,
            'is_suppressed' => (bool) $l->is_suppressed, 'requires_justification' => (bool) $l->requires_justification,
            'objective_criteria' => json_decode((string) ($l->objective_criteria ?? '{}'), true),
            'justification' => $l->justification, 'correction_plan' => $l->correction_plan,
            'correction_due_on' => $l->correction_due_on === null ? null : substr((string) $l->correction_due_on, 0, 10), 'justified_at' => $l->justified_at,
        ])->sortBy('job_category_name')->all());
        $out['aggregated_line'] = $r->aggregated_line === null ? null : json_decode((string) $r->aggregated_line, true);
        $out['previous_report'] = $prev === null ? null : ['id' => $prev->id, 'reference_date' => substr((string) $prev->reference_date, 0, 10)];

        return $out;
    }

    /**
     * @param  list<array{amount: string, tenure_years: string, score: string|null}>  $f
     * @param  list<array{amount: string, tenure_years: string, score: string|null}>  $m
     * @return array<string, mixed>
     */
    private function line(?string $categoryId, string $name, array $f, array $m, string $currency, bool $suppressed, string $threshold): array
    {
        $avg = fn (array $rows, string $key): ?string => ($vals = array_values(array_filter(array_column($rows, $key), fn ($v) => $v !== null))) === [] ? null
            : (string) array_reduce($vals, fn (BigDecimal $c, string $v) => $c->plus($v), BigDecimal::zero())->dividedBy(count($vals), 2, RoundingMode::HALF_UP);
        $median = function (array $rows): ?string {
            $vals = array_column($rows, 'amount');
            if ($vals === []) {
                return null;
            }
            usort($vals, fn (string $a, string $b): int => BigDecimal::of($a)->compareTo($b));
            $n = count($vals);

            return $n % 2 === 1 ? (string) BigDecimal::of($vals[intdiv($n, 2)])->toScale(2) : (string) BigDecimal::of($vals[$n / 2 - 1])->plus($vals[$n / 2])->dividedBy(2, 2, RoundingMode::HALF_UP);
        };
        $af = $avg($f, 'amount');
        $am = $avg($m, 'amount');
        $gap = ($af === null || $am === null || BigDecimal::of($am)->isZero()) ? null
            : (string) BigDecimal::of($am)->minus($af)->multipliedBy(100)->dividedBy($am, 3, RoundingMode::HALF_UP);
        $money = fn (?string $v): ?array => $v === null || $suppressed ? null : ['amount' => $v, 'currency' => $currency];

        return [
            'job_category_id' => $categoryId,
            'job_category_name' => $name,
            'headcount_female' => count($f),
            'headcount_male' => count($m),
            'avg_salary_female' => $money($af),
            'avg_salary_male' => $money($am),
            'median_female' => $money($median($f)),
            'median_male' => $money($median($m)),
            'gap_pct' => $suppressed ? null : $gap,
            'is_suppressed' => $suppressed,
            'requires_justification' => ! $suppressed && $gap !== null && BigDecimal::of($gap)->abs()->isGreaterThan($threshold),
            'objective_criteria' => $suppressed ? [] : [
                'avg_tenure_years_female' => $avg($f, 'tenure_years'), 'avg_tenure_years_male' => $avg($m, 'tenure_years'),
                'avg_performance_female' => $avg($f, 'score'), 'avg_performance_male' => $avg($m, 'score'),
            ],
        ];
    }
}
