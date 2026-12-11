<?php

namespace App\Modules\Expenses\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * GAS-2 · Categorías y políticas de gasto con vigencia y moneda.
 *
 *  - Categoría: código, cuenta contable (para el asiento de GAS-6), comprobante obligatorio y si es viático.
 *  - Política: vigencia, empresa (o toda la organización), moneda, monto desde el que se exige comprobante, plazo de
 *    registro (RN-GAS-04), plazo de rendición de anticipos y manejo del exceso: justificar o reembolsar solo hasta el
 *    tope (RN-GAS-02). Sus topes van por categoría y, opcionalmente, por puesto, nivel y zona de destino, por gasto,
 *    por día, por viaje o por mes.
 *  - La política aplicable a un gasto es la vigente a su fecha para la empresa del colaborador (la de la empresa antes
 *    que la general); el tope aplicable es el más específico según el puesto vigente (HIS-6) y el destino.
 */
final class ExpensePolicies
{
    public const PERIODS = ['per_item', 'per_day', 'per_trip', 'per_month'];

    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------- categorías

    /** @return list<array<string, mixed>> */
    public function categories(bool $withArchived): array
    {
        return array_values(DB::table('expense_categories')->when(! $withArchived, fn ($q) => $q->whereNull('deleted_at'))->orderBy('name')->get()
            ->map(fn (\stdClass $c): array => $this->presentCategory($c))->all());
    }

