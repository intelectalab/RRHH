<?php

namespace App\Modules\Recruiting\Application;

use App\Modules\Recruiting\Domain\JobRequisitionStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Organization\PositionOccupancy;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use App\Shared\Workflow\ApprovalRequests;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-1 · ATS-2 · Vacantes (ME-05).
 *
 * - Se crea desde una posición aprobada o vacante con un cupo libre (contrato PositionOccupancy); con la política
 *   «contratar solo contra posición» (posiciones.contratar_solo_con_posicion, RN-ATS-01) no se crea sin posición.
 *   Una posición tiene a lo sumo una vacante abierta. Puesto, unidad, sede y empresa se toman de la posición.
 * - El rango salarial es opcional y es un campo sensible (solo lo ven los roles con permiso de sueldos).
 * - Enviar a aprobación usa el flujo publicado para «job_requisition» (WFL-2) si la organización tiene uno: entonces
 *   la decisión la toma el flujo. Sin flujo, aprueba quien tenga recruiting.requisitions.approve.
 * - Publicar (desde aprobada o pausada, RN-ATS-02) abre las ofertas en los canales elegidos y pone la posición en
 *   reclutamiento por el evento requisition.published; pausar o cerrar las retira del portal en el acto.
 */
final class JobRequisitions
{
    public const SUBJECT_TYPE = 'job_requisition';

    public const OPEN_STATUSES = ['draft', 'pending_approval', 'approved', 'open', 'on_hold'];

    private const EDITABLE = ['title', 'description', 'requirements', 'benefits_text', 'work_modality', 'employment_kind', 'openings',
        'salary_min', 'salary_max', 'currency', 'recruiter_user_id', 'hiring_manager_user_id', 'selection_team', 'is_internal_only', 'site_id',
        'application_form', 'recruitment_pipeline_id'];

    /** ATS-4 · ATS-5 · El formulario y la plantilla de proceso se ajustan mientras la vacante está abierta. */
    private const LIVE_EDITABLE = ['application_form', 'recruitment_pipeline_id'];

    public function __construct(
        private readonly JobRequisitionStateMachine $machine,
        private readonly PositionOccupancy $occupancy,
        private readonly ParameterResolver $parameters,
        private readonly ApprovalRequests $approvals,
        private readonly JobPostings $postings,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ApplicationForms $forms,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $positionId = is_string($input['position_id'] ?? null) && $input['position_id'] !== '' ? (string) $input['position_id'] : null;
        $legalEntityId = is_string($input['legal_entity_id'] ?? null) ? (string) $input['legal_entity_id'] : null;
        $structure = [];
        if ($positionId !== null) {
            $position = DB::table('positions')->where('id', $positionId)->whereNull('deleted_at')->first();
            if ($position === null) {
                throw ValidationException::withMessages(['position_id' => [(string) trans('recruiting.requisitions.position_not_found')]]);
            }
            // RN-POS-02 / RN-POS-03: aprobada o vacante y con un cupo libre.
            $this->occupancy->assertAssignable($positionId, LocalDate::string());
            if (DB::table('job_requisitions')->where('position_id', $positionId)->whereNull('deleted_at')->whereIn('status', self::OPEN_STATUSES)->exists()) {
                throw new AyniException('position_has_requisition', 409, (string) trans('recruiting.requisitions.position_has_requisition'));
            }
            $legalEntityId = (string) $position->legal_entity_id;
            $structure = ['job_profile_id' => $position->job_profile_id, 'org_unit_id' => $position->org_unit_id, 'site_id' => $position->site_id];
        } elseif ($legalEntityId === null || $this->parameters->value('posiciones.contratar_solo_con_posicion', $legalEntityId) === true) {
            // RN-ATS-01 · Con la política activa, sin posición no hay vacante.
            throw ValidationException::withMessages(['position_id' => [(string) trans('recruiting.requisitions.position_required')]]);
        }
        $data = $this->validated($input, true) + $structure;
        foreach (['job_profile_id', 'org_unit_id'] as $k) {
            $data[$k] ??= is_string($input[$k] ?? null) ? $input[$k] : null;
            if ($data[$k] === null) {
                throw ValidationException::withMessages([$k => [(string) trans('validation.required', ['attribute' => $k])]]);
            }
        }
        if (! DB::table('legal_entities')->where('id', $legalEntityId)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['legal_entity_id' => [(string) trans('validation.exists', ['attribute' => 'legal_entity_id'])]]);
        }

