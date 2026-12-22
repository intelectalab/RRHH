<?php

namespace App\Modules\Benefits\Application;

use App\Modules\Benefits\Domain\BenefitStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * BNF-1 · Catálogo de beneficios por empresa (seguro, plan de salud, alimentación, movilidad, educación, descuentos,
 * bienestar y otros) con proveedor, costo para la empresa y para el trabajador, planes o niveles, vigencia, conceptos
 * de planilla (copago y aporte) y reglas de elegibilidad (BNF-2). Las ventanas de inscripción (RN-BNF-03) también se
 * administran aquí. Archivar no borra el historial.
 *
 * El costo para la empresa es sensible (benefits.benefits.cost.view): el controlador lo quita de la respuesta si no
 * se tiene el permiso y registra la lectura (reglas 6 y 7).
 */
final class BenefitCatalog
{
    public const CATEGORIES = ['insurance', 'health_plan', 'food', 'transport', 'education', 'discount', 'wellness', 'other'];

    private M $machine;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('benefits')->whereNull('deleted_at');
        $q->where('status', $filters['status'] ?? 'active');
        foreach (['category', 'legal_entity_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['q'])) {
            $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$filters['q'].'%')->orWhere('code', 'ilike', '%'.$filters['q'].'%'));
        }

        return array_values($q->orderBy('name')->get()->map(fn (\stdClass $b): array => $this->present($b))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $row = $this->validate($input, null);
        $plans = $this->plans($input['plans'] ?? []);
        $rules = $this->rules($input['rules'] ?? []);

        return DB::transaction(function () use ($row, $plans, $rules): array {
            if (DB::table('benefits')->whereNull('deleted_at')->where('code', $row['code'])->exists()) {
                throw BenefitsAccess::conflict('duplicate_code', (string) trans('benefits.catalog.duplicate_code'));
            }
            $id = (string) DB::table('benefits')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $row);
            $this->writePlans($id, $plans);
            $this->writeRules($id, $rules);
            $after = $this->present($this->find($id));
            $this->audit->record('benefit.created', 'benefit', $id, null, $this->auditable($after));

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $b = $this->find($id);
        $this->machine->getNextState((string) $b->status, M::UPDATE);
        $row = $this->validate($input, $b);
        $plans = array_key_exists('plans', $input) ? $this->plans($input['plans']) : null;
        $rules = array_key_exists('rules', $input) ? $this->rules($input['rules']) : null;

        return DB::transaction(function () use ($id, $row, $plans, $rules): array {
            $before = $this->present($this->find($id));
            if (isset($row['code']) && DB::table('benefits')->whereNull('deleted_at')->where('code', $row['code'])->where('id', '!=', $id)->exists()) {
                throw BenefitsAccess::conflict('duplicate_code', (string) trans('benefits.catalog.duplicate_code'));
            }
            DB::table('benefits')->where('id', $id)->update($row);
            if ($plans !== null) {
                $this->writePlans($id, $plans);
            }
            if ($rules !== null) {
                $this->writeRules($id, $rules);
            }
            $after = $this->present($this->find($id));
            $this->audit->record('benefit.updated', 'benefit', $id, $this->auditable($before), $this->auditable($after));

            return $after;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $reason): array
    {
        $b = $this->find($id);
        $to = $this->machine->getNextState((string) $b->status, $action);
        if ($action === M::ARCHIVE && ($reason === null || trim($reason) === '')) {
            throw BenefitsAccess::invalid('reason', (string) trans('benefits.catalog.reason_required'));
        }
        DB::table('benefits')->where('id', $id)->update(['status' => $to, 'archived_at' => $to === 'archived' ? now() : null,
            'archive_reason' => $to === 'archived' ? trim((string) $reason) : null]);
        $this->audit->record('benefit.'.($action === M::ARCHIVE ? 'archived' : 'restored'), 'benefit', $id, ['status' => $b->status], ['status' => $to, 'reason' => $reason]);

        return $this->present($this->find($id));
    }

    // ---- Ventanas de inscripción (RN-BNF-03)

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function windows(array $filters): array
    {
        $q = DB::table('benefit_enrollment_windows')->whereNull('deleted_at')->where('status', $filters['status'] ?? 'active');
        if (isset($filters['benefit_id'])) {
            $q->where('benefit_id', $filters['benefit_id']);
        }

        return array_values($q->orderByDesc('opens_on')->get()->map(fn (\stdClass $w): array => $this->presentWindow($w))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function showWindow(string $id): array
    {
        return $this->presentWindow($this->findWindow($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveWindow(?string $id, array $input): array
    {
        $current = $id === null ? null : $this->findWindow($id);
        if ($current !== null) {
            $this->machine->getNextState((string) $current->status, M::UPDATE);
        }
        $name = trim((string) ($input['name'] ?? $current->name ?? ''));
        $opens = $this->date($input['opens_on'] ?? $current->opens_on ?? null, 'opens_on', true);
        $closes = $this->date($input['closes_on'] ?? $current->closes_on ?? null, 'closes_on', true);
        if ($name === '') {
            throw BenefitsAccess::invalid('name', (string) trans('benefits.catalog.name_required'));
        }
        if ($closes < $opens) {
            throw BenefitsAccess::invalid('closes_on', (string) trans('benefits.windows.closes_before_opens'));
        }
        $benefit = $input['benefit_id'] ?? ($current->benefit_id ?? null);
        if ($benefit !== null && $benefit !== '') {
            $this->find((string) $benefit, 'benefit_id');
        }
        $entity = $this->ref('legal_entities', $input['legal_entity_id'] ?? ($current->legal_entity_id ?? null), 'legal_entity_id');
        $row = ['name' => $name, 'opens_on' => $opens, 'closes_on' => $closes, 'benefit_id' => $benefit === '' ? null : $benefit, 'legal_entity_id' => $entity];
        if ($id === null) {
            $id = (string) DB::table('benefit_enrollment_windows')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $row);
            $this->audit->record('benefit_window.created', 'benefit_enrollment_window', $id, null, $row);
        } else {
            DB::table('benefit_enrollment_windows')->where('id', $id)->update($row);
            $this->audit->record('benefit_window.updated', 'benefit_enrollment_window', $id, (array) $current, $row);
        }

        return $this->presentWindow($this->findWindow($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function archiveWindow(string $id): array
    {
        $w = $this->findWindow($id);
        $to = $this->machine->getNextState((string) $w->status, M::ARCHIVE);
        DB::table('benefit_enrollment_windows')->where('id', $id)->update(['status' => $to]);
        $this->audit->record('benefit_window.archived', 'benefit_enrollment_window', $id, ['status' => $w->status], ['status' => $to]);

        return $this->presentWindow($this->findWindow($id));
    }

    // ---- Presentación

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $b): array
    {
        $currency = $this->currency($b->currency);
        $concepts = DB::table('payroll_concepts')->whereIn('id', array_filter([$b->payroll_concept_id, $b->employer_payroll_concept_id]))->pluck('code', 'id');
        $plans = DB::table('benefit_plans')->where('benefit_id', $b->id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get();
        $rules = DB::table('benefit_eligibility_rules')->where('benefit_id', $b->id)->orderBy('created_at')->get();
        $enrolled = DB::table('benefit_enrollments')->where('benefit_id', $b->id)->where('status', 'active')->count();

        return [
            'id' => (string) $b->id, 'code' => (string) $b->code, 'name' => (string) $b->name, 'category' => (string) $b->category,
            'description' => $b->description, 'provider_name' => $b->provider_name,
            'legal_entity_id' => $b->legal_entity_id === null ? null : (string) $b->legal_entity_id,
            'legal_entity_name' => $b->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $b->legal_entity_id)->value('legal_name'),
            'is_legal' => (bool) $b->is_legal, 'is_remunerative' => (bool) $b->is_remunerative,
            'cost_employer' => $this->money($b->cost_employer, $currency), 'cost_employee' => $this->money($b->cost_employee, $currency),
            'payroll_concept_id' => $b->payroll_concept_id === null ? null : (string) $b->payroll_concept_id,
            'payroll_concept_code' => $b->payroll_concept_id === null ? null : ($concepts[$b->payroll_concept_id] ?? null),
            'employer_payroll_concept_id' => $b->employer_payroll_concept_id === null ? null : (string) $b->employer_payroll_concept_id,
            'employer_payroll_concept_code' => $b->employer_payroll_concept_id === null ? null : ($concepts[$b->employer_payroll_concept_id] ?? null),
            'requires_enrollment' => (bool) $b->requires_enrollment, 'requires_approval' => (bool) $b->requires_approval,
            'allows_dependents' => (bool) $b->allows_dependents, 'max_dependents' => $b->max_dependents === null ? null : (int) $b->max_dependents,
            'capacity' => $b->capacity === null ? null : (int) $b->capacity, 'show_value' => (bool) $b->show_value,
            'usage_instructions' => $b->usage_instructions,
            'starts_on' => $b->starts_on === null ? null : substr((string) $b->starts_on, 0, 10), 'ends_on' => $b->ends_on === null ? null : substr((string) $b->ends_on, 0, 10),
            'status' => (string) $b->status, 'archived_at' => $b->archived_at, 'archive_reason' => $b->archive_reason,
            'plans' => array_values($plans->map(fn (\stdClass $p): array => [
                'id' => (string) $p->id, 'code' => (string) $p->code, 'name' => (string) $p->name, 'description' => $p->description,
                'cost_employer' => $this->money($p->cost_employer, $this->currency($p->currency ?? $b->currency)),
                'cost_employee' => $this->money($p->cost_employee, $this->currency($p->currency ?? $b->currency)),
                'sort_order' => (int) $p->sort_order, 'status' => (string) $p->status,
            ])->all()),
            'rules' => array_values($rules->map(fn (\stdClass $r): array => [
                'id' => (string) $r->id, 'legal_entity_id' => $r->legal_entity_id, 'site_id' => $r->site_id, 'org_unit_id' => $r->org_unit_id,
                'include_subunits' => (bool) $r->include_subunits, 'job_profile_id' => $r->job_profile_id, 'job_level_id' => $r->job_level_id,
                'job_category_id' => $r->job_category_id, 'min_tenure_months' => $r->min_tenure_months === null ? null : (int) $r->min_tenure_months,
                'employment_kind' => $r->employment_kind, 'worker_category' => $r->worker_category,
            ])->all()),
            'enrolled_count' => $enrolled,
            'allowed_actions' => $this->machine->allowedActions((string) $b->status),
            'created_at' => $b->created_at, 'updated_at' => $b->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentWindow(\stdClass $w): array
    {
        return [
            'id' => (string) $w->id, 'name' => (string) $w->name, 'benefit_id' => $w->benefit_id === null ? null : (string) $w->benefit_id,
            'benefit_name' => $w->benefit_id === null ? null : DB::table('benefits')->where('id', $w->benefit_id)->value('name'),
            'legal_entity_id' => $w->legal_entity_id === null ? null : (string) $w->legal_entity_id,
            'opens_on' => substr((string) $w->opens_on, 0, 10), 'closes_on' => substr((string) $w->closes_on, 0, 10),
            'is_open' => substr((string) $w->opens_on, 0, 10) <= LocalDate::string() && substr((string) $w->closes_on, 0, 10) >= LocalDate::string(),
            'status' => (string) $w->status, 'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $w->status), [M::RESTORE])),
            'created_at' => $w->created_at, 'updated_at' => $w->updated_at,
        ];
    }

    public function find(string $id, string $field = 'id'): \stdClass
    {
        $b = $this->uuid($id) ? DB::table('benefits')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($b === null) {
            throw $field === 'id' ? BenefitsAccess::notFound() : BenefitsAccess::invalid($field, (string) trans('benefits.catalog.not_found'));
        }

        return $b;
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    public function money(mixed $amount, string $currency): ?array
    {
        return $amount === null ? null : ['amount' => (string) BigDecimal::of((string) $amount)->toScale(2), 'currency' => $currency];
    }

    public function currency(mixed $currency): string
    {
        if (is_string($currency) && $currency !== '') {
            return $currency;
        }

        return (string) DB::table('current_tenant')->value('default_currency');
    }

    // ---- Validación

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function validate(array $in, ?\stdClass $current): array
    {
        $row = [];
        $text = fn (string $k): ?string => array_key_exists($k, $in) ? (is_string($in[$k]) && trim($in[$k]) !== '' ? trim($in[$k]) : null) : null;
        foreach (['code', 'name'] as $k) {
            if ($current === null || array_key_exists($k, $in)) {
                $v = $text($k);
                if ($v === null) {
                    throw BenefitsAccess::invalid($k, (string) trans('benefits.catalog.'.$k.'_required'));
                }
                $row[$k] = $v;
            }
        }
        if ($current === null || array_key_exists('category', $in)) {
            if (! in_array($in['category'] ?? null, self::CATEGORIES, true)) {
                throw BenefitsAccess::invalid('category', (string) trans('benefits.catalog.category_invalid'));
            }
            $row['category'] = $in['category'];
        }
        foreach (['description', 'provider_name', 'usage_instructions'] as $k) {
            if (array_key_exists($k, $in)) {
                $row[$k] = $text($k);
            }
        }
        foreach (['is_legal', 'is_remunerative', 'requires_enrollment', 'requires_approval', 'allows_dependents', 'show_value'] as $k) {
            if (array_key_exists($k, $in)) {
                if (! is_bool($in[$k])) {
                    throw BenefitsAccess::invalid($k, (string) trans('benefits.catalog.boolean'));
                }
                $row[$k] = $in[$k];
            }
        }
        foreach (['max_dependents', 'capacity'] as $k) {
            if (array_key_exists($k, $in)) {
                if ($in[$k] !== null && (! is_int($in[$k]) || $in[$k] < 0)) {
                    throw BenefitsAccess::invalid($k, (string) trans('benefits.catalog.non_negative'));
                }
                $row[$k] = $in[$k];
            }
        }
        foreach (['cost_employer', 'cost_employee'] as $k) {
            if (array_key_exists($k, $in)) {
                $row[$k] = $this->amount($in[$k], $k);
            }
        }
        if (array_key_exists('currency', $in)) {
            $c = $text('currency');
            if ($c !== null && preg_match('/^[A-Z]{3}$/', $c) !== 1) {
                throw BenefitsAccess::invalid('currency', (string) trans('benefits.catalog.currency_invalid'));
            }
            $row['currency'] = $c;
        }
        if (array_key_exists('legal_entity_id', $in)) {
            $row['legal_entity_id'] = $this->ref('legal_entities', $in['legal_entity_id'], 'legal_entity_id');
        }
        foreach (['starts_on', 'ends_on'] as $k) {
            if (array_key_exists($k, $in)) {
                $row[$k] = $this->date($in[$k], $k, false);
            }
        }
        $starts = $row['starts_on'] ?? ($current?->starts_on === null ? null : substr((string) $current->starts_on, 0, 10));
        $ends = $row['ends_on'] ?? ($current?->ends_on === null ? null : substr((string) $current->ends_on, 0, 10));
        if ($starts !== null && $ends !== null && $ends < $starts) {
            throw BenefitsAccess::invalid('ends_on', (string) trans('benefits.catalog.ends_before_starts'));
        }
        // BNF-5 · El copago va a un concepto de descuento; el aporte de la empresa, a uno de ingreso (RN-BNF-05).
        foreach (['payroll_concept_id' => ['deduction'], 'employer_payroll_concept_id' => ['earning', 'benefit']] as $k => $kinds) {
            if (array_key_exists($k, $in)) {
                $row[$k] = null;
                if ($in[$k] !== null && $in[$k] !== '') {
                    $kind = $this->uuid($in[$k]) ? DB::table('payroll_concepts')->where('id', $in[$k])->whereNull('deleted_at')->value('kind') : null;
                    if ($kind === null || ! in_array((string) $kind, $kinds, true)) {
                        throw BenefitsAccess::invalid($k, (string) trans('benefits.catalog.concept_invalid'));
                    }
                    $row[$k] = (string) $in[$k];
                }
            }
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function plans(mixed $plans): array
    {
        if (! is_array($plans)) {
            throw BenefitsAccess::invalid('plans', (string) trans('benefits.catalog.plans_invalid'));
        }
        $out = [];
        $codes = [];
        foreach (array_values($plans) as $i => $p) {
            if (! is_array($p) || ! is_string($p['code'] ?? null) || trim($p['code']) === '' || ! is_string($p['name'] ?? null) || trim($p['name']) === '') {
                throw BenefitsAccess::invalid("plans.{$i}", (string) trans('benefits.catalog.plans_invalid'));
            }
            $code = trim($p['code']);
            if (in_array($code, $codes, true)) {
                throw BenefitsAccess::invalid("plans.{$i}.code", (string) trans('benefits.catalog.plans_duplicate'));
            }
            $codes[] = $code;
            $out[] = ['code' => $code, 'name' => trim($p['name']), 'description' => is_string($p['description'] ?? null) ? $p['description'] : null,
                'cost_employer' => $this->amount($p['cost_employer'] ?? null, "plans.{$i}.cost_employer"),
                'cost_employee' => $this->amount($p['cost_employee'] ?? null, "plans.{$i}.cost_employee"), 'sort_order' => $i];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rules(mixed $rules): array
    {
        if (! is_array($rules)) {
            throw BenefitsAccess::invalid('rules', (string) trans('benefits.catalog.rules_invalid'));
        }
        $out = [];
        foreach (array_values($rules) as $i => $r) {
            if (! is_array($r)) {
                throw BenefitsAccess::invalid("rules.{$i}", (string) trans('benefits.catalog.rules_invalid'));
            }
            $tenure = $r['min_tenure_months'] ?? null;
            if ($tenure !== null && (! is_int($tenure) || $tenure < 0)) {
                throw BenefitsAccess::invalid("rules.{$i}.min_tenure_months", (string) trans('benefits.catalog.non_negative'));
            }
            $kind = $r['employment_kind'] ?? null;
            if ($kind !== null && ! in_array($kind, ['employee', 'intern', 'apprentice'], true)) {
                throw BenefitsAccess::invalid("rules.{$i}.employment_kind", (string) trans('benefits.catalog.rules_invalid'));
            }
            $category = $r['worker_category'] ?? null;
            if ($category !== null && ! in_array($category, ['executive', 'employee', 'worker'], true)) {
                throw BenefitsAccess::invalid("rules.{$i}.worker_category", (string) trans('benefits.catalog.rules_invalid'));
            }
            $out[] = [
                'legal_entity_id' => $this->ref('legal_entities', $r['legal_entity_id'] ?? null, "rules.{$i}.legal_entity_id"),
                'site_id' => $this->ref('sites', $r['site_id'] ?? null, "rules.{$i}.site_id"),
                'org_unit_id' => $this->ref('org_units', $r['org_unit_id'] ?? null, "rules.{$i}.org_unit_id"),
                'include_subunits' => ($r['include_subunits'] ?? true) !== false,
                'job_profile_id' => $this->ref('job_profiles', $r['job_profile_id'] ?? null, "rules.{$i}.job_profile_id"),
                'job_level_id' => $this->ref('job_levels', $r['job_level_id'] ?? null, "rules.{$i}.job_level_id"),
                'job_category_id' => $this->ref('job_categories', $r['job_category_id'] ?? null, "rules.{$i}.job_category_id"),
                'min_tenure_months' => $tenure, 'employment_kind' => $kind, 'worker_category' => $category,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     */
    private function writePlans(string $benefitId, array $plans): void
    {
        $tenant = TenancyScope::requireTenant();
        $keep = [];
        foreach ($plans as $p) {
            $existing = DB::table('benefit_plans')->where('benefit_id', $benefitId)->where('code', $p['code'])->whereNull('deleted_at')->value('id');
            if ($existing !== null) {
                DB::table('benefit_plans')->where('id', $existing)->update($p + ['status' => 'active']);
                $keep[] = (string) $existing;
            } else {
                $keep[] = (string) DB::table('benefit_plans')->insertGetId(['tenant_id' => $tenant, 'benefit_id' => $benefitId] + $p);
            }
        }
        // Un plan que sale del catálogo se archiva (las inscripciones que lo usan conservan su referencia).
        DB::table('benefit_plans')->where('benefit_id', $benefitId)->whereNull('deleted_at')->whereNotIn('id', $keep === [] ? ['00000000-0000-0000-0000-000000000000'] : $keep)
            ->update(['status' => 'archived']);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     */
    private function writeRules(string $benefitId, array $rules): void
    {
        $tenant = TenancyScope::requireTenant();
        DB::table('benefit_eligibility_rules')->where('benefit_id', $benefitId)->delete();
        foreach ($rules as $r) {
            DB::table('benefit_eligibility_rules')->insert(['tenant_id' => $tenant, 'benefit_id' => $benefitId] + $r);
        }
    }

    private function amount(mixed $v, string $field): ?string
    {
        if (is_array($v)) {
            $v = $v['amount'] ?? null;
        }
        if ($v === null || $v === '') {
            return null;
        }
        try {
            $d = BigDecimal::of(is_scalar($v) ? (string) $v : 'x');
        } catch (Throwable) {
            throw BenefitsAccess::invalid($field, (string) trans('benefits.catalog.amount_invalid'));
        }
        if ($d->isNegative()) {
            throw BenefitsAccess::invalid($field, (string) trans('benefits.catalog.amount_invalid'));
        }

        return (string) $d->toScale(2, RoundingMode::HALF_UP);
    }

    private function date(mixed $v, string $field, bool $required): ?string
    {
        if ($v === null || $v === '') {
            if ($required) {
                throw BenefitsAccess::invalid($field, (string) trans('benefits.catalog.date_invalid'));
            }

            return null;
        }
        $s = substr((string) (is_scalar($v) ? $v : ''), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) !== 1 || ! checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))) {
            throw BenefitsAccess::invalid($field, (string) trans('benefits.catalog.date_invalid'));
        }

        return $s;
    }

    private function ref(string $table, mixed $id, string $field): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! $this->uuid($id) || ! DB::table($table)->where('id', $id)->exists()) {
            throw BenefitsAccess::invalid($field, (string) trans('benefits.catalog.reference_invalid'));
        }

        return (string) $id;
    }

    private function findWindow(string $id): \stdClass
    {
        $w = $this->uuid($id) ? DB::table('benefit_enrollment_windows')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($w === null) {
            throw BenefitsAccess::notFound();
        }

        return $w;
    }

    private function uuid(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
    }

    /**
     * Para la auditoría: el costo para la empresa se registra (la auditoría la leen roles con permiso).
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function auditable(array $b): array
    {
        unset($b['plans'], $b['rules'], $b['allowed_actions'], $b['enrolled_count'], $b['created_at'], $b['updated_at']);

        return $b;
    }
}
