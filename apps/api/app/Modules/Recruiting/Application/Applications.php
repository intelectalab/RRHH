<?php

namespace App\Modules\Recruiting\Application;

use App\Modules\Recruiting\Domain\ApplicationStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ATS-4 · ATS-5 · ATS-7 · ATS-8 · Postulaciones (ME-06).
 *
 * - Pública (ATS-4): el candidato postula sin cuenta, acepta el aviso de privacidad antes de enviar (RN-ATS-03; sin
 *   aceptación no se guarda nada), se une a su ficha si ya existe (RN-ATS-05), las preguntas filtro solo la marcan
 *   para revisión y recibe la confirmación con un enlace para ver su estado general (sin notas ni etapas internas).
 * - Desde la base de talento (ATS-7): se agrega a otra vacante sin volver a postular, si sigue dentro de su plazo.
 * - Interna y referida (ATS-8): el colaborador postula o refiere desde su portal; ver Applications::fromEmployee.
 * - Tablero (ATS-5): las columnas son las etapas de la plantilla de la vacante. Mover de etapa es una acción que
 *   queda en la actividad (application_stage_events, inalterable); descartar exige un motivo del catálogo
 *   (RN-ATS-06) y el mensaje al candidato es opcional. La oferta y la contratación son de M-ENT (RN-ATS-08).
 */
final class Applications
{
    public const OPEN = ['new', 'active', 'offer'];

    public const REJECTION_CATALOG = 'recruiting_rejection_reasons';

    private const DEFAULT_REASONS = ['profile_mismatch', 'experience', 'salary_expectation', 'availability', 'location', 'assessment_failed',
        'interview_result', 'position_filled', 'no_response', 'other'];