        return DB::transaction(function () use ($data, $positionId, $legalEntityId, $userId): array {
            $code = $this->nextCode();
            $currency = $data['currency'] ?? (string) (DB::table('legal_entities')->where('id', $legalEntityId)->value('currency') ?? 'PEN');
            $id = (string) DB::table('job_requisitions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'code' => $code,
                'position_id' => $positionId, 'legal_entity_id' => $legalEntityId, 'status' => 'draft', 'created_by_user_id' => $userId,
                'currency' => $currency] + array_diff_key($data, ['currency' => 1]));
            $this->audit->record('job_requisition.created', 'job_requisition', $id, null, ['code' => $code, 'position_id' => $positionId] + $this->auditable($data));

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, ?string $userId): array
    {
        $r = $this->find($id);
        $data = $this->validated($input, false);
        if ((string) $r->status !== 'draft' && (array_diff(array_keys($data), self::LIVE_EDITABLE) !== [] || ! in_array((string) $r->status, self::OPEN_STATUSES, true))) {
            throw new AyniException('not_editable', 409, (string) trans('recruiting.requisitions.not_editable'));
        }
        if (array_key_exists('recruitment_pipeline_id', $data) && $data['recruitment_pipeline_id'] !== $r->recruitment_pipeline_id
            && DB::table('applications')->where('job_requisition_id', $id)->whereNull('deleted_at')->whereIn('status', ['new', 'active', 'offer'])->exists()) {
            // ATS-5 · Con postulaciones abiertas, sus etapas son las de la plantilla actual.
            throw new AyniException('pipeline_in_use', 409, (string) trans('recruiting.pipelines.requisition_in_use'));
        }
        if ($data === []) {
            return $this->show($id);
        }
        $merged = ['salary_min' => $data['salary_min'] ?? $r->salary_min, 'salary_max' => $data['salary_max'] ?? $r->salary_max];
        $this->assertRange($merged['salary_min'], $merged['salary_max']);

        return DB::transaction(function () use ($id, $r, $data): array {
            $before = array_intersect_key((array) $r, $data);
            DB::table('job_requisitions')->where('id', $id)->update($data);
            $this->audit->record('job_requisition.updated', 'job_requisition', $id, $this->auditable($before), $this->auditable($data));

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, array $input = []): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : null;
        if (in_array($action, ['return', 'cancel'], true) && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('recruiting.requisitions.reason_required')]]);
        }

        return DB::transaction(function () use ($id, $action, $userId, $input, $reason): array {
            $r = DB::table('job_requisitions')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($r === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $r->status, $action)) {
                throw new InvalidTransitionException((string) $r->status, $this->machine->allowedActions((string) $r->status));
            }
            $flow = $this->activeFlow($id);
            if (in_array($action, ['approve', 'return'], true) && $flow !== null && ($input['_from_flow'] ?? false) !== true) {
                // WFL-2 · La decisión la toma el flujo publicado; no se aprueba por fuera.
                throw new AyniException('managed_by_flow', 409, (string) trans('recruiting.requisitions.managed_by_flow'));
            }
            $next = $this->machine->getNextState((string) $r->status, $action);
            $extra = [];
            $event = null;
            switch ($action) {
                case 'submit':
                    if (trim((string) $r->description) === '' || trim((string) $r->requirements) === '') {
                        throw ValidationException::withMessages(['description' => [(string) trans('recruiting.requisitions.description_required')]]);
                    }
                    $extra = ['submitted_at' => now(), 'return_reason' => null];
                    $event = DomainEventTypes::REQUISITION_CREATED;
                    break;
                case 'approve':
                    $extra = ['approved_at' => now(), 'approved_by_user_id' => ($input['_from_flow'] ?? false) === true ? null : $userId];
                    $event = DomainEventTypes::REQUISITION_APPROVED;
                    break;
                case 'return':
                    $extra = ['return_reason' => $reason, 'workflow_instance_id' => null];
                    break;
                case 'publish':
                    $this->postings->open($r, $input);
                    $extra = ['opened_at' => $r->opened_at ?? now()];
                    $event = DomainEventTypes::REQUISITION_PUBLISHED;
                    break;
                case 'hold':
                    $this->postings->pause($id);
                    $event = DomainEventTypes::REQUISITION_ON_HOLD;
                    break;
                case 'close':
                case 'cancel':
                    $this->postings->close($id);
                    $extra = ['closed_at' => now()] + ($action === 'cancel' ? ['cancellation_reason' => $reason] : []);
                    $event = DomainEventTypes::REQUISITION_CLOSED;
                    break;
            }
            DB::table('job_requisitions')->where('id', $id)->update(['status' => $next] + $extra);
            if ($action === 'cancel' && $flow !== null) {
                // Ya cancelada: el aviso del flujo no la devuelve a borrador (fromFlow exige «en aprobación»).
                $this->approvals->cancel($flow, $reason);
            }
            if ($action === 'submit' && ($userId !== null) && $this->hasFlow()) {
                try {
                    $flowId = $this->approvals->start(self::SUBJECT_TYPE, $id, $userId, ['legal_entity_id' => (string) $r->legal_entity_id, 'position_id' => $r->position_id]);
                    DB::table('job_requisitions')->where('id', $id)->update(['workflow_instance_id' => $flowId]);
                } catch (BusinessRuleViolatedException) {
                    // Ningún flujo aplica a esta vacante: la aprueba quien tenga el permiso.
                }
            }
            $this->audit->record('job_requisition.'.$action, 'job_requisition', $id, ['status' => (string) $r->status],
                ['status' => $next] + array_filter(['reason' => $reason]), $reason);
            if ($event !== null) {
                $this->outbox->record($event, 'job_requisition', $id, ['requisition_id' => $id, 'position_id' => $r->position_id, 'status' => $next]);
            }

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $r): array
    {
        $cur = (string) ($r->currency ?? 'PEN');
        $range = $r->salary_min === null && $r->salary_max === null ? null : [
            'min' => $r->salary_min === null ? null : ['amount' => (string) BigDecimal::of((string) $r->salary_min)->toScale(2), 'currency' => $cur],
            'max' => $r->salary_max === null ? null : ['amount' => (string) BigDecimal::of((string) $r->salary_max)->toScale(2), 'currency' => $cur],
        ];
        $flow = $this->activeFlow((string) $r->id);

        return ['id' => (string) $r->id, 'code' => (string) $r->code, 'title' => (string) $r->title, 'position_id' => $r->position_id,
            'job_profile_id' => $r->job_profile_id, 'org_unit_id' => $r->org_unit_id, 'site_id' => $r->site_id, 'legal_entity_id' => $r->legal_entity_id,
            'openings' => (int) $r->openings, 'work_modality' => $r->work_modality, 'employment_kind' => $r->employment_kind,
            'description' => $r->description, 'requirements' => $r->requirements, 'benefits_text' => $r->benefits_text,
            'salary_range' => $range, 'recruiter_user_id' => $r->recruiter_user_id, 'hiring_manager_user_id' => $r->hiring_manager_user_id,
            'selection_team' => $r->selection_team === null ? [] : array_values((array) json_decode((string) $r->selection_team, true)),
            'internal' => (bool) $r->is_internal_only, 'status' => (string) $r->status,
            'submitted_at' => self::iso($r->submitted_at), 'approved_at' => self::iso($r->approved_at), 'opened_at' => self::iso($r->opened_at),
            'closed_at' => self::iso($r->closed_at), 'return_reason' => $r->return_reason, 'cancellation_reason' => $r->cancellation_reason,
            'managed_by_flow' => $flow !== null, 'approval' => $flow === null ? null : $this->approvals->summary($flow),
            'postings' => $this->postings->forRequisition((string) $r->id),
            'recruitment_pipeline_id' => $r->recruitment_pipeline_id, 'application_form' => $this->forms->forRequisition($r),
            'applications_count' => DB::table('applications')->where('job_requisition_id', $r->id)->whereNull('deleted_at')->count(),
            'allowed_actions' => $this->allowedFor((string) $r->status, $flow !== null)];
    }

    /** @return list<string> */
    private function allowedFor(string $status, bool $flow): array
    {
        $actions = $this->machine->allowedActions($status);

        return array_values($flow ? array_diff($actions, ['approve', 'return']) : $actions);
    }

    /** Resultado del flujo de aprobación (WFL-4). */
    public function fromFlow(string $id, string $outcome, ?string $reason): void
    {
        $r = DB::table('job_requisitions')->where('id', $id)->first();
        if ($r === null || (string) $r->status !== 'pending_approval') {
            return;
        }
        if ($outcome === 'approved') {
            $this->transition($id, 'approve', null, ['_from_flow' => true]);
        } else {
            $this->transition($id, 'return', null, ['_from_flow' => true, 'reason' => $reason ?? (string) trans('recruiting.requisitions.flow_'.$outcome)]);
        }
    }

    private function find(string $id): \stdClass
    {
        $r = DB::table('job_requisitions')->where('id', $id)->whereNull('deleted_at')->first();
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $r;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, bool $creating): array
    {
        $errors = [];
        $out = [];
        if (array_key_exists('internal', $input) && ! array_key_exists('is_internal_only', $input)) {
            $input['is_internal_only'] = $input['internal'];
        }
        foreach (self::EDITABLE as $k) {
            if (! array_key_exists($k, $input)) {
                continue;
            }
            $out[$k] = $input[$k];
        }
        if ($creating && (! is_string($input['title'] ?? null) || trim((string) $input['title']) === '')) {
            $errors['title'] = [(string) trans('validation.required', ['attribute' => 'title'])];
        }
        foreach (['title', 'description', 'requirements', 'benefits_text', 'employment_kind'] as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null && (! is_string($out[$k]) || mb_strlen($out[$k]) > ($k === 'title' ? 200 : 20000))) {
                $errors[$k] = [(string) trans('validation.string', ['attribute' => $k])];
            }
        }
        if (array_key_exists('work_modality', $out) && $out['work_modality'] !== null && ! in_array($out['work_modality'], ['onsite', 'remote', 'hybrid'], true)) {
            $errors['work_modality'] = [(string) trans('validation.in', ['attribute' => 'work_modality'])];
        }
        if (array_key_exists('openings', $out) && (! is_int($out['openings']) && ! ctype_digit((string) $out['openings']) || (int) $out['openings'] < 1 || (int) $out['openings'] > 500)) {
            $errors['openings'] = [(string) trans('validation.integer', ['attribute' => 'openings'])];
        }
        foreach (['salary_min', 'salary_max'] as $k) {
            if (array_key_exists($k, $out) && is_array($out[$k])) {
                $out[$k] = $out[$k]['amount'] ?? null;
            }
            if (array_key_exists($k, $out) && $out[$k] !== null && (! is_numeric($out[$k]) || BigDecimal::of((string) $out[$k])->isNegative())) {
                $errors[$k] = [(string) trans('recruiting.requisitions.invalid_amount')];
            }
        }
        foreach (['recruiter_user_id', 'hiring_manager_user_id'] as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null && (! is_string($out[$k]) || ! DB::table('users')->where('id', $out[$k])->exists())) {
                $errors[$k] = [(string) trans('validation.exists', ['attribute' => $k])];
            }
        }
        if (array_key_exists('selection_team', $out)) {
            $team = $out['selection_team'];
            if (! is_array($team) || ! array_is_list($team) || count($team) > 30
                || DB::table('users')->whereIn('id', array_filter($team, 'is_string'))->count() !== count(array_unique($team))) {
                $errors['selection_team'] = [(string) trans('recruiting.requisitions.invalid_team')];
            } else {
                $out['selection_team'] = json_encode(array_values(array_unique($team)));
            }
        }
        if (array_key_exists('is_internal_only', $out)) {
            $out['is_internal_only'] = (bool) $out['is_internal_only'];
        }
        if (array_key_exists('application_form', $out)) {
            try {
                $out['application_form'] = $out['application_form'] === null ? null : $this->forms->validateConfig($out['application_form']);
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }
        if (array_key_exists('recruitment_pipeline_id', $out) && $out['recruitment_pipeline_id'] !== null
            && (! is_string($out['recruitment_pipeline_id']) || preg_match('/^[0-9a-f-]{36}$/i', $out['recruitment_pipeline_id']) !== 1 || ! DB::table('recruitment_pipelines')->where('id', $out['recruitment_pipeline_id'])->whereNull('deleted_at')->exists())) {
            $errors['recruitment_pipeline_id'] = [(string) trans('validation.exists', ['attribute' => 'recruitment_pipeline_id'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $this->assertRange($out['salary_min'] ?? null, $out['salary_max'] ?? null);
        if (isset($out['openings'])) {
            $out['openings'] = (int) $out['openings'];
        }

        return $out;
    }

    private function assertRange(mixed $min, mixed $max): void
    {
        if ($min !== null && $max !== null && BigDecimal::of((string) $min)->isGreaterThan(BigDecimal::of((string) $max))) {
            throw ValidationException::withMessages(['salary_max' => [(string) trans('recruiting.requisitions.invalid_range')]]);
        }
    }

    private function nextCode(): string
    {
        $last = DB::table('job_requisitions')->where('code', 'like', 'VAC-%')->lockForUpdate()->orderByDesc('code')->value('code');
        $n = $last === null ? 0 : (int) substr((string) $last, 4);

        return sprintf('VAC-%04d', $n + 1);
    }

    private function activeFlow(string $id): ?string
    {
        $v = DB::table('workflow_instances')->where('subject_type', self::SUBJECT_TYPE)->where('subject_id', $id)
            ->whereIn('status', ['pending', 'running', 'escalated'])->orderByDesc('started_at')->value('id');

        return $v === null ? null : (string) $v;
    }

    private function hasFlow(): bool
    {
        return DB::table('workflow_definitions')->where('kind', 'approval')->where('subject_type', self::SUBJECT_TYPE)
            ->where('status', 'active')->whereNotNull('current_version_id')->whereNull('deleted_at')->exists();
    }

    /**
     * El rango salarial no se copia a la auditoría en claro (campo sensible).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        foreach (['salary_min', 'salary_max'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = $data[$k] === null ? null : (string) config('audit.mask');
            }
        }

        return $data;
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
