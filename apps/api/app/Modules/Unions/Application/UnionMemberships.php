<?php

namespace App\Modules\Unions\Application;

use App\Modules\Unions\Application\UnionAccess as Access;
use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\DataScope;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SIN-1 · Afiliación sindical con vigencia (dato sensible: unions.memberships.view, registro de accesos al leerla).
 *
 * Cambiar la autorización de descuento o la representación desde una fecha cierra la fila vigente el día anterior e
 * inserta otra (nada se sobrescribe); la desafiliación cierra la fila con su fecha y motivo, y desde ahí cesa la cuota
 * (RN-SIN-02). Un trabajador puede estar afiliado a dos sindicatos, nunca dos veces al mismo en fechas que se cruzan
 * (restricción de exclusión). Los eventos no llevan el sindicato (RN-SIN-03): solo la relación y la fecha.
 */
final class UnionMemberships
{
    public function __construct(
        private readonly Access $access,
        private readonly DataScope $scope,
        private readonly UnionLeaves $leaves,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->scoped($userId, 'unions.memberships.view');
        foreach (['union_id' => 'm.union_id', 'employment_id' => 'm.employment_id'] as $f => $col) {
            if (is_string($filters[$f] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $filters[$f]) === 1) {
                $q->where($col, $filters[$f]);
            }
        }
        if (($filters['current'] ?? null) === 'true' || ($filters['current'] ?? null) === true) {
            $today = LocalDate::string();
            $q->where('m.valid_from', '<=', $today)->where(fn ($w) => $w->whereNull('m.valid_to')->orWhere('m.valid_to', '>=', $today));
        }

        return array_values($q->orderBy('n.name')->orderBy('p.paternal_surname')->orderByDesc('m.valid_from')->get()->map(fn (\stdClass $m): array => $this->present($m))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id, 'unions.memberships.view'));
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
        if (! $this->access->reachesEntity($userId, 'unions.memberships.create', (string) $union->legal_entity_id)) {
            throw Access::notFound();
        }
        if ((string) $union->status !== 'active') {
            throw Access::conflict('union_archived', (string) trans('unions.errors.archived'));
        }
        $employmentId = is_string($input['employment_id'] ?? null) ? $input['employment_id'] : '';
        $employment = $employmentId === '' ? null : DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->first(['id', 'legal_entity_id', 'hire_date', 'termination_date']);
        if ($employment === null || (string) $employment->legal_entity_id !== (string) $union->legal_entity_id) {
            throw Access::invalid('employment_id', (string) trans('unions.errors.employment'));
        }
        if (! $this->access->reachesEmployments($userId, 'unions.memberships.create', [$employmentId])) {
            throw Access::notFound();
        }
        $from = $this->date($input['valid_from'] ?? null, 'valid_from');
        if ($from < (string) $employment->hire_date || ($employment->termination_date !== null && $from > (string) $employment->termination_date)) {
            throw Access::invalid('valid_from', (string) trans('unions.errors.outside_employment'));
        }
        $values = $this->attributes($input);
        $this->overlapGuard($unionId, $employmentId, $from, null, null);
        $id = DB::transaction(function () use ($unionId, $employmentId, $from, $values): string {
            $id = (string) DB::table('union_memberships')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'union_id' => $unionId,
                'employment_id' => $employmentId, 'valid_from' => $from] + $values);
            $this->outbox->record(DomainEventTypes::UNION_MEMBERSHIP_STARTED, 'union_membership', $id, ['membership_id' => $id, 'employment_id' => $employmentId, 'valid_from' => $from]);
            $this->audit->record('unions.membership_created', 'UnionMembership', $id, null, ['valid_from' => $from] + $values);

