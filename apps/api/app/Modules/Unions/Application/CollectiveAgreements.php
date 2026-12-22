<?php

namespace App\Modules\Unions\Application;

use App\Modules\Unions\Application\UnionAccess as Access;
use App\Modules\Unions\Domain\CollectiveAgreementStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SIN-4 · Convenios colectivos con vigencia, ámbito y cláusulas. El ámbito es el sindicato y la empresa, la cobertura
 * (solo afiliados o todos los trabajadores) y filtros opcionales por sede, unidad y puesto (scope_filters). Una cláusula
 * económica apunta a un concepto de planilla con su monto; la planilla la aplica solo a la población del ámbito y
 * dentro de la vigencia (RN-SIN-04, UnionCharges). Una cláusula de licencia mejora el cupo de licencia sindical.
 * El aviso de vencimiento usa el parámetro de organización sindicatos.aviso_vencimiento_convenio_dias; al vencer, las
 * cláusulas dejan de aplicarse y RR.HH. registra la decisión de continuidad (RN-SIN-06).
 */
final class CollectiveAgreements
{
    public const KINDS = ['economic', 'working_conditions', 'leave', 'other'];

    public const DECISIONS = ['new_agreement', 'extended_by_agreement', 'ended'];

    public function __construct(
        private readonly Access $access,
        private readonly M $machine,
        private readonly UnionLeaves $leaves,
        private readonly ParameterResolver $parameters,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base()->whereIn('a.legal_entity_id', $this->access->entities($userId, 'unions.agreements.view') ?: ['00000000-0000-0000-0000-000000000000']);
        foreach (['union_id' => 'a.union_id', 'status' => 'a.status', 'legal_entity_id' => 'a.legal_entity_id'] as $f => $col) {
            if (is_string($filters[$f] ?? null) && $filters[$f] !== '') {
                $q->where($col, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('a.valid_from')->get()->map(fn (\stdClass $a): array => $this->present($a, false))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id, 'unions.agreements.view'), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $unionId = is_string($input['union_id'] ?? null) ? $input['union_id'] : '';
        $union = $unionId === '' ? null : DB::table('unions')->where('id', $unionId)->whereNull('deleted_at')->first(['id', 'legal_entity_id', 'status']);
        if ($union === null) {
            throw Access::invalid('union_id', (string) trans('unions.errors.union'));
        }
        if (! $this->access->reachesEntity($userId, 'unions.agreements.create', (string) $union->legal_entity_id)) {
            throw Access::notFound();
        }
        $values = $this->values($input);
        $clauses = $this->clauses($input['clauses'] ?? [], $values['valid_from'], $values['valid_to']);
        $id = DB::transaction(function () use ($union, $values, $clauses): string {
            $id = (string) DB::table('collective_agreements')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'union_id' => $union->id,
                'legal_entity_id' => $union->legal_entity_id, 'status' => 'negotiating'] + $values);
            foreach ($clauses as $c) {
                DB::table('collective_agreement_clauses')->insert(['tenant_id' => TenancyScope::requireTenant(), 'collective_agreement_id' => $id] + $c);
            }
            $this->audit->record('unions.agreement_created', 'CollectiveAgreement', $id, null, $values + ['clauses' => count($clauses)]);

            return $id;
        });

        return $this->show($userId, $id);
    }

