<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Privacy\LegalHolds;
use App\Shared\Privacy\RetentionRegistry;
use App\Shared\Privacy\RetentionTarget;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PRI-6 · Políticas de retención, bloqueo y supresión.
 *
 * - Cada política apunta a un tipo de dato que declara su módulo (RetentionRegistry) y anonimiza o borra solo lo que
 *   ese módulo permite: nunca se borran físicamente datos laborales (planilla, asistencia, SST, auditoría).
 * - Primero se simula (qué registros vencieron y cuáles quedan retenidos por litigio); la aprobación ejecuta la
 *   simulación del mismo día y deja otra corrida con su informe. retention_runs es de solo inserción.
 * - Una retención por litigio vigente suspende el borrado de la persona o del registro retenido.
 * - Las políticas que no piden aprobación las ejecuta el barrido diario y también dejan su informe.
 */
final class Retention
{
    public function __construct(
        private readonly RetentionRegistry $registry,
        private readonly LegalHolds $holds,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    // ---------- Tipos y políticas ----------

    /** @return list<array<string, mixed>> */
    public function types(): array
    {
        return array_values(array_map(fn (RetentionTarget $t): array => ['code' => $t->type(), 'name' => (string) trans('privacy.retention.types.'.$t->type()),
            'actions' => $t->actions(), 'start_event' => $t->startEvent()], $this->registry->all()));
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function policies(array $filters): array
    {
        $q = DB::table('retention_policies')->whereNull('deleted_at');
        foreach (['status', 'entity_type'] as $f) {
            if (($filters[$f] ?? '') !== '') {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderBy('name')->get()->map(fn (\stdClass $p): array => $this->presentPolicy($p))->all());
    }

    /** @return array<string, mixed> */
    public function policy(string $id): array
    {
        return $this->presentPolicy($this->findPolicy($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createPolicy(array $input): array
    {
        $code = (string) S::text($input, 'code', true, 60);
        if (! preg_match('/^[a-z0-9_]+$/', $code)) {
            throw Access::invalid('code', (string) trans('privacy.errors.code_format'));
        }
        if (DB::table('retention_policies')->whereNull('deleted_at')->where('code', $code)->exists()) {
            throw Access::invalid('code', (string) trans('privacy.errors.code_taken'));
        }
        $values = $this->policyValues($input) + ['code' => $code];
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('retention_policies')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $values);
            $this->audit->record('privacy.retention_policy_created', 'RetentionPolicy', $id, null, $values);

            return $id;
        });

        return $this->policy($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updatePolicy(string $id, array $input): array
    {
        $p = $this->findPolicy($id);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.policy_retired'));
        }
        $merged = array_merge(['name' => $p->name, 'entity_type' => $p->entity_type, 'data_category' => $p->data_category,
            'retention_years' => (string) $p->retention_years, 'retention_parameter_code' => $p->retention_parameter_code, 'start_event' => $p->start_event,
            'action' => $p->action, 'jurisdiction' => $p->jurisdiction, 'legal_basis' => $p->legal_basis, 'requires_approval' => (bool) $p->requires_approval], $input);
        $values = $this->policyValues($merged);
        DB::transaction(function () use ($id, $p, $values): void {
            DB::table('retention_policies')->where('id', $id)->update($values);
            $this->audit->record('privacy.retention_policy_updated', 'RetentionPolicy', $id, (array) $p, $values);
        });

        return $this->policy($id);
    }

    /** @return array<string, mixed> */
    public function retire(string $id): array
    {
        $p = $this->findPolicy($id);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.policy_retired'));
        }
        DB::transaction(function () use ($id): void {
            DB::table('retention_policies')->where('id', $id)->update(['status' => 'retired']);
            $this->audit->record('privacy.retention_policy_retired', 'RetentionPolicy', $id, ['status' => 'active'], ['status' => 'retired']);
        });

        return $this->policy($id);
    }

    // ---------- Simulación, aprobación e informes ----------

    /** @return array<string, mixed> */
    public function simulate(?string $userId, string $policyId): array
    {
        $p = $this->findPolicy($policyId);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.policy_retired'));
        }
        [$target, $cutoff] = $this->targetAndCutoff($p);
        $today = CarbonImmutable::now()->startOfDay();
        [$eligible, $held] = $this->split($target->due($cutoff, $today, 1000), $target->type());
        $summary = ['cutoff' => $cutoff->toDateString(), 'eligible' => count($eligible), 'held' => count($held),
            'items' => array_slice($eligible, 0, 200), 'held_items' => array_slice($held, 0, 200), 'ids' => array_column($eligible, 'id')];
        $id = DB::transaction(function () use ($p, $userId, $summary): string {
            $id = (string) DB::table('retention_runs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'retention_policy_id' => $p->id,
                'executed_at' => now(), 'action' => $p->action, 'affected_count' => $summary['eligible'], 'dry_run' => true,
                'executed_by_user_id' => $userId, 'summary' => json_encode($summary, JSON_THROW_ON_ERROR)]);
            $this->audit->record('privacy.retention_simulated', 'RetentionRun', $id, null, ['policy' => $p->code, 'eligible' => $summary['eligible'], 'held' => $summary['held']]);

            return $id;
        });

        return $this->run($id);
    }

    /**
     * Ejecuta una simulación del día: vuelve a comprobar cada registro (puede haber cambiado o quedado retenido) y
     * aplica la acción solo a los que siguen vencidos y sin retención.
     *
     * @return array<string, mixed>
     */
    public function approve(?string $userId, string $runId): array
    {
        $sim = $this->findRun($runId);
        if (! (bool) $sim->dry_run || DB::table('retention_runs')->where('simulation_run_id', $runId)->exists()) {
            throw new InvalidTransitionException('executed', [], (string) trans('privacy.errors.run_already_executed'));
        }
        if (substr((string) $sim->executed_at, 0, 10) !== LocalDate::string()) {
            throw new InvalidTransitionException('stale', [], (string) trans('privacy.errors.simulation_stale'));
        }
        $p = $this->findPolicy((string) $sim->retention_policy_id);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.policy_retired'));
        }
        [$target, $cutoff] = $this->targetAndCutoff($p);
        $simulated = (array) (json_decode((string) $sim->summary, true)['ids'] ?? []);
        [$eligible, $held] = $this->split($target->due($cutoff, CarbonImmutable::now()->startOfDay(), 1000), $target->type());
        $applied = $skipped = [];
        foreach ($eligible as $item) {
            if (! in_array($item['id'], $simulated, true)) {
                continue;
            }
            $ok = DB::transaction(fn (): bool => $target->apply($item['id'], (string) $p->action, 'retention_policy:'.$p->code));
            $ok ? $applied[] = $item : $skipped[] = $item;
        }
        $summary = ['cutoff' => $cutoff->toDateString(), 'applied' => count($applied), 'skipped' => count($skipped), 'held' => count($held),
            'items' => array_slice($applied, 0, 500), 'skipped_items' => array_slice($skipped, 0, 200), 'held_items' => array_slice($held, 0, 200)];
        $id = DB::transaction(function () use ($p, $userId, $runId, $summary): string {
            $id = (string) DB::table('retention_runs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'retention_policy_id' => $p->id,
                'executed_at' => now(), 'action' => $p->action, 'affected_count' => $summary['applied'], 'dry_run' => false,
                'executed_by_user_id' => $userId, 'approved_by_user_id' => $userId, 'simulation_run_id' => $runId,
                'summary' => json_encode($summary, JSON_THROW_ON_ERROR)]);
            $this->audit->record('privacy.retention_executed', 'RetentionRun', $id, null, ['policy' => $p->code, 'applied' => $summary['applied'], 'held' => $summary['held']]);
            $this->outbox->record(DomainEventTypes::PRIVACY_RETENTION_BATCH_EXECUTED, 'retention_run', $id, ['run_id' => $id, 'policy_id' => (string) $p->id,
                'affected_count' => $summary['applied']]);

            return $id;
        });