    public function __construct(
        private readonly ApplicationStateMachine $machine,
        private readonly Candidates $candidates,
        private readonly ApplicationForms $forms,
        private readonly Pipelines $pipelines,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    // ---------- ATS-4 · Postulación pública ----------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function applyPublic(\stdClass $r, string $slug, array $input, string $origin, ?string $ip, ?string $userAgent): array
    {
        $this->forms->assertHuman($input['form_token'] ?? null, $input['website'] ?? null, $slug);
        $form = $this->forms->forRequisition($r);
        $privacy = $this->forms->privacyNotice();
        // RN-ATS-03 · Sin aceptar el aviso vigente no se guarda la postulación.
        if (($input['consent'] ?? false) !== true || ($input['consent_version'] ?? null) !== $privacy['version']) {
            throw new AyniException('consent_required', 422, (string) trans('recruiting.applications.consent_required'), [
                ['field' => 'consent', 'rule' => 'accepted', 'message' => (string) trans('recruiting.applications.consent_required')]]);
        }
        $data = $this->candidates->validated(array_intersect_key($input, array_flip(['first_name', 'last_name', 'email', 'phone', 'location',
            'document_number', 'salary_expectation', 'accommodation_needs', 'years_experience', 'skills'])), true);
        $errors = [];
        if (($data['email'] ?? null) === null) {
            $errors['email'] = [(string) trans('validation.required', ['attribute' => 'email'])];
        }
        $map = ['phone' => 'phone', 'document' => 'document_number', 'location' => 'location_text', 'salary_expectation' => 'salary_expectation', 'accommodation' => 'accommodation_needs'];
        foreach ($map as $field => $key) {
            $mode = $form['fields'][$field] ?? 'optional';
            if ($mode === 'hidden') {
                unset($data[$key]);
            } elseif ($mode === 'required' && ($data[$key] ?? null) === null) {
                $errors[$key === 'location_text' ? 'location' : $key] = [(string) trans('validation.required', ['attribute' => $field])];
            }
        }
        $cv = is_array($input['cv'] ?? null) ? $input['cv'] : null;
        if (($form['fields']['cv'] ?? 'required') === 'required' && $cv === null) {
            $errors['cv'] = [(string) trans('validation.required', ['attribute' => 'cv'])];
        }
        $source = in_array($input['source'] ?? null, Candidates::SOURCES, true) && ($form['fields']['source'] ?? 'optional') !== 'hidden'
            ? (string) $input['source'] : 'career_site';
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $evaluated = $this->forms->evaluate($form, $input['answers'] ?? []);
        $token = Str::random(40);

        // Regla 8 · el evento sale por el outbox dentro de la misma transacción que la postulación.
        $result = DB::transaction(function () use ($r, $data, $cv, $source, $input, $evaluated, $privacy, $token, $ip, $userAgent, $origin): array {
            $existing = $this->candidates->findExisting($data['document_number'] ?? null, $data['email'] ?? null);
            if ($existing !== null && DB::table('applications')->where('candidate_id', $existing->id)->where('job_requisition_id', $r->id)->whereNull('deleted_at')->exists()) {
                throw new AyniException('already_applied', 409, (string) trans('recruiting.applications.already_applied'));
            }
            $data['source'] = $existing === null ? $source : (string) $existing->source;
            $data['talent_pool_opt_in'] = ($input['talent_pool_consent'] ?? false) === true;
            $fileId = $this->candidates->storeCv($cv);
            if ($fileId !== null) {
                $data['cv_file_id'] = $fileId;
            }
            [$candidateId] = $this->candidates->upsertFromApplication($data, null);
            $consentId = $this->consent($candidateId, $privacy, $ip, $userAgent, (bool) $data['talent_pool_opt_in']);
            DB::table('candidates')->where('id', $candidateId)->update(['consent_id' => $consentId]);
            $appId = $this->insert($r, $candidateId, ['source' => $source, 'answers' => json_encode($evaluated['answers']),
                'flagged_for_review' => $evaluated['flags'] !== [], 'review_flags' => $evaluated['flags'] === [] ? null : json_encode($evaluated['flags']),
                'tracking_token_hash' => hash('sha256', $token), 'consent_id' => $consentId], null, (string) trans('recruiting.applications.applied_note'));
            $this->outbox->record(DomainEventTypes::CANDIDATE_APPLIED, 'application', $appId, ['application_id' => $appId, 'candidate_id' => $candidateId,
                'requisition_id' => (string) $r->id, 'email_enc' => Crypt::encryptString((string) $data['email']), 'token_enc' => Crypt::encryptString($token),
                'origin' => $origin, 'title' => (string) $r->title]);

            return [$appId, $candidateId];
        });
        [$appId] = $result;

        return ['reference' => strtoupper(substr(str_replace('-', '', $appId), -8)), 'tracking_token' => $token, 'tracking_path' => '/empleos/seguimiento/'.$token,
            'message' => (string) trans('recruiting.applications.received', ['title' => (string) $r->title])];
    }

    /**
     * Estado general para el candidato (enlace de seguimiento). Nunca devuelve notas, motivos ni etapas internas.
     *
     * @return array<string, mixed>|null
     */
    public function tracking(string $token): ?array
    {
        $a = $this->byToken($token);
        if ($a === null) {
            return null;
        }

        return ['requisition_title' => (string) DB::table('job_requisitions')->where('id', $a->job_requisition_id)->value('title'),
            'status' => self::generalStatus((string) $a->status), 'applied_at' => self::iso($a->applied_at),
            'message' => $a->status === 'rejected' ? $a->rejection_message : null, 'can_withdraw' => in_array($a->status, self::OPEN, true)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function withdrawByCandidate(string $token): ?array
    {
        $a = $this->byToken($token);
        if ($a === null) {
            return null;
        }
        $this->transition((string) $a->id, 'withdraw', null, ['reason' => (string) trans('recruiting.applications.withdrawn_by_candidate')]);

        return $this->tracking($token);
    }

    private function byToken(string $token): ?\stdClass
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        return DB::table('applications')->where('tracking_token_hash', hash('sha256', $token))->whereNull('deleted_at')->first();
    }

    public static function generalStatus(string $status): string
    {
        return match ($status) {
            'new' => 'received',
            'active', 'offer' => 'in_review',
            'hired' => 'hired',
            'withdrawn' => 'withdrawn',
            default => 'closed',
        };
    }

    // ---------- ATS-7 · Desde la base de talento o a mano ----------

    /**
     * Agrega una ficha existente a una vacante sin volver a postular (RN-ATS-04: dentro de su plazo).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addCandidate(array $input, string $userId): array
    {
        $candidateId = is_string($input['candidate_id'] ?? null) ? (string) $input['candidate_id'] : '';
        $requisitionId = is_string($input['requisition_id'] ?? $input['job_requisition_id'] ?? null) ? (string) ($input['requisition_id'] ?? $input['job_requisition_id']) : '';
        $c = preg_match('/^[0-9a-f-]{36}$/i', $candidateId) === 1 ? DB::table('candidates')->where('id', $candidateId)->whereNull('deleted_at')->first() : null;
        $r = preg_match('/^[0-9a-f-]{36}$/i', $requisitionId) === 1 ? DB::table('job_requisitions')->where('id', $requisitionId)->whereNull('deleted_at')->first() : null;
        if ($c === null || $r === null) {
            throw ValidationException::withMessages([$c === null ? 'candidate_id' : 'requisition_id' => [(string) trans('validation.exists', ['attribute' => $c === null ? 'candidate_id' : 'requisition_id'])]]);
        }
        $this->candidates->assertReusable($c);
        if (! in_array($r->status, ['approved', 'open', 'on_hold'], true)) {
            throw new AyniException('requisition_not_open', 422, (string) trans('recruiting.applications.requisition_not_open'));
        }
        if (DB::table('applications')->where('candidate_id', $c->id)->where('job_requisition_id', $r->id)->whereNull('deleted_at')->exists()) {
            throw new AyniException('already_applied', 409, (string) trans('recruiting.applications.already_applied'));
        }
        $source = in_array($input['source'] ?? null, ['talent_pool', 'manual', 'agency', 'job_board', 'social_network'], true) ? (string) $input['source'] : 'talent_pool';

        return DB::transaction(function () use ($r, $c, $source, $userId): array {
            $id = $this->insert($r, (string) $c->id, ['source' => $source, 'is_internal' => (bool) $c->is_internal, 'consent_id' => $c->consent_id],
                $userId, (string) trans('recruiting.applications.added_note'));
            $this->audit->record('application.created', 'application', $id, null, ['candidate_id' => (string) $c->id, 'requisition_id' => (string) $r->id, 'source' => $source]);

            return $this->show($id);
        });
    }

    /**
     * Inserta la postulación en la primera etapa («nuevo») de la plantilla de la vacante y deja la actividad.
     *
     * @param  array<string, mixed>  $extra
     */
    public function insert(\stdClass $r, string $candidateId, array $extra, ?string $userId, string $note): string
    {
        $pipelineId = $this->pipelines->forRequisition($r);
        $first = $this->pipelines->stages($pipelineId)[0] ?? null;
        $id = (string) DB::table('applications')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'candidate_id' => $candidateId,
            'job_requisition_id' => $r->id, 'job_posting_id' => DB::table('job_postings')->where('job_requisition_id', $r->id)->where('channel', 'career_site')->value('id'),
            'pipeline_stage_id' => $first?->id, 'status' => 'new', 'applied_at' => now(), 'stage_entered_at' => now(), 'created_by_user_id' => $userId] + $extra);
        DB::table('application_stage_events')->insert(['tenant_id' => TenancyScope::requireTenant(), 'application_id' => $id, 'from_stage_id' => null,
            'to_stage_id' => $first?->id, 'moved_by_user_id' => $userId, 'note' => $note, 'occurred_at' => now()]);

        return $id;
    }