    /**
     * En negociación se corrigen los datos y se agregan cláusulas; vigente solo admite cláusulas nuevas (adenda) y la
     * decisión de continuidad; vencido, solo la decisión de continuidad.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $a = $this->find($userId, $id, 'unions.agreements.update');
        $status = (string) $a->status;
        $changes = [];
        if (array_intersect(array_keys($input), ['title', 'signed_on', 'valid_from', 'valid_to', 'coverage', 'document_id', 'scope_filters']) !== []) {
            $this->machine->getNextState($status, M::UPDATE);
            $changes = $this->values(array_merge(['title' => $a->title, 'signed_on' => $a->signed_on, 'valid_from' => $a->valid_from, 'valid_to' => $a->valid_to,
                'coverage' => $a->coverage, 'document_id' => $a->document_id, 'scope_filters' => json_decode((string) ($a->scope_filters ?? 'null'), true)], $input));
        }
        if (array_key_exists('continuity_decision', $input)) {
            $this->machine->getNextState($status, M::DECIDE_CONTINUITY);
            $decision = $input['continuity_decision'];
            if (! is_string($decision) || ! in_array($decision, self::DECISIONS, true)) {
                throw Access::invalid('continuity_decision', (string) trans('unions.errors.decision'));
            }
            $changes['continuity_decision'] = $decision;
            $changes['continuity_note'] = is_string($input['continuity_note'] ?? null) ? mb_substr(trim($input['continuity_note']), 0, 2000) : null;
        }
        $clauses = [];
        if (array_key_exists('clauses', $input)) {
            $this->machine->getNextState($status, M::ADD_CLAUSE);
            $clauses = $this->clauses($input['clauses'], (string) ($changes['valid_from'] ?? $a->valid_from), $changes['valid_to'] ?? $a->valid_to);
        }
        if ($changes === [] && $clauses === []) {
            throw Access::invalid('title', (string) trans('unions.errors.nothing_to_update'));
        }
        DB::transaction(function () use ($id, $changes, $clauses, $a, $status): void {
            if ($changes !== []) {
                DB::table('collective_agreements')->where('id', $id)->update($changes);
            }
            foreach ($clauses as $c) {
                $clauseId = (string) DB::table('collective_agreement_clauses')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'collective_agreement_id' => $id] + $c);
                if ($status === 'active') {
                    $this->outbox->record(DomainEventTypes::COLLECTIVE_AGREEMENT_CLAUSE_ADDED, 'collective_agreement', $id, ['agreement_id' => $id, 'clause_id' => $clauseId, 'kind' => $c['kind']]);
                }
            }
            $this->audit->record('unions.agreement_updated', 'CollectiveAgreement', $id, array_intersect_key((array) $a, $changes), $changes + ['clauses_added' => count($clauses)]);
        });
        if ($status === 'active') {
            $this->refreshLeaves((string) $a->union_id);
        }

        return $this->show($userId, $id);
    }

    /** @return array<string, mixed> */
    public function activate(string $userId, string $id): array
    {
        $a = $this->find($userId, $id, 'unions.agreements.activate');
        $to = $this->machine->getNextState((string) $a->status, M::ACTIVATE);
        if ($a->valid_to !== null && (string) $a->valid_to < LocalDate::string()) {
            throw Access::conflict('agreement_already_expired', (string) trans('unions.errors.already_expired'));
        }
        DB::transaction(function () use ($id, $to, $a): void {
            DB::table('collective_agreements')->where('id', $id)->update(['status' => $to]);
            $this->outbox->record(DomainEventTypes::COLLECTIVE_AGREEMENT_REGISTERED, 'collective_agreement', $id,
                ['agreement_id' => $id, 'valid_from' => (string) $a->valid_from, 'valid_to' => $a->valid_to]);
            $this->audit->record('unions.agreement_activated', 'CollectiveAgreement', $id, ['status' => $a->status], ['status' => $to]);
        });
        $this->refreshLeaves((string) $a->union_id);

        return $this->show($userId, $id);
    }

    /**
     * Barrido diario: aviso de vencimiento (una vez por convenio) y vencimiento al pasar su fin.
     *
     * @return array{notified: int, expired: int}
     */
    public function sweep(string $today): array
    {
        $stats = ['notified' => 0, 'expired' => 0];
        foreach (DB::table('collective_agreements as a')->join('unions as u', 'u.id', '=', 'a.union_id')->where('a.status', 'active')->whereNull('a.deleted_at')
            ->whereNotNull('a.valid_to')->get(['a.*', 'u.name as union_name']) as $a) {
            if ((string) $a->valid_to < $today) {
                DB::transaction(function () use ($a): void {
                    DB::table('collective_agreements')->where('id', $a->id)->update(['status' => $this->machine->getNextState('active', M::EXPIRE)]);
                    $this->audit->record('unions.agreement_expired', 'CollectiveAgreement', (string) $a->id, ['status' => 'active'], ['status' => 'expired']);
                });
                $stats['expired']++;

                continue;
            }
            $days = (int) ($this->parameters->value('sindicatos.aviso_vencimiento_convenio_dias', (string) $a->legal_entity_id) ?? 60);
            if ($a->expiry_notified_on === null && CarbonImmutable::parse($today)->addDays($days)->toDateString() >= (string) $a->valid_to) {
                DB::transaction(function () use ($a, $today): void {
                    DB::table('collective_agreements')->where('id', $a->id)->update(['expiry_notified_on' => $today]);
                    $this->outbox->record(DomainEventTypes::COLLECTIVE_AGREEMENT_EXPIRING, 'collective_agreement', (string) $a->id, ['agreement_id' => (string) $a->id, 'valid_to' => (string) $a->valid_to]);
                });
                $this->notifier->notify('unions.agreement_expiring', $this->access->usersWith('unions.agreements.update'),
                    ['agreement' => (string) $a->title, 'union' => (string) $a->union_name, 'valid_to' => (string) $a->valid_to], 'collective_agreement', (string) $a->id);
                $stats['notified']++;
            }
        }

        return $stats;
    }