            return $id;
        });
        $this->leaves->ensure($employmentId, (int) substr(max($from, LocalDate::string()), 0, 4));

        return $this->show($userId, $id);
    }

    /**
     * Cambio desde una fecha (effective_on) o desafiliación (valid_to con end_reason).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $m = $this->find($userId, $id, 'unions.memberships.update');
        if ($m->valid_to !== null) {
            throw Access::conflict('membership_ended', (string) trans('unions.errors.ended'));
        }
        if (array_key_exists('valid_to', $input)) {
            return $this->end($userId, $m, $input);
        }
        $values = $this->attributes(array_merge(['is_representative' => $m->is_representative, 'representative_role' => $m->representative_role,
            'dues_authorized' => $m->dues_authorized, 'authorization_document_id' => $m->authorization_document_id], $input));
        $effective = $this->date($input['effective_on'] ?? LocalDate::string(), 'effective_on');
        if ($effective < (string) $m->valid_from) {
            throw Access::invalid('effective_on', (string) trans('unions.errors.effective_before'));
        }
        $newId = DB::transaction(function () use ($m, $values, $effective): string {
            if ($effective === (string) $m->valid_from) {
                // Corrección del mismo día de inicio: la fila aún no tiene historia propia.
                DB::table('union_memberships')->where('id', $m->id)->update($values);
                $this->audit->record('unions.membership_corrected', 'UnionMembership', (string) $m->id, $this->snapshot($m), $values);

                return (string) $m->id;
            }
            DB::table('union_memberships')->where('id', $m->id)->update(['valid_to' => CarbonImmutable::parse($effective)->subDay()->toDateString(), 'end_reason' => 'changed']);
            $newId = (string) DB::table('union_memberships')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'union_id' => $m->union_id,
                'employment_id' => $m->employment_id, 'valid_from' => $effective] + $values);
            $this->audit->record('unions.membership_changed', 'UnionMembership', $newId, $this->snapshot($m), ['valid_from' => $effective] + $values);

            return $newId;
        });
        $this->leaves->ensure((string) $m->employment_id, (int) substr(max($effective, LocalDate::string()), 0, 4));

        return $this->show($userId, $newId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function end(string $userId, \stdClass $m, array $input): array
    {
        $to = $this->date($input['valid_to'], 'valid_to');
        if ($to < (string) $m->valid_from) {
            throw Access::invalid('valid_to', (string) trans('unions.errors.effective_before'));
        }
        $reason = is_string($input['end_reason'] ?? null) ? trim($input['end_reason']) : '';
        if ($reason === '') {
            throw Access::invalid('end_reason', (string) trans('unions.errors.end_reason'));
        }
        DB::transaction(function () use ($m, $to, $reason): void {
            DB::table('union_memberships')->where('id', $m->id)->update(['valid_to' => $to, 'end_reason' => mb_substr($reason, 0, 500)]);
            $this->outbox->record(DomainEventTypes::UNION_MEMBERSHIP_ENDED, 'union_membership', (string) $m->id,
                ['membership_id' => (string) $m->id, 'employment_id' => (string) $m->employment_id, 'valid_to' => $to]);
            $this->audit->record('unions.membership_ended', 'UnionMembership', (string) $m->id, ['valid_to' => null], ['valid_to' => $to, 'end_reason' => $reason]);
        });

        return $this->show($userId, (string) $m->id);
    }

    /**
     * Cierre automático por cese (employee.terminated): la afiliación termina con la relación.
     */
    public function closeForTermination(string $employmentId, string $date): int
    {
        $open = DB::table('union_memberships')->where('employment_id', $employmentId)->whereNull('deleted_at')->whereNull('valid_to')->get(['id', 'valid_from']);
        $n = 0;
        foreach ($open as $m) {
            $to = max($date, (string) $m->valid_from);
            DB::transaction(function () use ($m, $to, $employmentId): void {
                DB::table('union_memberships')->where('id', $m->id)->update(['valid_to' => $to, 'end_reason' => 'termination']);
                $this->outbox->record(DomainEventTypes::UNION_MEMBERSHIP_ENDED, 'union_membership', (string) $m->id,
                    ['membership_id' => (string) $m->id, 'employment_id' => $employmentId, 'valid_to' => $to]);
            });
            $n++;
        }

        return $n;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function attributes(array $in): array
    {
        $authorized = filter_var($in['dues_authorized'] ?? false, FILTER_VALIDATE_BOOL);
        $doc = $in['authorization_document_id'] ?? null;
        if ($doc !== null && (! is_string($doc) || ! DB::table('documents')->where('id', $doc)->whereNull('deleted_at')->exists())) {
            throw Access::invalid('authorization_document_id', (string) trans('unions.errors.authorization'));
        }
        if ($authorized && $doc === null) {
            throw Access::invalid('authorization_document_id', (string) trans('unions.errors.authorization'));
        }
        $rep = filter_var($in['is_representative'] ?? false, FILTER_VALIDATE_BOOL);
        $role = is_string($in['representative_role'] ?? null) && trim($in['representative_role']) !== '' ? mb_substr(trim($in['representative_role']), 0, 120) : null;

        return ['dues_authorized' => $authorized, 'authorization_document_id' => $doc, 'is_representative' => $rep, 'representative_role' => $rep ? $role : null];
    }

    private function overlapGuard(string $unionId, string $employmentId, string $from, ?string $to, ?string $except): void
    {
        $q = DB::table('union_memberships')->where('union_id', $unionId)->where('employment_id', $employmentId)->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $from));
        if ($to !== null) {
            $q->where('valid_from', '<=', $to);
        }
        if ($except !== null) {
            $q->where('id', '<>', $except);
        }
        if ($q->exists()) {
            throw Access::conflict('membership_overlap', (string) trans('unions.errors.overlap'));
        }
    }

    private function date(mixed $v, string $field): string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw Access::invalid($field, (string) trans('unions.errors.date'));
        }

        return $v;
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $m = $this->scoped($userId, $permission)->where('m.id', $id)->first();
        if ($m === null) {
            throw Access::notFound();
        }

        return $m;
    }

    private function scoped(string $userId, string $permission): Builder
    {
        $q = DB::table('union_memberships as m')->join('unions as n', 'n.id', '=', 'm.union_id')->join('employments as e', 'e.id', '=', 'm.employment_id')
            ->join('people as p', 'p.id', '=', 'e.person_id')->whereNull('m.deleted_at')
            ->whereIn('n.legal_entity_id', $this->access->has($userId, $permission) ? ($this->access->entities($userId, $permission) ?: ['00000000-0000-0000-0000-000000000000']) : ['00000000-0000-0000-0000-000000000000'])
            ->select(['m.*', 'n.name as union_name', 'n.legal_entity_id', 'e.person_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname']);
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $q->whereRaw("m.employment_id IN ({$sql})", $bindings);
        }

        return $q;
    }

    /** @return array<string, mixed> */
    private function snapshot(\stdClass $m): array
    {
        return ['dues_authorized' => (bool) $m->dues_authorized, 'authorization_document_id' => $m->authorization_document_id,
            'is_representative' => (bool) $m->is_representative, 'representative_role' => $m->representative_role, 'valid_from' => (string) $m->valid_from];
    }

    /** @return array<string, mixed> */
    public function present(\stdClass $m): array
    {
        $today = LocalDate::string();
        $state = (string) $m->valid_from > $today ? 'future' : ($m->valid_to !== null && (string) $m->valid_to < $today ? 'ended' : 'current');

        return ['id' => (string) $m->id, 'union_id' => (string) $m->union_id, 'union_name' => (string) $m->union_name, 'employment_id' => (string) $m->employment_id,
            'person_id' => (string) $m->person_id, 'employee_code' => $m->employee_code, 'employee_name' => trim(((string) $m->first_names).' '.((string) $m->paternal_surname)),
            'is_representative' => (bool) $m->is_representative, 'representative_role' => $m->representative_role, 'dues_authorized' => (bool) $m->dues_authorized,
            'authorization_document_id' => $m->authorization_document_id, 'valid_from' => (string) $m->valid_from, 'valid_to' => $m->valid_to,
            'end_reason' => $m->end_reason, 'state' => $state];
    }
}