    // ---------- ATS-5 · Tablero y acciones ----------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, array $input = []): array
    {
        return DB::transaction(function () use ($id, $action, $userId, $input): array {
            $a = DB::table('applications')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($a === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $a->status, $action)) {
                throw new InvalidTransitionException((string) $a->status, $this->allowed((string) $a->status));
            }
            $r = DB::table('job_requisitions')->where('id', $a->job_requisition_id)->first();
            if ($r === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            $stages = $this->pipelines->stages($this->pipelines->forRequisition($r));
            $note = is_string($input['note'] ?? null) ? mb_substr(trim((string) $input['note']), 0, 1000) : null;
            $next = $this->machine->getNextState((string) $a->status, $action);
            $update = ['status' => $next];
            $toStage = null;
            $event = DomainEventTypes::APPLICATION_STAGE_CHANGED;
            $payload = [];
            switch ($action) {
                case 'start-review':
                    $toStage = collect($stages)->first(fn ($s) => ! in_array($s->kind, ['new', 'offer', 'hired'], true));
                    if ($toStage === null) {
                        throw new AyniException('no_review_stage', 422, (string) trans('recruiting.applications.no_review_stage'));
                    }
                    break;
                case 'move-stage':
                    $target = is_string($input['stage_id'] ?? null) ? (string) $input['stage_id'] : '';
                    $toStage = collect($stages)->first(fn ($s) => (string) $s->id === $target);
                    if ($toStage === null) {
                        throw ValidationException::withMessages(['stage_id' => [(string) trans('recruiting.applications.stage_not_in_pipeline')]]);
                    }
                    if (in_array($toStage->kind, ['new', 'offer', 'hired'], true)) {
                        // RN-ATS-08 · A oferta y contratado se llega por la oferta (M-ENT), no moviendo la tarjeta.
                        throw new AyniException('stage_requires_offer', 422, (string) trans('recruiting.applications.stage_requires_offer'));
                    }
                    if ((string) $toStage->id === (string) $a->pipeline_stage_id) {
                        throw new AyniException('same_stage', 409, (string) trans('recruiting.applications.same_stage'));
                    }
                    break;
                case 'reject':
                    $code = is_string($input['reason_code'] ?? null) ? (string) $input['reason_code'] : '';
                    if (! in_array($code, array_column($this->rejectionReasons(), 'code'), true)) {
                        // RN-ATS-06 · Descartar exige un motivo del catálogo.
                        throw ValidationException::withMessages(['reason_code' => [(string) trans('recruiting.applications.reason_required')]]);
                    }
                    $message = is_string($input['message'] ?? null) ? mb_substr(trim((string) $input['message']), 0, 2000) : null;
                    $update += ['rejection_reason_code' => $code, 'rejection_note' => $note, 'rejection_message' => $message === '' ? null : $message, 'rejected_at' => now()];
                    $event = DomainEventTypes::APPLICATION_REJECTED;
                    $payload = ['reason_code' => $code];
                    if ($message !== null && $message !== '') {
                        $this->messageCandidate($a, (string) trans('recruiting.mail.closed_subject', ['title' => (string) $r->title]), $message);
                    }
                    DB::table('referrals')->where('application_id', $id)->update(['status' => 'rejected']);
                    break;
                case 'withdraw':
                    $reason = is_string($input['reason'] ?? null) ? mb_substr(trim((string) $input['reason']), 0, 1000) : null;
                    $update += ['withdrawn_at' => now(), 'withdrawal_reason' => $reason];
                    $event = DomainEventTypes::APPLICATION_WITHDRAWN;
                    DB::table('interviews')->where('application_id', $id)->whereNull('deleted_at')->whereIn('status', ['scheduled', 'rescheduled'])->update(['status' => 'cancelled']);
                    DB::table('referrals')->where('application_id', $id)->update(['status' => 'rejected']);
                    $note ??= $reason;
                    break;
            }
            if ($toStage !== null) {
                $update += ['pipeline_stage_id' => $toStage->id, 'stage_entered_at' => now()];
                DB::table('referrals')->where('application_id', $id)->where('status', 'submitted')->update(['status' => 'in_process']);
            }
            DB::table('applications')->where('id', $id)->update($update);
            $stageAfter = $toStage !== null ? $toStage->id : $a->pipeline_stage_id;
            DB::table('application_stage_events')->insert(['tenant_id' => TenancyScope::requireTenant(), 'application_id' => $id,
                'from_stage_id' => $a->pipeline_stage_id, 'to_stage_id' => $stageAfter, 'moved_by_user_id' => $userId,
                'note' => $note ?? (string) trans('recruiting.applications.action.'.$action), 'occurred_at' => now()]);
            $this->audit->record('application.'.str_replace('-', '_', $action), 'application', $id, ['status' => (string) $a->status, 'stage_id' => $a->pipeline_stage_id],
                ['status' => $next, 'stage_id' => $stageAfter] + $payload, $note);
            $this->outbox->record($event, 'application', $id, ['application_id' => $id, 'requisition_id' => (string) $r->id,
                'candidate_id' => (string) $a->candidate_id, 'from_stage_id' => $a->pipeline_stage_id, 'to_stage_id' => $toStage?->id,
                'stage_kind' => $toStage?->kind, 'status' => $next] + $payload);
            if ($toStage !== null && $toStage->automation !== null) {
                $auto = (array) json_decode((string) $toStage->automation, true);
                if (is_string($auto['candidate_message'] ?? null) && $auto['candidate_message'] !== '') {
                    $this->messageCandidate($a, (string) trans('recruiting.mail.stage_subject', ['title' => (string) $r->title]), (string) $auto['candidate_message']);
                }
            }

            return $this->show($id);
        });
    }