    private function refreshLeaves(string $unionId): void
    {
        $year = (int) now()->format('Y');
        foreach (DB::table('union_memberships')->where('union_id', $unionId)->where('is_representative', true)->whereNull('deleted_at')->distinct()->pluck('employment_id') as $e) {
            $this->leaves->ensure((string) $e, $year);
        }
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function values(array $in): array
    {
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        if ($title === '') {
            throw Access::invalid('title', (string) trans('unions.errors.title'));
        }
        $from = $this->date($in['valid_from'] ?? null, 'valid_from', false);
        $to = $this->date($in['valid_to'] ?? null, 'valid_to', true);
        if ($to !== null && $to < (string) $from) {
            throw Access::invalid('valid_to', (string) trans('unions.errors.range'));
        }
        $coverage = $in['coverage'] ?? 'members_only';
        if (! in_array($coverage, ['members_only', 'all_workers'], true)) {
            throw Access::invalid('coverage', (string) trans('unions.errors.coverage'));
        }
        $filters = $in['scope_filters'] ?? null;
        $clean = null;
        if ($filters !== null) {
            if (! is_array($filters)) {
                throw Access::invalid('scope_filters', (string) trans('unions.errors.scope'));
            }
            $clean = [];
            foreach (['site_ids' => 'sites', 'org_unit_ids' => 'org_units', 'job_profile_ids' => 'job_profiles'] as $key => $table) {
                $list = $filters[$key] ?? [];
                if (! is_array($list) || DB::table($table)->whereIn('id', array_filter($list, 'is_string'))->count() !== count($list)) {
                    throw Access::invalid('scope_filters', (string) trans('unions.errors.scope'));
                }
                if ($list !== []) {
                    $clean[$key] = array_values($list);
                }
            }
        }
        $doc = $in['document_id'] ?? null;
        if ($doc !== null && (! is_string($doc) || ! DB::table('documents')->where('id', $doc)->whereNull('deleted_at')->exists())) {
            throw Access::invalid('document_id', (string) trans('unions.errors.document'));
        }

        return ['title' => mb_substr($title, 0, 300), 'signed_on' => $this->date($in['signed_on'] ?? null, 'signed_on', true), 'valid_from' => $from, 'valid_to' => $to,
            'coverage' => $coverage, 'scope_filters' => $clean === null || $clean === [] ? null : json_encode($clean), 'document_id' => $doc];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function clauses(mixed $list, string $from, ?string $to): array
    {
        if (! is_array($list) || count($list) > 100) {
            throw Access::invalid('clauses', (string) trans('unions.errors.clause'));
        }
        $out = [];
        foreach (array_values($list) as $i => $c) {
            $f = 'clauses.'.$i;
            if (! is_array($c) || ! is_string($c['title'] ?? null) || trim($c['title']) === '' || ! in_array($c['kind'] ?? null, self::KINDS, true)) {
                throw Access::invalid($f, (string) trans('unions.errors.clause'));
            }
            $concept = $c['payroll_concept_id'] ?? null;
            $amount = $c['amount'] ?? null;
            if (is_array($amount)) {
                $currency = $amount['currency'] ?? null;
                $amount = $amount['amount'] ?? null;
            } else {
                $currency = $c['currency'] ?? null;
            }
            if ($c['kind'] === 'economic') {
                if (! is_string($concept) || ! DB::table('payroll_concepts')->where('id', $concept)->whereNull('deleted_at')->exists()) {
                    throw Access::invalid($f.'.payroll_concept_id', (string) trans('unions.errors.concept'));
                }
                if (! is_numeric($amount) || (float) $amount <= 0 || ! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                    throw Access::invalid($f.'.amount', (string) trans('unions.errors.amount'));
                }
            }
            $days = $c['leave_days_per_year'] ?? null;
            if ($c['kind'] === 'leave' && (! is_numeric($days) || (float) $days <= 0 || (float) $days > 366)) {
                throw Access::invalid($f.'.leave_days_per_year', (string) trans('unions.errors.leave_days'));
            }
            $cf = $this->date($c['valid_from'] ?? null, $f.'.valid_from', true);
            $ct = $this->date($c['valid_to'] ?? null, $f.'.valid_to', true);
            if (($cf !== null && $cf < $from) || ($ct !== null && $to !== null && $ct > $to) || ($cf !== null && $ct !== null && $ct < $cf)) {
                throw Access::invalid($f.'.valid_from', (string) trans('unions.errors.clause_range'));
            }
            $out[] = ['clause_number' => is_string($c['clause_number'] ?? null) ? mb_substr($c['clause_number'], 0, 20) : null, 'title' => mb_substr(trim($c['title']), 0, 300),
                'description' => is_string($c['description'] ?? null) ? mb_substr($c['description'], 0, 5000) : null, 'kind' => $c['kind'],
                'payroll_concept_id' => $c['kind'] === 'economic' ? $concept : null, 'amount' => $c['kind'] === 'economic' ? (string) BigDecimal::of((string) $amount)->toScale(2) : null,
                'currency' => $c['kind'] === 'economic' ? $currency : null, 'valid_from' => $cf, 'valid_to' => $ct,
                'leave_days_per_year' => $c['kind'] === 'leave' ? (string) BigDecimal::of((string) $days)->toScale(2) : null];
        }

        return $out;
    }

    private function date(mixed $v, string $field, bool $nullable): ?string
    {
        if ($v === null || $v === '') {
            if ($nullable) {
                return null;
            }
            throw Access::invalid($field, (string) trans('unions.errors.date'));
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw Access::invalid($field, (string) trans('unions.errors.date'));
        }

        return $v;
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $a = $this->base()->where('a.id', $id)->first();
        if ($a === null || ! $this->access->reachesEntity($userId, $permission, (string) $a->legal_entity_id)) {
            throw Access::notFound();
        }

        return $a;
    }

    private function base(): Builder
    {
        return DB::table('collective_agreements as a')->join('unions as u', 'u.id', '=', 'a.union_id')->whereNull('a.deleted_at')->select(['a.*', 'u.name as union_name']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $a, bool $detail): array
    {
        $out = ['id' => (string) $a->id, 'union_id' => (string) $a->union_id, 'union_name' => (string) $a->union_name, 'legal_entity_id' => (string) $a->legal_entity_id,
            'title' => (string) $a->title, 'signed_on' => $a->signed_on, 'valid_from' => (string) $a->valid_from, 'valid_to' => $a->valid_to, 'coverage' => (string) $a->coverage,
            'scope_filters' => json_decode((string) ($a->scope_filters ?? 'null'), true), 'document_id' => $a->document_id, 'status' => (string) $a->status,
            'expiry_notified_on' => $a->expiry_notified_on, 'continuity_decision' => $a->continuity_decision, 'continuity_note' => $a->continuity_note,
            'allowed_actions' => $this->machine->allowedActions((string) $a->status)];
        if ($detail) {
            $out['clauses'] = DB::table('collective_agreement_clauses')->where('collective_agreement_id', $a->id)->orderBy('created_at')->orderBy('id')->get()
                ->map(fn (\stdClass $c): array => ['id' => (string) $c->id, 'clause_number' => $c->clause_number, 'title' => (string) $c->title, 'description' => $c->description,
                    'kind' => (string) $c->kind, 'payroll_concept_id' => $c->payroll_concept_id,
                    'amount' => $c->amount === null ? null : ['amount' => (string) $c->amount, 'currency' => (string) $c->currency],
                    'valid_from' => $c->valid_from, 'valid_to' => $c->valid_to, 'leave_days_per_year' => $c->leave_days_per_year === null ? null : (string) $c->leave_days_per_year])->all();
        }

        return $out;
    }
}
