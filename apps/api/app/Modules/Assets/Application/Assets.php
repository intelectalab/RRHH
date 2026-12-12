<?php

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\AssetStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ACT-1 · Inventario · ACT-2 · Asignación y devolución con acta firmada · ACT-3 · Historial.
 *
 *  - Cada activo tiene un código único (se genera si no se indica) y una etiqueta para imprimir (QR o código de barras).
 *  - ME-34 · Los cambios de estado son acciones; cada uno deja una fila en asset_events (inalterable).
 *  - RN-ACT-01 · Solo un activo «disponible» se asigna. RN-ACT-02 · Un activo no admite dos asignaciones a la vez
 *    (además lo impide la restricción de exclusión de la base).
 *  - RN-ACT-03 · Al asignar se genera el acta de entrega, que firma quien recibe desde su portal (firma simple con
 *    nombre, IP, navegador y huella); el activo figura asignado con el acta «por firmar» hasta entonces.
 *  - RN-ACT-05 · Perder o dar de baja exige motivo y conserva el historial.
 *  - Devolver registra el estado al recibir y el destino (disponible, mantenimiento o baja); el acta de devolución la
 *    firma la persona que entrega.
 */
final class Assets
{
    private M $machine;

    public function __construct(
        private readonly AssetsAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {
        $this->machine = new M;
    }

    // ---------------------------------------------------------------- categorías

    /** @return list<array<string, mixed>> */
    public function categories(): array
    {
        return array_values(DB::table('asset_categories')->whereNull('deleted_at')->orderBy('name')->get()
            ->map(fn (\stdClass $c): array => $this->presentCategory($c))->all());
    }

    /** @return array<string, mixed> */
    public function category(string $id): array
    {
        $c = DB::table('asset_categories')->where('id', $id)->whereNull('deleted_at')->first();
        if ($c === null) {
            throw AssetsAccess::notFound();
        }

        return $this->presentCategory($c);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveCategory(?string $id, array $in): array
    {
        $before = null;
        if ($id !== null) {
            $before = DB::table('asset_categories')->where('id', $id)->whereNull('deleted_at')->first();
            if ($before === null) {
                throw AssetsAccess::notFound();
            }
        }
        $data = [];
        foreach (['code', 'name'] as $f) {
            if (array_key_exists($f, $in) || $id === null) {
                $v = is_string($in[$f] ?? null) ? trim($in[$f]) : '';
                if ($v === '') {
                    throw AssetsAccess::invalid($f, (string) trans('assets.validation.required', ['field' => $f]));
                }
                $data[$f] = mb_substr($v, 0, 120);
            }
        }
        if (array_key_exists('kind', $in) || $id === null) {
            $kind = $in['kind'] ?? null;
            if (! in_array($kind, ['equipment', 'software_license', 'uniform', 'card', 'vehicle', 'other'], true)) {
                throw AssetsAccess::invalid('kind', (string) trans('assets.validation.kind'));
            }
            $data['kind'] = $kind;
        }
        if (array_key_exists('requires_return', $in)) {
            $data['requires_return'] = (bool) $in['requires_return'];
        }
        if (isset($data['code']) && DB::table('asset_categories')->where('code', $data['code'])->whereNull('deleted_at')->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw AssetsAccess::conflict('duplicate_code', (string) trans('assets.validation.duplicate_code'));
        }

        return DB::transaction(function () use ($id, $data, $before): array {
            if ($id === null) {
                $id = (string) DB::table('asset_categories')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $data);
            } elseif ($data !== []) {
                DB::table('asset_categories')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            $this->audit->record($before === null ? 'asset_category.created' : 'asset_category.updated', 'asset_category', $id, $before === null ? null : (array) $before, $data);

            return $this->category($id);
        });
    }

    // ---------------------------------------------------------------- inventario

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('assets as a')->whereNull('a.deleted_at')->select('a.*');
        foreach (['status', 'asset_category_id', 'site_id', 'legal_entity_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where('a.'.$f, $filters[$f]);
            }
        }
        if (isset($filters['employment_id'])) {
            $q->whereExists(fn ($s) => $s->from('asset_assignments as x')->whereColumn('x.asset_id', 'a.id')->where('x.employment_id', $filters['employment_id'])->where('x.status', 'active'));
        }
        if (isset($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $q->where(fn ($w) => $w->where('a.name', 'ilike', $term)->orWhere('a.code', 'ilike', $term)->orWhere('a.serial_number', 'ilike', $term));
        }

        return array_values($q->orderBy('a.code')->limit(1000)->get()->map(fn (\stdClass $a): array => $this->present($a))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $data = $this->validated($in, true);

        return DB::transaction(function () use ($data, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $data['code'] ??= $this->nextCode();
            if (DB::table('assets')->where('code', $data['code'])->whereNull('deleted_at')->exists()) {
                throw AssetsAccess::conflict('duplicate_code', (string) trans('assets.validation.duplicate_code'));
            }
            $id = (string) DB::table('assets')->insertGetId(['tenant_id' => $tenant, 'status' => 'available'] + $data);
            $this->event($id, 'created', null, null, $userId);
            $this->audit->record('asset.created', 'asset', $id, null, $this->auditable($data));
            $this->outbox->record(DomainEventTypes::ASSET_CREATED, 'asset', $id, ['asset_id' => $id, 'code' => (string) $data['code']]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in, string $userId): array
    {
        $a = $this->find($id);
        if ($a->status === 'retired') {
            throw new AyniException('invalid_transition', 409, (string) trans('assets.assets.retired_locked'));
        }
        $data = $this->validated($in, false);
        if (isset($data['code']) && DB::table('assets')->where('code', $data['code'])->where('id', '<>', $id)->whereNull('deleted_at')->exists()) {
            throw AssetsAccess::conflict('duplicate_code', (string) trans('assets.validation.duplicate_code'));
        }

        return DB::transaction(function () use ($id, $a, $data, $userId): array {
            if ($data !== []) {
                DB::table('assets')->where('id', $id)->update($data + ['updated_at' => now()]);
                $this->event($id, 'updated', null, null, $userId);
                $this->audit->record('asset.updated', 'asset', $id, $this->auditable(array_intersect_key((array) $a, $data)), $this->auditable($data));
            }

            return $this->show($id);
        });
    }

    /**
     * Acción de ME-34.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, array $in, string $userId): array
    {
        $a = $this->find($id);
        $next = $this->machine->getNextState((string) $a->status, $action);
        $reason = is_string($in['reason'] ?? null) && trim($in['reason']) !== '' ? mb_substr(trim($in['reason']), 0, 2000) : null;
        $today = CarbonImmutable::now()->toDateString();

        return match ($action) {
            M::ASSIGN => $this->assign($a, $in, $userId),
            M::RETURN => $this->giveBack($a, $in, $userId),
            default => DB::transaction(function () use ($a, $action, $next, $reason, $in, $today, $userId): array {
                if (in_array($action, [M::SEND_TO_MAINTENANCE, M::REPORT_LOST, M::RETIRE], true) && $reason === null) {
                    throw AssetsAccess::invalid('reason', (string) trans('assets.assets.reason_required'));
                }
                $on = $this->date($in['on'] ?? $in['lost_on'] ?? null) ?? $today;
                $active = $this->activeAssignment((string) $a->id);
                if ($active !== null) {
                    // Al enviar a mantenimiento o perder un activo asignado, la asignación se cierra.
                    DB::table('asset_assignments')->where('id', $active->id)->update(['returned_on' => max($on, substr((string) $active->assigned_on, 0, 10)),
                        'status' => $action === M::REPORT_LOST ? 'lost' : 'returned', 'returned_by_user_id' => $userId, 'updated_at' => now()]);
                }
                DB::table('assets')->where('id', $a->id)->update(['status' => $next, 'status_reason' => $reason, 'status_changed_on' => $on, 'updated_at' => now()]);
                $event = ['send_to_maintenance' => 'maintenance_start', 'release' => 'maintenance_end', 'report_lost' => 'lost', 'recover' => 'updated', 'retire' => 'retired'][$action];
                $this->event((string) $a->id, $event, $active?->employment_id, $reason, $userId);
                $this->audit->record('asset.'.$action, 'asset', (string) $a->id, ['status' => (string) $a->status], ['status' => $next], $reason);
                match ($action) {
                    M::SEND_TO_MAINTENANCE => $this->outbox->record(DomainEventTypes::ASSET_SENT_TO_MAINTENANCE, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'reason' => $reason]),
                    M::REPORT_LOST => $this->outbox->record(DomainEventTypes::ASSET_LOST, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'reason' => $reason, 'lost_on' => $on,
                        'employment_id' => $active?->employment_id]),
                    M::RETIRE => $this->outbox->record(DomainEventTypes::ASSET_RETIRED, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'reason' => $reason]),
                    default => $this->outbox->record(DomainEventTypes::ASSET_AVAILABLE, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'from_status' => (string) $a->status]),
                };

                return $this->show((string) $a->id);
            }),
        };
    }

    /**
     * Historial completo: eventos y responsables anteriores (ACT-3).
     *
     * @return array<string, mixed>
     */
    public function history(string $id): array
    {
        $this->find($id);
        $events = DB::table('asset_events as e')->leftJoin('employments as m', 'm.id', '=', 'e.employment_id')->leftJoin('people as p', 'p.id', '=', 'm.person_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')->where('e.asset_id', $id)->orderBy('e.occurred_at')->orderBy('e.id')
            ->get(['e.event', 'e.employment_id', 'e.note', 'e.occurred_at', 'p.first_names', 'p.paternal_surname', 'u.display_name as actor_name']);
        $assignments = DB::table('asset_assignments')->where('asset_id', $id)->orderBy('assigned_on')->get();

        return [
            'events' => array_values($events->map(fn (\stdClass $e): array => ['event' => (string) $e->event, 'employment_id' => $e->employment_id === null ? null : (string) $e->employment_id,
                'person_name' => $e->first_names === null ? null : trim($e->first_names.' '.$e->paternal_surname), 'note' => $e->note, 'actor_name' => $e->actor_name,
                'occurred_at' => CarbonImmutable::parse((string) $e->occurred_at)->toIso8601String()])->all()),
            'assignments' => array_values($assignments->map(fn (\stdClass $s): array => $this->presentAssignment($s))->all()),
        ];
    }

    /**
     * Pestaña Activos de la ficha: lo asignado y su historial.
     *
     * @return list<array<string, mixed>>
     */
    public function ofEmployment(string $employmentId): array
    {
        return array_values(DB::table('asset_assignments as s')->join('assets as a', 'a.id', '=', 's.asset_id')->where('s.employment_id', $employmentId)
            ->orderByRaw("CASE WHEN s.status = 'active' THEN 0 ELSE 1 END")->orderByDesc('s.assigned_on')
            ->get(['s.*'])->map(fn (\stdClass $s): array => $this->presentAssignment($s))->all());
    }

    /**
     * Firma simple del acta de entrega o de devolución por la persona (RN-ACT-03).
     *
     * @param  list<string>  $ownEmployments
     * @return array<string, mixed>
     */
    public function sign(string $assignmentId, string $kind, string $fullName, array $ownEmployments, ?string $ip, ?string $userAgent): array
    {
        $s = DB::table('asset_assignments')->where('id', $assignmentId)->first();
        if ($s === null || ! in_array((string) $s->employment_id, $ownEmployments, true)) {
            throw AssetsAccess::notFound();
        }
        if (! in_array($kind, ['delivery', 'return'], true)) {
            throw AssetsAccess::invalid('kind', (string) trans('assets.assignments.kind_invalid'));
        }
        if (trim($fullName) === '') {
            throw AssetsAccess::invalid('full_name', (string) trans('assets.assignments.full_name_required'));
        }
        $column = $kind === 'delivery' ? 'delivery_signed_at' : 'return_signed_at';
        if ($kind === 'return' && $s->returned_on === null) {
            throw new AyniException('invalid_transition', 409, (string) trans('assets.assignments.not_returned'));
        }
        if ($s->{$column} !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('assets.assignments.already_signed'));
        }
        $at = CarbonImmutable::now();
        $asset = DB::table('assets')->where('id', $s->asset_id)->first(['code', 'name', 'serial_number']);
        $text = (string) trans('assets.assignments.act_text_'.$kind, ['asset' => trim(($asset->code ?? '').' '.($asset->name ?? '')), 'serial' => (string) ($asset->serial_number ?? '—'),
            'date' => substr((string) ($kind === 'delivery' ? $s->assigned_on : $s->returned_on), 0, 10), 'condition' => (string) ($kind === 'delivery' ? ($s->condition_out ?? '—') : ($s->condition_in ?? '—'))]);
        $evidence = ['full_name' => mb_substr(trim($fullName), 0, 200), 'ip' => $ip, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
            'signed_at' => $at->toIso8601String(), 'text' => $text, 'hash' => hash('sha256', implode('|', [$s->id, $kind, $text, trim($fullName), $at->toIso8601String()]))];

        return DB::transaction(function () use ($s, $kind, $column, $at, $evidence): array {
            DB::table('asset_assignments')->where('id', $s->id)->update([$column => $at, ($kind === 'delivery' ? 'delivery_signature' : 'return_signature') => json_encode($evidence), 'updated_at' => now()]);
            $this->audit->record('asset_assignment.signed', 'asset_assignment', (string) $s->id, null, ['kind' => $kind, 'hash' => $evidence['hash']]);

            return $this->presentAssignment(DB::table('asset_assignments')->where('id', $s->id)->first() ?? $s);
        });
    }

    // ---------------------------------------------------------------- asignar y devolver

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function assign(\stdClass $a, array $in, string $userId): array
    {
        $employment = is_string($in['employment_id'] ?? null) ? $in['employment_id'] : '';
        if ($employment === '' || ! $this->access->reaches($userId, 'assets.assets.assign', $employment)) {
            throw AssetsAccess::invalid('employment_id', (string) trans('assets.assignments.employment_invalid'));
        }
        if (! DB::table('employments')->where('id', $employment)->whereIn('status', ['active', 'pending', 'suspended'])->exists()) {
            throw AssetsAccess::invalid('employment_id', (string) trans('assets.assignments.employment_inactive'));
        }
        $on = $this->date($in['assigned_on'] ?? null) ?? CarbonImmutable::now()->toDateString();
        $expected = $this->date($in['expected_return_on'] ?? null);
        if ($expected !== null && $expected < $on) {
            throw AssetsAccess::invalid('expected_return_on', (string) trans('assets.assignments.expected_before'));
        }
        $condition = is_string($in['condition_out'] ?? null) ? mb_substr(trim($in['condition_out']), 0, 1000) : null;

        return DB::transaction(function () use ($a, $employment, $on, $expected, $condition, $userId): array {
            DB::table('assets')->where('id', $a->id)->lockForUpdate()->first();
            if ($this->activeAssignment((string) $a->id) !== null) {
                throw AssetsAccess::conflict('asset_already_assigned', (string) trans('assets.assignments.already_assigned'));
            }
            $assignment = (string) DB::table('asset_assignments')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'asset_id' => $a->id, 'employment_id' => $employment,
                'assigned_on' => $on, 'expected_return_on' => $expected, 'condition_out' => $condition, 'status' => 'active', 'assigned_by_user_id' => $userId]);
            DB::table('assets')->where('id', $a->id)->update(['status' => 'assigned', 'status_reason' => null, 'status_changed_on' => $on, 'updated_at' => now()]);
            $this->event((string) $a->id, 'assigned', $employment, null, $userId);
            $this->audit->record('asset.assigned', 'asset', (string) $a->id, ['status' => (string) $a->status], ['status' => 'assigned', 'employment_id' => $employment, 'assignment_id' => $assignment]);
            $this->outbox->record(DomainEventTypes::ASSET_ASSIGNED, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'assignment_id' => $assignment, 'employment_id' => $employment, 'assigned_on' => $on]);
            $this->notifier->notify('asset.assigned', $this->access->usersOf($employment), ['asset' => trim($a->code.' '.$a->name)], 'asset_assignment', $assignment);

            return $this->show((string) $a->id);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function giveBack(\stdClass $a, array $in, string $userId): array
    {
        $active = $this->activeAssignment((string) $a->id);
        if ($active === null) {
            throw new AyniException('invalid_transition', 409, (string) trans('assets.assignments.no_active'));
        }
        $condition = is_string($in['condition_in'] ?? null) ? trim($in['condition_in']) : '';
        if ($condition === '') {
            throw AssetsAccess::invalid('condition_in', (string) trans('assets.assignments.condition_required'));
        }
        $outcome = $in['outcome'] ?? 'available';
        if (! in_array($outcome, ['available', 'maintenance', 'retired'], true)) {
            throw AssetsAccess::invalid('outcome', (string) trans('assets.assignments.outcome_invalid'));
        }
        $reason = is_string($in['reason'] ?? null) && trim($in['reason']) !== '' ? mb_substr(trim($in['reason']), 0, 2000) : null;
        if ($outcome !== 'available' && $reason === null) {
            throw AssetsAccess::invalid('reason', (string) trans('assets.assets.reason_required'));
        }
        $on = $this->date($in['returned_on'] ?? null) ?? CarbonImmutable::now()->toDateString();
        if ($on < substr((string) $active->assigned_on, 0, 10)) {
            throw AssetsAccess::invalid('returned_on', (string) trans('assets.assignments.returned_before'));
        }

        return DB::transaction(function () use ($a, $active, $condition, $outcome, $reason, $on, $userId): array {
            DB::table('asset_assignments')->where('id', $active->id)->update(['returned_on' => $on, 'condition_in' => mb_substr($condition, 0, 1000), 'status' => $outcome === 'available' ? 'returned' : 'damaged',
                'return_outcome' => $outcome, 'returned_by_user_id' => $userId, 'updated_at' => now()]);
            DB::table('assets')->where('id', $a->id)->update(['status' => $outcome, 'status_reason' => $reason, 'status_changed_on' => $on, 'updated_at' => now()]);
            $this->event((string) $a->id, 'returned', (string) $active->employment_id, $condition, $userId);
            if ($outcome !== 'available') {
                $this->event((string) $a->id, $outcome === 'maintenance' ? 'maintenance_start' : 'retired', null, $reason, $userId);
            }
            $this->audit->record('asset.returned', 'asset', (string) $a->id, ['status' => 'assigned'], ['status' => $outcome, 'condition_in' => $condition], $reason);
            $this->outbox->record(DomainEventTypes::ASSET_RETURNED, 'asset', (string) $a->id, ['asset_id' => (string) $a->id, 'assignment_id' => (string) $active->id,
                'employment_id' => (string) $active->employment_id, 'returned_on' => $on, 'outcome' => $outcome]);

            return $this->show((string) $a->id);
        });
    }

    // ---------------------------------------------------------------- apoyo

    public function find(string $id): \stdClass
    {
        $a = DB::table('assets')->where('id', $id)->whereNull('deleted_at')->first();
        if ($a === null) {
            throw AssetsAccess::notFound();
        }

        return $a;
    }

    private function activeAssignment(string $assetId): ?\stdClass
    {
        return DB::table('asset_assignments')->where('asset_id', $assetId)->where('status', 'active')->whereNull('returned_on')->first();
    }

    private function event(string $assetId, string $event, ?string $employmentId, ?string $note, ?string $userId): void
    {
        DB::table('asset_events')->insert(['tenant_id' => TenancyScope::requireTenant(), 'asset_id' => $assetId, 'event' => $event, 'employment_id' => $employmentId,
            'note' => $note === null ? null : mb_substr($note, 0, 2000), 'actor_user_id' => $userId]);
    }

    private function nextCode(): string
    {
        $n = DB::table('assets')->count() + 1;
        do {
            $code = sprintf('ACT-%06d', $n++);
        } while (DB::table('assets')->where('code', $code)->exists());

        return $code;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function validated(array $in, bool $creating): array
    {
        $out = [];
        if (array_key_exists('code', $in)) {
            $code = is_string($in['code']) ? strtoupper(trim($in['code'])) : '';
            if ($code !== '') {
                $out['code'] = mb_substr($code, 0, 60);
            }
        }
        if (array_key_exists('name', $in) || $creating) {
            $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
            if ($name === '') {
                throw AssetsAccess::invalid('name', (string) trans('assets.validation.required', ['field' => 'name']));
            }
            $out['name'] = mb_substr($name, 0, 200);
        }
        if (array_key_exists('asset_category_id', $in) || $creating) {
            $cat = is_string($in['asset_category_id'] ?? null) ? $in['asset_category_id'] : '';
            if ($cat === '' || ! DB::table('asset_categories')->where('id', $cat)->whereNull('deleted_at')->exists()) {
                throw AssetsAccess::invalid('asset_category_id', (string) trans('assets.validation.category'));
            }
            $out['asset_category_id'] = $cat;
        }
        foreach (['serial_number', 'brand', 'model', 'notes'] as $f) {
            if (array_key_exists($f, $in)) {
                $out[$f] = is_string($in[$f]) && trim($in[$f]) !== '' ? mb_substr(trim($in[$f]), 0, $f === 'notes' ? 2000 : 200) : null;
            }
        }
        foreach (['site_id' => 'sites', 'legal_entity_id' => 'legal_entities'] as $f => $table) {
            if (array_key_exists($f, $in)) {
                $v = is_string($in[$f]) && $in[$f] !== '' ? $in[$f] : null;
                if ($v !== null && ! DB::table($table)->where('id', $v)->exists()) {
                    throw AssetsAccess::invalid($f, (string) trans('assets.validation.reference', ['field' => $f]));
                }
                $out[$f] = $v;
            }
        }
        foreach (['purchased_on', 'warranty_until', 'license_expires_on'] as $f) {
            if (array_key_exists($f, $in)) {
                $out[$f] = $in[$f] === null || $in[$f] === '' ? null : ($this->date($in[$f]) ?? throw AssetsAccess::invalid($f, (string) trans('assets.validation.date')));
            }
        }
        if (array_key_exists('purchase_value', $in)) {
            $v = $in['purchase_value'];
            if ($v === null) {
                $out['purchase_value'] = null;
                $out['currency'] = null;
            } else {
                if (! is_array($v) || ! is_scalar($v['amount'] ?? null) || ! is_numeric((string) $v['amount']) || BigDecimal::of((string) $v['amount'])->isNegative()
                    || ! is_string($v['currency'] ?? null) || preg_match('/^[A-Z]{3}$/', $v['currency']) !== 1) {
                    throw AssetsAccess::invalid('purchase_value', (string) trans('assets.validation.money'));
                }
                $out['purchase_value'] = (string) BigDecimal::of((string) $v['amount'])->toScale(2);
                $out['currency'] = $v['currency'];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        unset($data['purchase_value']); // El valor es dato sensible: la auditoría registra solo que cambió.

        return $data;
    }

    private function date(mixed $v): ?string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            return null;
        }

        return $v;
    }

    /** @return array<string, mixed> */
    private function presentCategory(\stdClass $c): array
    {
        return ['id' => (string) $c->id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'kind' => (string) $c->kind, 'requires_return' => (bool) $c->requires_return,
            'assets_count' => DB::table('assets')->where('asset_category_id', $c->id)->whereNull('deleted_at')->count()];
    }

    /** @return array<string, mixed> */
    public function present(\stdClass $a): array
    {
        $cat = DB::table('asset_categories')->where('id', $a->asset_category_id)->first(['name', 'kind']);
        $active = $this->activeAssignment((string) $a->id);

        return array_filter([
            'id' => (string) $a->id, 'code' => (string) $a->code, 'label' => 'GESTIA-ACT:'.$a->code, 'name' => (string) $a->name,
            'asset_category_id' => (string) $a->asset_category_id, 'category_name' => $cat?->name, 'category_kind' => $cat?->kind,
            'serial_number' => $a->serial_number, 'brand' => $a->brand, 'model' => $a->model, 'status' => (string) $a->status,
            'site_id' => $a->site_id === null ? null : (string) $a->site_id, 'site_name' => $a->site_id === null ? null : DB::table('sites')->where('id', $a->site_id)->value('name'),
            'legal_entity_id' => $a->legal_entity_id === null ? null : (string) $a->legal_entity_id,
            'purchased_on' => $a->purchased_on === null ? null : substr((string) $a->purchased_on, 0, 10),
            'purchase_value' => $a->purchase_value === null ? null : ['amount' => (string) BigDecimal::of((string) $a->purchase_value)->toScale(2), 'currency' => (string) ($a->currency ?? 'PEN')],
            'warranty_until' => $a->warranty_until === null ? null : substr((string) $a->warranty_until, 0, 10),
            'license_expires_on' => $a->license_expires_on === null ? null : substr((string) $a->license_expires_on, 0, 10),
            'notes' => $a->notes, 'status_reason' => $a->status_reason, 'status_changed_on' => $a->status_changed_on === null ? null : substr((string) $a->status_changed_on, 0, 10),
            'current_assignment' => $active === null ? null : $this->presentAssignment($active),
            'allowed_actions' => array_values(array_map(fn (string $x): string => str_replace('_', '-', $x), $this->machine->allowedActions((string) $a->status))),
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    public function presentAssignment(\stdClass $s): array
    {
        $person = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $s->employment_id)->first(['p.first_names', 'p.paternal_surname', 'e.employee_code']);
        $asset = DB::table('assets')->where('id', $s->asset_id)->first(['code', 'name', 'serial_number']);

        return [
            'id' => (string) $s->id, 'asset_id' => (string) $s->asset_id, 'asset_code' => $asset?->code, 'asset_name' => $asset?->name, 'serial_number' => $asset?->serial_number,
            'employment_id' => (string) $s->employment_id, 'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname),
            'employee_code' => $person?->employee_code, 'assigned_on' => substr((string) $s->assigned_on, 0, 10),
            'expected_return_on' => $s->expected_return_on === null ? null : substr((string) $s->expected_return_on, 0, 10),
            'returned_on' => $s->returned_on === null ? null : substr((string) $s->returned_on, 0, 10), 'condition_out' => $s->condition_out, 'condition_in' => $s->condition_in,
            'status' => (string) $s->status, 'return_outcome' => $s->return_outcome,
            'delivery_signed_at' => $s->delivery_signed_at === null ? null : CarbonImmutable::parse((string) $s->delivery_signed_at)->toIso8601String(),
            'return_signed_at' => $s->return_signed_at === null ? null : CarbonImmutable::parse((string) $s->return_signed_at)->toIso8601String(),
            'pending_signature' => $s->delivery_signed_at === null ? 'delivery' : ($s->returned_on !== null && $s->return_signed_at === null ? 'return' : null),
        ];
    }
}