    /**
     * Mensaje al correo del candidato por el puerto de correo (vía outbox).
     */
    private function messageCandidate(\stdClass $a, string $subject, string $body): void
    {
        $email = DB::table('candidates')->where('id', $a->candidate_id)->value('email');
        if (! is_string($email) || $email === '') {
            return;
        }
        $this->outbox->record(DomainEventTypes::CANDIDATE_MESSAGE_REQUESTED, 'application', (string) $a->id, ['application_id' => (string) $a->id,
            'email_enc' => Crypt::encryptString($email), 'subject' => $subject, 'body' => $body]);
    }

    /**
     * Tablero de la vacante: una columna por etapa de su plantilla con las postulaciones abiertas, y el conteo de
     * descartadas y retiradas.
     *
     * @return array<string, mixed>
     */
    public function board(string $requisitionId): array
    {
        $r = DB::table('job_requisitions')->where('id', $requisitionId)->whereNull('deleted_at')->first();
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $pipelineId = $this->pipelines->forRequisition($r);
        $cards = DB::table('applications AS a')->join('candidates AS c', 'c.id', '=', 'a.candidate_id')
            ->where('a.job_requisition_id', $requisitionId)->whereNull('a.deleted_at')->whereIn('a.status', self::OPEN)
            ->orderBy('a.stage_entered_at')->get(['a.id', 'a.candidate_id', 'a.pipeline_stage_id', 'a.status', 'a.source', 'a.flagged_for_review',
                'a.is_internal', 'a.stage_entered_at', 'a.applied_at', 'c.first_names', 'c.surnames']);
        $closed = DB::table('applications')->where('job_requisition_id', $requisitionId)->whereNull('deleted_at')
            ->whereIn('status', ['rejected', 'withdrawn', 'hired'])->selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status');
        $now = CarbonImmutable::now();

        return ['requisition_id' => $requisitionId, 'pipeline_id' => $pipelineId,
            'columns' => array_map(fn ($s) => ['stage' => ['id' => (string) $s->id, 'name' => (string) $s->name, 'kind' => (string) $s->kind,
                'sla_days' => $s->sla_days === null ? null : (int) $s->sla_days],
                'cards' => $cards->where('pipeline_stage_id', $s->id)->map(fn ($c) => ['application_id' => (string) $c->id, 'candidate_id' => (string) $c->candidate_id,
                    'name' => trim($c->first_names.' '.$c->surnames), 'status' => (string) $c->status, 'source' => $c->source,
                    'flagged_for_review' => (bool) $c->flagged_for_review, 'is_internal' => (bool) $c->is_internal,
                    'days_in_stage' => $c->stage_entered_at === null ? 0 : (int) CarbonImmutable::parse((string) $c->stage_entered_at)->diffInDays($now),
                    'overdue' => $s->sla_days !== null && $c->stage_entered_at !== null && CarbonImmutable::parse((string) $c->stage_entered_at)->diffInDays($now) > (int) $s->sla_days,
                    'allowed_actions' => $this->allowed((string) $c->status)])->values()->all()], $this->pipelines->stages($pipelineId)),
            'closed' => ['rejected' => (int) ($closed['rejected'] ?? 0), 'withdrawn' => (int) ($closed['withdrawn'] ?? 0), 'hired' => (int) ($closed['hired'] ?? 0)],
            'rejection_reasons' => $this->rejectionReasons()];
    }