    /** @return array<string, mixed> */
    public function category(string $id): array
    {
        return $this->presentCategory($this->findCategory($id, true));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveCategory(?string $id, array $in): array
    {
        $before = $id === null ? null : $this->findCategory($id, false);
        $data = [];
        foreach (['code', 'name'] as $f) {
            if (array_key_exists($f, $in) || $id === null) {
                $v = is_string($in[$f] ?? null) ? trim($in[$f]) : '';
                if ($v === '') {
                    throw ExpensesAccess::invalid($f, (string) trans('expenses.validation.required', ['field' => $f]));
                }
                $data[$f] = mb_substr($f === 'code' ? strtoupper($v) : $v, 0, 120);
            }
        }
        foreach (['requires_receipt', 'is_per_diem'] as $f) {
            if (array_key_exists($f, $in)) {
                $data[$f] = (bool) $in[$f];
            }
        }
        if (array_key_exists('accounting_account_id', $in)) {
            $v = is_string($in['accounting_account_id']) && $in['accounting_account_id'] !== '' ? $in['accounting_account_id'] : null;
            if ($v !== null && ! DB::table('accounting_accounts')->where('id', $v)->whereNull('deleted_at')->exists()) {
                throw ExpensesAccess::invalid('accounting_account_id', (string) trans('expenses.validation.reference', ['field' => 'accounting_account_id']));
            }
            $data['accounting_account_id'] = $v;
        }
        if (isset($data['code']) && DB::table('expense_categories')->where('code', $data['code'])->whereNull('deleted_at')->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw ExpensesAccess::conflict('duplicate_code', (string) trans('expenses.validation.duplicate_code'));
        }

        return DB::transaction(function () use ($id, $data, $before): array {
            if ($id === null) {
                $id = (string) DB::table('expense_categories')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $data);
            } elseif ($data !== []) {
                DB::table('expense_categories')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            $this->audit->record($before === null ? 'expense_category.created' : 'expense_category.updated', 'expense_category', $id, $before === null ? null : (array) $before, $data);

            return $this->category($id);
        });
    }

    /** @return array<string, mixed> */
    public function archiveCategory(string $id, bool $archive): array
    {
        $c = $this->findCategory($id, true);
        if (($c->deleted_at !== null) === $archive) {
            throw new AyniException('invalid_transition', 409, (string) trans('expenses.policies.already_'.($archive ? 'archived' : 'active')));
        }

        return DB::transaction(function () use ($c, $archive): array {
            DB::table('expense_categories')->where('id', $c->id)->update(['deleted_at' => $archive ? now() : null, 'updated_at' => now()]);
            $this->audit->record($archive ? 'expense_category.archived' : 'expense_category.restored', 'expense_category', (string) $c->id, null, null);

            return $this->category((string) $c->id);
        });
    }

    // ---------------------------------------------------------------- políticas

    /** @return list<array<string, mixed>> */
    public function policies(?string $status): array
    {
        return array_values(DB::table('expense_policies')->whereNull('deleted_at')->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('valid_from')->get()->map(fn (\stdClass $p): array => $this->presentPolicy($p))->all());
    }

    /** @return array<string, mixed> */
    public function policy(string $id): array
    {
        return $this->presentPolicy($this->findPolicy($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function savePolicy(?string $id, array $in): array
    {
        $before = $id === null ? null : $this->findPolicy($id);
        if ($before !== null && $before->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('expenses.policies.archived_locked'));
        }
        $data = [];
        if (array_key_exists('name', $in) || $id === null) {
            $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
            if ($name === '') {
                throw ExpensesAccess::invalid('name', (string) trans('expenses.validation.required', ['field' => 'name']));
            }
            $data['name'] = mb_substr($name, 0, 200);
        }
        if (array_key_exists('currency', $in) || $id === null) {
            $cur = $in['currency'] ?? null;
            if (! is_string($cur) || preg_match('/^[A-Z]{3}$/', $cur) !== 1) {
                throw ExpensesAccess::invalid('currency', (string) trans('expenses.validation.currency'));
            }
            $data['currency'] = $cur;
        }
        if (array_key_exists('legal_entity_id', $in)) {
            $v = is_string($in['legal_entity_id']) && $in['legal_entity_id'] !== '' ? $in['legal_entity_id'] : null;
            if ($v !== null && ! DB::table('legal_entities')->where('id', $v)->exists()) {
                throw ExpensesAccess::invalid('legal_entity_id', (string) trans('expenses.validation.reference', ['field' => 'legal_entity_id']));
            }
            $data['legal_entity_id'] = $v;
        }
        foreach (['valid_from', 'valid_to'] as $f) {
            if (array_key_exists($f, $in) || ($id === null && $f === 'valid_from')) {
                $v = $in[$f] ?? null;
                if ($v === null && $f === 'valid_to') {
                    $data[$f] = null;

                    continue;
                }
                if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                    throw ExpensesAccess::invalid($f, (string) trans('expenses.validation.date'));
                }
                $data[$f] = $v;
            }
        }
        $from = $data['valid_from'] ?? ($before === null ? null : substr((string) $before->valid_from, 0, 10));
        $to = array_key_exists('valid_to', $data) ? $data['valid_to'] : ($before?->valid_to === null ? null : substr((string) $before->valid_to, 0, 10));
        if ($from !== null && $to !== null && $to < $from) {
            throw ExpensesAccess::invalid('valid_to', (string) trans('expenses.validation.range'));
        }
        if (array_key_exists('receipt_required_above', $in)) {
            $data['receipt_required_above'] = $in['receipt_required_above'] === null ? null : $this->amount($in['receipt_required_above'], 'receipt_required_above');
        }
        foreach (['submission_deadline_days', 'settlement_deadline_days'] as $f) {
            if (array_key_exists($f, $in)) {
                $v = $in[$f];
                if ($v !== null && (! is_int($v) || $v < 1 || $v > 365)) {
                    throw ExpensesAccess::invalid($f, (string) trans('expenses.validation.days'));
                }
                $data[$f] = $v;
            }
        }
        if (array_key_exists('excess_handling', $in)) {
            if (! in_array($in['excess_handling'], ['justify', 'cap'], true)) {
                throw ExpensesAccess::invalid('excess_handling', (string) trans('expenses.validation.excess_handling'));
            }
            $data['excess_handling'] = $in['excess_handling'];
        }
        $limits = array_key_exists('limits', $in) ? $this->validLimits($in['limits'], $data['currency'] ?? (string) ($before->currency ?? 'PEN')) : null;

        return DB::transaction(function () use ($id, $data, $before, $limits): array {
            $tenant = TenancyScope::requireTenant();
            if ($id === null) {
                $id = (string) DB::table('expense_policies')->insertGetId(['tenant_id' => $tenant, 'status' => 'active'] + $data);
            } elseif ($data !== []) {
                DB::table('expense_policies')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            if ($limits !== null) {
                DB::table('expense_policy_limits')->where('expense_policy_id', $id)->delete();
                foreach ($limits as $l) {
                    DB::table('expense_policy_limits')->insert(['tenant_id' => $tenant, 'expense_policy_id' => $id] + $l);
                }
            }
            $this->audit->record($before === null ? 'expense_policy.created' : 'expense_policy.updated', 'expense_policy', $id, $before === null ? null : (array) $before,
                $data + ($limits === null ? [] : ['limits' => count($limits)]));

            return $this->policy($id);
        });
    }

    /** @return array<string, mixed> */
    public function archivePolicy(string $id, ?string $reason): array
    {
        $p = $this->findPolicy($id);
        if ($p->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('expenses.policies.already_archived'));
        }

        return DB::transaction(function () use ($p, $reason): array {
            DB::table('expense_policies')->where('id', $p->id)->update(['status' => 'archived', 'updated_at' => now()]);
            $this->audit->record('expense_policy.archived', 'expense_policy', (string) $p->id, ['status' => 'active'], ['status' => 'archived'], $reason);

            return $this->policy((string) $p->id);
        });
    }

    // ---------------------------------------------------------------- resolución

    /** Política vigente a la fecha para la empresa (la de la empresa antes que la general). */
    public function applicable(?string $legalEntityId, string $date): ?\stdClass
    {
        return DB::table('expense_policies')->whereNull('deleted_at')->where('status', 'active')->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
            ->where(fn ($q) => $q->whereNull('legal_entity_id')->when($legalEntityId !== null, fn ($w) => $w->orWhere('legal_entity_id', $legalEntityId)))
            ->orderByRaw('CASE WHEN legal_entity_id IS NULL THEN 1 ELSE 0 END')->orderByDesc('valid_from')->first();
    }

    /**
     * Tope más específico para la categoría según el puesto vigente, su nivel y la zona de destino.
     */
    public function limitFor(\stdClass $policy, string $categoryId, ?string $jobProfileId, ?string $jobLevelId, ?string $zone): ?\stdClass
    {
        $best = null;
        $bestScore = -1;
        foreach (DB::table('expense_policy_limits')->where('expense_policy_id', $policy->id)->where('expense_category_id', $categoryId)->get() as $l) {
            if (($l->job_profile_id !== null && $l->job_profile_id !== $jobProfileId) || ($l->job_level_id !== null && $l->job_level_id !== $jobLevelId)
                || ($l->destination_zone !== null && $l->destination_zone !== $zone)) {
                continue;
            }
            $score = ($l->job_profile_id !== null ? 4 : 0) + ($l->job_level_id !== null ? 2 : 0) + ($l->destination_zone !== null ? 1 : 0);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$l, $score];
            }
        }

        return $best;
    }