        return $this->run($id);
    }

    /** Barrido diario: ejecuta las políticas activas que no piden aprobación. Devuelve cuántos registros tocó. */
    public function runAutomatic(): int
    {
        $total = 0;
        foreach (DB::table('retention_policies')->whereNull('deleted_at')->where('status', 'active')->where('requires_approval', false)->pluck('id') as $id) {
            if ($this->registry->get((string) DB::table('retention_policies')->where('id', $id)->value('entity_type')) === null) {
                continue;
            }
            $sim = $this->simulate(null, (string) $id);
            $total += (int) $this->approve(null, (string) $sim['id'])['affected_count'];
        }

        return $total;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function runs(array $filters): array
    {
        $q = $this->runBase();
        if (($filters['retention_policy_id'] ?? '') !== '') {
            $q->where('r.retention_policy_id', $filters['retention_policy_id']);
        }
        if (($filters['dry_run'] ?? '') !== '') {
            $q->where('r.dry_run', $filters['dry_run'] === 'true');
        }

        return array_values($q->orderByDesc('r.executed_at')->limit(200)->get()->map(fn (\stdClass $r): array => $this->presentRun($r, false))->all());
    }

    /** @return array<string, mixed> */
    public function run(string $id): array
    {
        $r = $this->runBase()->where('r.id', $id)->first();
        if ($r === null) {
            throw Access::notFound();
        }

        return $this->presentRun($r, true);
    }

    // ---------- Retenciones por litigio ----------

    /** @return list<array<string, mixed>> */
    public function holds(): array
    {
        return array_values(DB::table('legal_holds')->whereNull('deleted_at')->orderByRaw('released_on IS NULL DESC')->orderByDesc('starts_on')->get()
            ->map(fn (\stdClass $h): array => $this->presentHold($h))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createHold(string $userId, array $input): array
    {
        $person = S::uuid($input, 'person_id');
        $entityType = S::choice($input, 'entity_type', array_keys($this->registry->all()));
        $entityId = S::uuid($input, 'entity_id');
        if ($person === null && ($entityType === null || $entityId === null)) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.hold_subject'));
        }
        if ($person !== null && ! DB::table('people')->where('id', $person)->exists()) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.person'));
        }
        $values = ['name' => (string) S::text($input, 'name', true, 200), 'reason' => (string) S::text($input, 'reason', true, 2000), 'person_id' => $person,
            'entity_type' => $entityType, 'entity_id' => $entityId, 'starts_on' => S::dateInput($input, 'starts_on') ?? LocalDate::string(),
            'created_by_user_id' => $userId];
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('legal_holds')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $values);
            $this->audit->record('privacy.legal_hold_created', 'LegalHold', $id, null, $values);

            return $id;
        });

        return $this->presentHold($this->findHold($id));
    }

    /** @return array<string, mixed> */
    public function releaseHold(string $id, ?string $reason): array
    {
        $h = $this->findHold($id);
        if ($h->released_on !== null) {
            throw new InvalidTransitionException('released', [], (string) trans('privacy.errors.hold_released'));
        }
        DB::transaction(function () use ($id, $reason): void {
            DB::table('legal_holds')->where('id', $id)->update(['released_on' => LocalDate::string()]);
            $this->audit->record('privacy.legal_hold_released', 'LegalHold', $id, null, ['released_on' => LocalDate::string()], $reason);
        });

        return $this->presentHold($this->findHold($id));
    }

    // ---------- Anonimización a pedido ----------

    /** @return array<string, mixed> */
    public function anonymizePerson(string $personId, ?string $reason): array
    {
        if (! DB::table('people')->where('id', $personId)->whereNull('deleted_at')->exists()) {
            throw Access::notFound();
        }
        if (DB::table('employments')->where('person_id', $personId)->whereNull('deleted_at')->whereNotIn('status', ['terminated', 'cancelled'])->exists()) {
            throw Access::conflict('person_active', (string) trans('privacy.errors.person_active'));
        }
        if ($this->holds->isHeld($personId)) {
            throw Access::conflict('legal_hold', (string) trans('privacy.errors.legal_hold'));
        }
        $target = $this->registry->get('former_employee_contact');
        if ($target === null) {
            throw Access::notFound();
        }
        $ok = DB::transaction(fn (): bool => $target->apply($personId, 'anonymize', 'request:'.($reason ?? '')));
        if (! $ok) {
            throw Access::conflict('already_anonymized', (string) trans('privacy.errors.already_anonymized'));
        }

        return ['person_id' => $personId, 'anonymized' => true, 'anonymized_at' => now()->toIso8601String()];
    }

    // ---------- Internos ----------

    /**
     * @param  list<array{id: string, person_id: string|null, label: string}>  $items
     * @return array{0: list<array{id: string, person_id: string|null, label: string}>, 1: list<array{id: string, person_id: string|null, label: string}>}
     */
    private function split(array $items, string $type): array
    {
        $keys = $this->holds->heldKeys();
        $eligible = $held = [];
        foreach ($items as $item) {
            $isHeld = ($item['person_id'] !== null && in_array($item['person_id'], $keys['people'], true))
                || in_array($type.':'.$item['id'], $keys['entities'], true);
            $isHeld ? $held[] = $item : $eligible[] = $item;
        }

        return [$eligible, $held];
    }

    /** @return array{0: RetentionTarget, 1: CarbonImmutable} */
    private function targetAndCutoff(\stdClass $p): array
    {
        $target = $this->registry->get((string) $p->entity_type);
        if ($target === null) {
            throw Access::invalid('entity_type', (string) trans('privacy.errors.retention_type'));
        }
        $years = (string) $p->retention_years;
        if ($p->retention_parameter_code !== null) {
            $value = $this->parameters->value((string) $p->retention_parameter_code);
            $years = is_numeric($value) ? (string) $value : $years;
        }
        $months = (int) round((float) $years * 12);

        return [$target, CarbonImmutable::now()->startOfDay()->subMonths($months)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function policyValues(array $input): array
    {
        $type = (string) S::choice($input, 'entity_type', array_keys($this->registry->all()), true);
        $target = $this->registry->get($type);
        $action = (string) S::choice($input, 'action', ['delete', 'anonymize', 'archive'], true);
        if ($target !== null && ! in_array($action, $target->actions(), true)) {
            throw Access::invalid('action', (string) trans('privacy.errors.retention_action'));
        }
        $years = $input['retention_years'] ?? null;
        if (! is_numeric($years) || (float) $years <= 0 || (float) $years > 100) {
            throw Access::invalid('retention_years', (string) trans('privacy.errors.invalid', ['field' => 'retention_years']));
        }
        $param = S::text($input, 'retention_parameter_code', false, 100);
        if ($param !== null && ! DB::table('parameter_definitions')->where('code', $param)->exists()) {
            throw Access::invalid('retention_parameter_code', (string) trans('privacy.errors.parameter'));
        }

        return ['name' => (string) S::text($input, 'name', true, 200), 'entity_type' => $type, 'data_category' => S::text($input, 'data_category', false, 60),
            'retention_years' => number_format((float) $years, 2, '.', ''), 'retention_parameter_code' => $param,
            'start_event' => S::choice($input, 'start_event', ['creation', 'termination', 'closing', 'last_activity']) ?? $target?->startEvent() ?? 'creation',
            'action' => $action, 'jurisdiction' => S::text($input, 'jurisdiction', false, 10), 'legal_basis' => S::text($input, 'legal_basis', false, 500),
            'requires_approval' => S::bool($input, 'requires_approval', true)];
    }

    private function findPolicy(string $id): \stdClass
    {
        $p = DB::table('retention_policies')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw Access::notFound();
        }

        return $p;
    }

    private function findRun(string $id): \stdClass
    {
        $r = DB::table('retention_runs')->where('id', $id)->first();
        if ($r === null) {
            throw Access::notFound();
        }

        return $r;
    }

    private function findHold(string $id): \stdClass
    {
        $h = DB::table('legal_holds')->where('id', $id)->whereNull('deleted_at')->first();
        if ($h === null) {
            throw Access::notFound();
        }

        return $h;
    }

    private function runBase(): Builder
    {
        return DB::table('retention_runs AS r')->join('retention_policies AS p', 'p.id', '=', 'r.retention_policy_id')
            ->select('r.*', 'p.code AS policy_code', 'p.name AS policy_name', 'p.entity_type');
    }

    /** @return array<string, mixed> */
    private function presentPolicy(\stdClass $p): array
    {
        $last = DB::table('retention_runs')->where('retention_policy_id', $p->id)->orderByDesc('executed_at')->first();

        return ['id' => (string) $p->id, 'code' => $p->code, 'name' => $p->name, 'entity_type' => $p->entity_type, 'data_category' => $p->data_category,
            'retention_years' => (float) $p->retention_years, 'retention_parameter_code' => $p->retention_parameter_code, 'start_event' => $p->start_event,
            'action' => $p->action, 'jurisdiction' => $p->jurisdiction, 'legal_basis' => $p->legal_basis, 'status' => $p->status,
            'requires_approval' => (bool) $p->requires_approval,
            'last_run' => $last === null ? null : ['id' => (string) $last->id, 'executed_at' => S::iso($last->executed_at), 'dry_run' => (bool) $last->dry_run,
                'affected_count' => (int) $last->affected_count],
            'allowed_actions' => $p->status === 'active' ? ['simulate', 'retire'] : [],
            'created_at' => S::iso($p->created_at), 'updated_at' => S::iso($p->updated_at)];
    }

    /** @return array<string, mixed> */
    private function presentRun(\stdClass $r, bool $full): array
    {
        $summary = json_decode((string) ($r->summary ?? '{}'), true);
        unset($summary['ids']);
        $executed = (bool) $r->dry_run ? DB::table('retention_runs')->where('simulation_run_id', $r->id)->value('id') : null;
        $out = ['id' => (string) $r->id, 'retention_policy_id' => (string) $r->retention_policy_id, 'policy_code' => $r->policy_code,
            'policy_name' => $r->policy_name, 'entity_type' => $r->entity_type, 'executed_at' => S::iso($r->executed_at), 'action' => $r->action,
            'affected_count' => (int) $r->affected_count, 'dry_run' => (bool) $r->dry_run,
            'executed_by_user_id' => $r->executed_by_user_id === null ? null : (string) $r->executed_by_user_id,
            'approved_by_user_id' => $r->approved_by_user_id === null ? null : (string) $r->approved_by_user_id,
            'simulation_run_id' => $r->simulation_run_id === null ? null : (string) $r->simulation_run_id,
            'execution_run_id' => $executed === null ? null : (string) $executed,
            'allowed_actions' => (bool) $r->dry_run && $executed === null && substr((string) $r->executed_at, 0, 10) === LocalDate::string() ? ['approve'] : []];
        if ($full) {
            $out['summary'] = $summary;
        } else {
            $out['summary'] = array_intersect_key(is_array($summary) ? $summary : [], array_flip(['cutoff', 'eligible', 'applied', 'skipped', 'held']));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function presentHold(\stdClass $h): array
    {
        $today = LocalDate::string();

        return ['id' => (string) $h->id, 'name' => $h->name, 'reason' => $h->reason, 'person_id' => $h->person_id === null ? null : (string) $h->person_id,
            'entity_type' => $h->entity_type, 'entity_id' => $h->entity_id === null ? null : (string) $h->entity_id, 'starts_on' => S::date($h->starts_on),
            'released_on' => S::date($h->released_on), 'active' => S::date($h->starts_on) <= $today && ($h->released_on === null || S::date($h->released_on) > $today),
            'allowed_actions' => $h->released_on === null ? ['release'] : [], 'created_at' => S::iso($h->created_at), 'updated_at' => S::iso($h->updated_at)];
    }
}