    /**
     * RN-ATS-06 · Catálogo de motivos de descarte de la organización (lista configurable; se crea con los de fábrica).
     *
     * @return list<array{code: string, label: string}>
     */
    public function rejectionReasons(): array
    {
        $catalog = DB::table('catalogs')->where('code', self::REJECTION_CATALOG)->value('id');
        if ($catalog === null) {
            $catalog = DB::table('catalogs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'code' => self::REJECTION_CATALOG,
                'name' => (string) trans('recruiting.rejection.catalog_name'), 'is_system' => true]);
            foreach (self::DEFAULT_REASONS as $i => $code) {
                DB::table('catalog_items')->insert(['tenant_id' => TenancyScope::requireTenant(), 'catalog_id' => $catalog, 'code' => $code,
                    'label' => (string) trans('recruiting.rejection.reasons.'.$code), 'sort_order' => $i + 1, 'is_active' => true]);
            }
        }

        return array_values(DB::table('catalog_items')->where('catalog_id', $catalog)->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('sort_order')->get(['code', 'label'])->map(fn ($i) => ['code' => (string) $i->code, 'label' => (string) $i->label])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $a = DB::table('applications')->where('id', $id)->whereNull('deleted_at')->first();
        if ($a === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($a);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $a): array
    {
        $c = DB::table('candidates')->where('id', $a->candidate_id)->first();
        $r = DB::table('job_requisitions')->where('id', $a->job_requisition_id)->first(['id', 'code', 'title']);
        $s = $a->pipeline_stage_id === null ? null : DB::table('pipeline_stages')->where('id', $a->pipeline_stage_id)->first(['id', 'name', 'kind']);
        $ref = DB::table('referrals')->where('application_id', $a->id)->value('referrer_employment_id');

        return ['id' => (string) $a->id, 'candidate_id' => (string) $a->candidate_id, 'candidate_name' => $c === null ? null : trim($c->first_names.' '.$c->surnames),
            'requisition_id' => (string) $a->job_requisition_id, 'requisition_code' => $r?->code, 'requisition_title' => $r?->title,
            'stage' => $s === null ? null : ['id' => (string) $s->id, 'name' => (string) $s->name, 'kind' => (string) $s->kind],
            'status' => (string) $a->status, 'source' => $a->source, 'is_internal' => (bool) $a->is_internal,
            'flagged_for_review' => (bool) $a->flagged_for_review, 'review_flags' => $a->review_flags === null ? [] : array_values((array) json_decode((string) $a->review_flags, true)),
            'answers' => $a->answers === null ? (object) [] : (object) json_decode((string) $a->answers, true),
            'referred_by_employment_id' => $ref, 'rejection_reason_code' => $a->rejection_reason_code, 'rejection_message' => $a->rejection_message,
            'applied_at' => self::iso($a->applied_at), 'stage_entered_at' => self::iso($a->stage_entered_at),
            'created_at' => self::iso($a->created_at), 'updated_at' => self::iso($a->updated_at), 'allowed_actions' => $this->allowed((string) $a->status)]
            // La pretensión (campo sensible) solo viaja si existe y con permiso.
            + ($c?->salary_expectation === null ? [] : ['expected_salary' => ['amount' => (string) BigDecimal::of((string) $c->salary_expectation)->toScale(2), 'currency' => (string) ($c->currency ?? 'PEN')]]);
    }

    /** @return list<string> */
    public function allowed(string $status): array
    {
        // Pasar a oferta, volver a proceso y contratar son de la oferta (M-ENT).
        return array_values(array_diff($this->machine->allowedActions($status), ['to-offer', 'back-to-process', 'hire']));
    }

    /**
     * @param  array{version: string, text: string, retention_months: int}  $privacy
     */
    public function consent(string $candidateId, array $privacy, ?string $ip, ?string $userAgent, bool $talentPool, string $channel = 'career_site'): string
    {
        $purpose = DB::table('processing_purposes')->where('code', 'recruitment_selection')->whereNull('deleted_at')->value('id');
        if ($purpose === null) {
            $purpose = DB::table('processing_purposes')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'code' => 'recruitment_selection',
                'name' => (string) trans('recruiting.privacy.purpose_name'), 'legal_basis' => 'consent',
                'description' => (string) trans('recruiting.privacy.purpose_description'), 'data_categories' => '{identification,contact,professional}',
                'requires_consent' => true]);
        }

        return (string) DB::table('consents')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'candidate_id' => $candidateId,
            'processing_purpose_id' => $purpose, 'version' => $privacy['version'], 'text_hash' => hash('sha256', $privacy['text']), 'status' => 'granted',
            'granted_at' => now(), 'channel' => $channel, 'evidence' => json_encode(['ip_hash' => $ip === null ? null : hash('sha256', $ip),
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 200), 'talent_pool' => $talentPool, 'retention_months' => $privacy['retention_months']])]);
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