    /**
     * Puesto y nivel vigentes de la relación a la fecha (HIS-6).
     *
     * @return array{job_profile_id: ?string, job_level_id: ?string, legal_entity_id: ?string}
     */
    public function positionOf(string $employmentId, string $date): array
    {
        $a = DB::table('employment_assignments')->where('employment_id', $employmentId)->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))->orderByDesc('valid_from')->first(['job_profile_id']);
        $profile = $a?->job_profile_id === null ? null : (string) $a->job_profile_id;
        $level = $profile === null ? null : DB::table('job_profiles')->where('id', $profile)->value('job_level_id');
        $entity = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');

        return ['job_profile_id' => $profile, 'job_level_id' => $level === null ? null : (string) $level, 'legal_entity_id' => $entity === null ? null : (string) $entity];
    }

    public function findCategory(string $id, bool $withArchived): \stdClass
    {
        $c = DB::table('expense_categories')->where('id', $id)->when(! $withArchived, fn ($q) => $q->whereNull('deleted_at'))->first();
        if ($c === null) {
            throw ExpensesAccess::notFound();
        }

        return $c;
    }

    public function findPolicy(string $id): \stdClass
    {
        $p = DB::table('expense_policies')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw ExpensesAccess::notFound();
        }

        return $p;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validLimits(mixed $limits, string $currency): array
    {
        if (! is_array($limits)) {
            throw ExpensesAccess::invalid('limits', (string) trans('expenses.policies.limits_invalid'));
        }
        $out = [];
        foreach (array_values($limits) as $n => $l) {
            if (! is_array($l)) {
                throw ExpensesAccess::invalid("limits.{$n}", (string) trans('expenses.policies.limits_invalid'));
            }
            $cat = is_string($l['expense_category_id'] ?? null) ? $l['expense_category_id'] : '';
            if ($cat === '' || ! DB::table('expense_categories')->where('id', $cat)->whereNull('deleted_at')->exists()) {
                throw ExpensesAccess::invalid("limits.{$n}.expense_category_id", (string) trans('expenses.validation.reference', ['field' => 'expense_category_id']));
            }
            if (! in_array($l['limit_period'] ?? null, self::PERIODS, true)) {
                throw ExpensesAccess::invalid("limits.{$n}.limit_period", (string) trans('expenses.policies.period_invalid'));
            }
            $row = ['expense_category_id' => $cat, 'limit_period' => $l['limit_period'], 'limit_amount' => $this->amount($l['limit_amount'] ?? null, "limits.{$n}.limit_amount"),
                'currency' => is_array($l['limit_amount'] ?? null) && is_string($l['limit_amount']['currency'] ?? null) ? $l['limit_amount']['currency'] : $currency,
                'destination_zone' => is_string($l['destination_zone'] ?? null) && trim($l['destination_zone']) !== '' ? mb_substr(trim($l['destination_zone']), 0, 60) : null];
            foreach (['job_profile_id' => 'job_profiles', 'job_level_id' => 'job_levels'] as $f => $table) {
                $v = is_string($l[$f] ?? null) && $l[$f] !== '' ? $l[$f] : null;
                if ($v !== null && ! DB::table($table)->where('id', $v)->exists()) {
                    throw ExpensesAccess::invalid("limits.{$n}.{$f}", (string) trans('expenses.validation.reference', ['field' => $f]));
                }
                $row[$f] = $v;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function amount(mixed $v, string $field): string
    {
        $raw = is_array($v) ? ($v['amount'] ?? null) : $v;
        if (! is_scalar($raw) || ! is_numeric((string) $raw) || BigDecimal::of((string) $raw)->isNegative()) {
            throw ExpensesAccess::invalid($field, (string) trans('expenses.validation.money'));
        }

        return (string) BigDecimal::of((string) $raw)->toScale(2, RoundingMode::HALF_UP);
    }

    /** @return array<string, mixed> */
    private function presentCategory(\stdClass $c): array
    {
        return ['id' => (string) $c->id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'requires_receipt' => (bool) $c->requires_receipt,
            'is_per_diem' => (bool) $c->is_per_diem, 'accounting_account_id' => $c->accounting_account_id === null ? null : (string) $c->accounting_account_id,
            'accounting_account_code' => $c->accounting_account_id === null ? null : DB::table('accounting_accounts')->where('id', $c->accounting_account_id)->value('code'),
            'status' => $c->deleted_at === null ? 'active' : 'archived', 'allowed_actions' => $c->deleted_at === null ? ['archive'] : ['restore']];
    }

    /** @return array<string, mixed> */
    public function presentPolicy(\stdClass $p): array
    {
        $limits = DB::table('expense_policy_limits as l')->join('expense_categories as c', 'c.id', '=', 'l.expense_category_id')->where('l.expense_policy_id', $p->id)
            ->orderBy('c.name')->get(['l.*', 'c.name as category_name']);
        $money = fn ($v, $cur) => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => (string) ($cur ?? $p->currency ?? 'PEN')];

        return array_filter([
            'id' => (string) $p->id, 'name' => (string) $p->name, 'legal_entity_id' => $p->legal_entity_id === null ? null : (string) $p->legal_entity_id,
            'currency' => (string) ($p->currency ?? 'PEN'), 'receipt_required_above' => $money($p->receipt_required_above, $p->currency),
            'submission_deadline_days' => $p->submission_deadline_days === null ? null : (int) $p->submission_deadline_days,
            'settlement_deadline_days' => $p->settlement_deadline_days === null ? null : (int) $p->settlement_deadline_days,
            'excess_handling' => (string) $p->excess_handling, 'valid_from' => substr((string) $p->valid_from, 0, 10), 'valid_to' => $p->valid_to === null ? null : substr((string) $p->valid_to, 0, 10),
            'status' => (string) $p->status, 'allowed_actions' => $p->status === 'active' ? ['archive'] : [],
            'limits' => array_values($limits->map(fn (\stdClass $l): array => ['id' => (string) $l->id, 'expense_category_id' => (string) $l->expense_category_id,
                'category_name' => (string) $l->category_name, 'job_profile_id' => $l->job_profile_id === null ? null : (string) $l->job_profile_id,
                'job_level_id' => $l->job_level_id === null ? null : (string) $l->job_level_id, 'destination_zone' => $l->destination_zone,
                'limit_amount' => $money($l->limit_amount, $l->currency), 'limit_period' => (string) $l->limit_period])->all()),
        ], fn ($v) => $v !== null);
    }
}
