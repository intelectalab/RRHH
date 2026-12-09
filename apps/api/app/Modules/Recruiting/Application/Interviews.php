<?php

namespace App\Modules\Recruiting\Application;

use App\Modules\Recruiting\Domain\InterviewStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ENT-1 · Agenda de entrevistas.
 *
 * - Se agenda sobre una postulación con fecha, hora, tipo, modalidad, lugar o enlace, entrevistadores (uno es el
 *   responsable) y el formulario de evaluación: el elegido o el que la vacante usa para ese tipo de entrevista (ENT-2).
 * - RN-ENT-02 · Antes de agendar o reprogramar se buscan choques de los entrevistadores: otra entrevista agendada en
 *   ese horario, ausencia aprobada o vacaciones aprobadas. Con choques responde 409 interviewer_conflict y la lista.
 * - La invitación sale por outbox: correo con archivo de calendario (.ics) a entrevistadores y candidato, y el evento
 *   en el calendario externo por su puerto (regla 8). El candidato recibe un enlace propio para confirmar o pedir
 *   reprogramación; el enlace vale hasta el inicio de la entrevista y se renueva al reprogramar.
 */
final class Interviews
{
    public const KINDS = ['hr', 'technical', 'panel', 'cultural', 'final', 'other'];

    public const MODES = ['onsite', 'video', 'phone'];

    public function __construct(
        private readonly InterviewStateMachine $machine,
        private readonly ScorecardTemplates $templates,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function schedule(array $input, ?string $userId, string $origin): array
    {
        $application = $this->application(is_string($input['application_id'] ?? null) ? (string) $input['application_id'] : '');
        $data = $this->validated($input, true);
        $interviewers = $data['interviewer_ids'];
        $this->assertNoConflicts($interviewers, $data['scheduled_start'], $data['scheduled_end'], null);
        $templateId = $data['scorecard_template_id'] ?? $this->templates->forRequisition((string) $application->job_requisition_id, (string) $data['kind']);

        return DB::transaction(function () use ($application, $data, $interviewers, $templateId, $userId, $origin): array {
            $token = Str::random(48);
            $id = (string) DB::table('interviews')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'application_id' => $application->id, 'kind' => $data['kind'],
                'mode' => $data['mode'], 'scheduled_start' => $data['scheduled_start'], 'scheduled_end' => $data['scheduled_end'],
                'location_text' => $data['location_text'] ?? null, 'meeting_url' => $data['meeting_url'] ?? null, 'scorecard_template_id' => $templateId,
                'status' => 'scheduled', 'created_by_user_id' => $userId, 'candidate_token_hash' => hash('sha256', $token),
            ]);
            $this->syncParticipants($id, $interviewers, $data['lead_id']);
            $this->audit->record('interview.scheduled', 'interview', $id, null, ['application_id' => $application->id, 'kind' => $data['kind'],
                'starts_at' => $data['scheduled_start'], 'ends_at' => $data['scheduled_end'], 'interviewer_ids' => $interviewers]);
            $this->notify(DomainEventTypes::INTERVIEW_SCHEDULED, $id, $application, $token, $origin);

            return $this->show($id);
        });
    }

    /**
     * Reprogramar: nuevo horario, lugar o entrevistadores. Vuelve a validar choques y renueva el enlace del candidato.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function reschedule(string $id, array $input, ?string $userId, string $origin): array
    {
        $current = $this->find($id);
        if (! $this->machine->can((string) $current->status, 'reschedule')) {
            throw new InvalidTransitionException((string) $current->status, $this->machine->allowedActions((string) $current->status));
        }
        $data = $this->validated($input + [
            'kind' => $current->kind, 'mode' => $current->mode, 'starts_at' => CarbonImmutable::parse((string) $current->scheduled_start)->toIso8601String(),
            'ends_at' => CarbonImmutable::parse((string) $current->scheduled_end)->toIso8601String(),
            'interviewer_ids' => DB::table('interview_participants')->where('interview_id', $id)->where('role', '!=', 'observer')->pluck('user_id')->map(fn ($v) => (string) $v)->all(),
        ], false);
        $timesChanged = $data['scheduled_start'] !== CarbonImmutable::parse((string) $current->scheduled_start)->toIso8601String()
            || $data['scheduled_end'] !== CarbonImmutable::parse((string) $current->scheduled_end)->toIso8601String();
        $this->assertNoConflicts($data['interviewer_ids'], $data['scheduled_start'], $data['scheduled_end'], $id);
        $application = $this->application((string) $current->application_id);

        return DB::transaction(function () use ($id, $current, $data, $timesChanged, $application, $origin): array {
            $token = Str::random(48);
            $update = ['kind' => $data['kind'], 'mode' => $data['mode'], 'scheduled_start' => $data['scheduled_start'], 'scheduled_end' => $data['scheduled_end'],
                'location_text' => array_key_exists('location_text', $data) ? $data['location_text'] : $current->location_text,
                'meeting_url' => array_key_exists('meeting_url', $data) ? $data['meeting_url'] : $current->meeting_url,
                'candidate_token_hash' => hash('sha256', $token), 'candidate_response' => 'pending', 'candidate_response_note' => null, 'candidate_responded_at' => null];
            if ($timesChanged) {
                $update['reschedule_count'] = (int) $current->reschedule_count + 1;
            }
            if (($data['scorecard_template_id'] ?? null) !== null) {
                $update['scorecard_template_id'] = $data['scorecard_template_id'];
            }
            DB::table('interviews')->where('id', $id)->update($update);
            $this->syncParticipants($id, $data['interviewer_ids'], $data['lead_id']);
            $this->audit->record('interview.rescheduled', 'interview', $id,
                ['starts_at' => (string) $current->scheduled_start, 'ends_at' => (string) $current->scheduled_end],
                ['starts_at' => $data['scheduled_start'], 'ends_at' => $data['scheduled_end'], 'interviewer_ids' => $data['interviewer_ids']]);
            $this->notify(DomainEventTypes::INTERVIEW_RESCHEDULED, $id, $application, $token, $origin);

            return $this->show($id);
        });
    }

    /**
     * Completar, inasistencia o cancelar (con motivo).
     *
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, ?string $reason): array
    {
        if ($action === 'cancel' && ($reason === null || trim($reason) === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('interviews.reason_required')]]);
        }

        return DB::transaction(function () use ($id, $action, $reason): array {
            $r = DB::table('interviews')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($r === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $r->status, $action)) {
                throw new InvalidTransitionException((string) $r->status, $this->machine->allowedActions((string) $r->status));
            }
            $next = $this->machine->getNextState((string) $r->status, $action);
            if ($action === 'complete' && CarbonImmutable::parse((string) $r->scheduled_start)->isFuture()) {
                throw new AyniException('interview_not_started', 422, (string) trans('interviews.not_started'));
            }
            $extra = match ($action) {
                'cancel' => ['cancel_reason' => trim((string) $reason), 'candidate_token_hash' => null],
                default => ['completed_at' => now(), 'candidate_token_hash' => null],
            };
            DB::table('interviews')->where('id', $id)->update(['status' => $next] + $extra);
            $this->audit->record('interview.'.$action, 'interview', $id, ['status' => (string) $r->status], ['status' => $next], $reason);
            $payload = ['interview_id' => $id, 'application_id' => (string) $r->application_id, 'status' => $next, 'calendar_event_ref' => $r->calendar_event_ref];
            if ($action === 'cancel') {
                $payload += $this->recipients($id, $this->application((string) $r->application_id));
            }
            $this->outbox->record($action === 'cancel' ? DomainEventTypes::INTERVIEW_CANCELLED : DomainEventTypes::INTERVIEW_COMPLETED,
                'interview', $id, $payload);

            return $this->show($id);
        });
    }

    // ── Enlace del candidato ───────────────────────────────────────────────────────────────────────────

    public function byToken(string $token): \stdClass
    {
        $r = $token === '' ? null : DB::table('interviews')->where('candidate_token_hash', hash('sha256', $token))->whereNull('deleted_at')->first();
        if ($r === null || (string) $r->status !== 'scheduled' || CarbonImmutable::parse((string) $r->scheduled_start)->isPast()) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $r;
    }

    /**
     * Lo que ve el candidato: empresa, puesto, fecha, modalidad y lugar o enlace. Nada de los entrevistadores más que
     * sus nombres.
     *
     * @return array<string, mixed>
     */
    public function forCandidate(\stdClass $r): array
    {
        $req = DB::table('applications as a')->join('job_requisitions as j', 'j.id', '=', 'a.job_requisition_id')
            ->leftJoin('legal_entities as l', 'l.id', '=', 'j.legal_entity_id')->where('a.id', $r->application_id)
            ->first(['j.title', 'l.trade_name', 'l.legal_name']);

        return ['company' => $req === null ? null : (string) ($req->trade_name ?? $req->legal_name), 'job_title' => $req?->title,
            'kind' => (string) $r->kind, 'mode' => (string) $r->mode, 'starts_at' => self::iso($r->scheduled_start), 'ends_at' => self::iso($r->scheduled_end),
            'location' => $r->location_text, 'meeting_url' => $r->meeting_url, 'response' => (string) $r->candidate_response,
            'interviewers' => DB::table('interview_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.interview_id', $r->id)
                ->where('p.role', '!=', 'observer')->orderBy('u.display_name')->pluck('u.display_name')->map(fn ($n) => (string) $n)->all()];
    }

    /**
     * El candidato confirma o pide reprogramar (con una nota). Queda registrado y avisa a quien agendó.
     *
     * @return array<string, mixed>
     */
    public function respond(string $token, string $response, ?string $note): array
    {
        $r = $this->byToken($token);
        if (! in_array($response, ['confirmed', 'reschedule_requested'], true)) {
            throw ValidationException::withMessages(['response' => [(string) trans('validation.in', ['attribute' => 'response'])]]);
        }
        if ($response === 'reschedule_requested' && ($note === null || trim($note) === '')) {
            throw ValidationException::withMessages(['note' => [(string) trans('interviews.note_required')]]);
        }
        DB::transaction(function () use ($r, $response, $note): void {
            DB::table('interviews')->where('id', $r->id)->update(['candidate_response' => $response,
                'candidate_response_note' => $note === null ? null : mb_substr(trim($note), 0, 1000), 'candidate_responded_at' => now()]);
            $this->audit->record('interview.candidate_'.$response, 'interview', (string) $r->id, ['response' => (string) $r->candidate_response], ['response' => $response]);
            $this->outbox->record(DomainEventTypes::INTERVIEW_CANDIDATE_RESPONDED, 'interview', (string) $r->id,
                ['interview_id' => (string) $r->id, 'response' => $response, 'created_by_user_id' => $r->created_by_user_id]);
        });

        return $this->forCandidate($this->byToken($token));
    }

    // ── Consultas ──────────────────────────────────────────────────────────────────────────────────────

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
        $participants = DB::table('interview_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.interview_id', $r->id)
            ->orderByRaw("CASE p.role WHEN 'lead' THEN 0 WHEN 'interviewer' THEN 1 ELSE 2 END")->orderBy('u.display_name')
            ->get(['p.user_id', 'u.display_name as name', 'p.role', 'p.response']);
        $submitted = DB::table('interview_scorecards')->where('interview_id', $r->id)->whereNotNull('submitted_at')->pluck('interviewer_user_id')->map(fn ($v) => (string) $v)->all();
        $candidate = DB::table('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')
            ->join('job_requisitions as j', 'j.id', '=', 'a.job_requisition_id')->where('a.id', $r->application_id)
            ->first(['c.id as candidate_id', 'c.first_names', 'c.surnames', 'j.id as requisition_id', 'j.title', 'j.code', 'j.legal_entity_id']);

        return ['id' => (string) $r->id, 'application_id' => (string) $r->application_id,
            'candidate_id' => $candidate?->candidate_id, 'candidate_name' => $candidate === null ? null : trim($candidate->first_names.' '.$candidate->surnames),
            'requisition_id' => $candidate?->requisition_id, 'requisition_title' => $candidate?->title, 'legal_entity_id' => $candidate?->legal_entity_id,
            'kind' => (string) $r->kind, 'mode' => (string) $r->mode, 'starts_at' => self::iso($r->scheduled_start), 'ends_at' => self::iso($r->scheduled_end),
            'location' => $r->location_text, 'meeting_url' => $r->meeting_url, 'scorecard_template_id' => $r->scorecard_template_id,
            'interviewer_ids' => $participants->where('role', '!=', 'observer')->pluck('user_id')->map(fn ($v) => (string) $v)->values()->all(),
            'interviewers' => $participants->map(fn ($p) => ['user_id' => (string) $p->user_id, 'name' => (string) $p->name, 'role' => (string) $p->role,
                'response' => (string) $p->response, 'scorecard_submitted' => in_array((string) $p->user_id, $submitted, true)])->values()->all(),
            'scorecards_submitted' => count($submitted), 'status' => (string) $r->status, 'candidate_response' => (string) $r->candidate_response,
            'candidate_response_note' => $r->candidate_response_note, 'reschedule_count' => (int) $r->reschedule_count,
            'cancel_reason' => $r->cancel_reason, 'completed_at' => self::iso($r->completed_at), 'created_at' => self::iso($r->created_at),
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $r->status), ['reschedule']))];
    }

    public function find(string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('interviews')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $r;
    }

    // ── Reglas ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * RN-ENT-02 · Choques de horario de los entrevistadores.
     *
     * @param  list<string>  $userIds
     */
    private function assertNoConflicts(array $userIds, string $start, string $end, ?string $exceptInterviewId): void
    {
        $conflicts = [];
        $busy = DB::table('interview_participants as p')->join('interviews as i', 'i.id', '=', 'p.interview_id')
            ->whereIn('p.user_id', $userIds)->where('p.role', '!=', 'observer')->where('i.status', 'scheduled')->whereNull('i.deleted_at')
            ->where('i.scheduled_start', '<', $end)->where('i.scheduled_end', '>', $start)
            ->when($exceptInterviewId !== null, fn ($q) => $q->where('i.id', '!=', $exceptInterviewId))
            ->get(['p.user_id', 'i.id', 'i.scheduled_start', 'i.scheduled_end']);
        foreach ($busy as $b) {
            $conflicts[] = ['user_id' => (string) $b->user_id, 'kind' => 'interview', 'reference_id' => (string) $b->id,
                'starts_at' => self::iso($b->scheduled_start), 'ends_at' => self::iso($b->scheduled_end)];
        }
        $from = CarbonImmutable::parse($start)->toDateString();
        $to = CarbonImmutable::parse($end)->toDateString();
        $people = DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')->whereIn('u.id', $userIds)
            ->whereNull('e.deleted_at')->get(['u.id as user_id', 'e.id as employment_id']);
        if ($people->isNotEmpty()) {
            $byEmployment = $people->pluck('user_id', 'employment_id');
            $absences = DB::table('absence_requests')->whereIn('employment_id', $byEmployment->keys())->whereIn('status', ['approved', 'in_progress'])
                ->whereNull('deleted_at')->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get(['id', 'employment_id', 'starts_at', 'ends_at']);
            foreach ($absences as $a) {
                $conflicts[] = ['user_id' => (string) $byEmployment[$a->employment_id], 'kind' => 'absence', 'reference_id' => (string) $a->id,
                    'starts_at' => self::iso($a->starts_at), 'ends_at' => self::iso($a->ends_at)];
            }
            $vacations = DB::table('vacation_requests')->whereIn('employment_id', $byEmployment->keys())->whereIn('status', ['approved', 'in_progress', 'taken'])
                ->whereNull('deleted_at')->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)->get(['id', 'employment_id', 'starts_on', 'ends_on']);
            foreach ($vacations as $v) {
                $conflicts[] = ['user_id' => (string) $byEmployment[$v->employment_id], 'kind' => 'vacation', 'reference_id' => (string) $v->id,
                    'starts_at' => (string) $v->starts_on, 'ends_at' => (string) $v->ends_on];
            }
        }
        if ($conflicts !== []) {
            throw new AyniException('interviewer_conflict', 409, (string) trans('interviews.conflict'), [], ['conflicts' => $conflicts]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{kind: string, mode: string, scheduled_start: string, scheduled_end: string, location_text?: string|null, meeting_url?: string|null, interviewer_ids: list<string>, lead_id: string|null, scorecard_template_id?: string|null}
     */
    private function validated(array $input, bool $creating): array
    {
        $errors = [];
        $kind = $input['kind'] ?? null;
        if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
            $errors['kind'] = [(string) trans('validation.in', ['attribute' => 'kind'])];
        }
        $mode = $input['mode'] ?? 'video';
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            $errors['mode'] = [(string) trans('validation.in', ['attribute' => 'mode'])];
        }
        $start = $this->instant($input['starts_at'] ?? null);
        $end = $this->instant($input['ends_at'] ?? null);
        if ($start === null) {
            $errors['starts_at'] = [(string) trans('validation.date', ['attribute' => 'starts_at'])];
        }
        if ($end === null || ($start !== null && ! $end->greaterThan($start))) {
            $errors['ends_at'] = [(string) trans('interviews.invalid_range')];
        }
        if ($start !== null && $creating && $start->isPast()) {
            $errors['starts_at'] = [(string) trans('interviews.in_the_past')];
        }
        $ids = $input['interviewer_ids'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > 10
            || DB::table('users')->whereIn('id', array_filter($ids, fn ($v) => is_string($v) && preg_match('/^[0-9a-f-]{36}$/i', $v) === 1))->count() !== count(array_unique($ids))) {
            $errors['interviewer_ids'] = [(string) trans('interviews.invalid_interviewers')];
            $ids = [];
        }
        $ids = array_values(array_unique(array_map('strval', $ids)));
        $lead = $input['lead_id'] ?? null;
        if ($lead !== null && (! is_string($lead) || ! in_array($lead, $ids, true))) {
            $errors['lead_id'] = [(string) trans('interviews.invalid_lead')];
        }
        $url = $input['meeting_url'] ?? null;
        if ($url !== null && (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with($url, 'https://'))) {
            $errors['meeting_url'] = [(string) trans('validation.url', ['attribute' => 'meeting_url'])];
        }
        $location = $input['location'] ?? ($input['location_text'] ?? null);
        if ($location !== null && (! is_string($location) || mb_strlen($location) > 300)) {
            $errors['location'] = [(string) trans('validation.string', ['attribute' => 'location'])];
        }
        $template = $input['scorecard_template_id'] ?? null;
        if ($template !== null && (! is_string($template) || ! DB::table('scorecard_templates')->where('id', $template)->where('status', 'active')->whereNull('deleted_at')->exists())) {
            $errors['scorecard_template_id'] = [(string) trans('interviews.template_not_active')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var CarbonImmutable $start */
        /** @var CarbonImmutable $end */
        $out = ['kind' => (string) $kind, 'mode' => (string) $mode, 'scheduled_start' => $start->toIso8601String(), 'scheduled_end' => $end->toIso8601String(),
            'interviewer_ids' => $ids, 'lead_id' => is_string($lead) ? $lead : ($ids[0] ?? null), 'scorecard_template_id' => is_string($template) ? $template : null];
        if ($creating || array_key_exists('location', $input) || array_key_exists('location_text', $input)) {
            $out['location_text'] = is_string($location) ? trim($location) : null;
        }
        if ($creating || array_key_exists('meeting_url', $input)) {
            $out['meeting_url'] = is_string($url) ? $url : null;
        }

        return $out;
    }

    private function instant(mixed $v): ?CarbonImmutable
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($v)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $userIds
     */
    private function syncParticipants(string $interviewId, array $userIds, ?string $leadId): void
    {
        $existing = DB::table('interview_participants')->where('interview_id', $interviewId)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        DB::table('interview_participants')->where('interview_id', $interviewId)->where('role', '!=', 'observer')->whereNotIn('user_id', $userIds)->delete();
        foreach ($userIds as $uid) {
            $role = $uid === $leadId ? 'lead' : 'interviewer';
            if (in_array($uid, $existing, true)) {
                DB::table('interview_participants')->where('interview_id', $interviewId)->where('user_id', $uid)->update(['role' => $role]);
            } else {
                DB::table('interview_participants')->insert(['tenant_id' => TenancyScope::requireTenant(), 'interview_id' => $interviewId, 'user_id' => $uid, 'role' => $role]);
            }
        }
    }

    private function application(string $id): \stdClass
    {
        $a = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')
            ->join('job_requisitions as j', 'j.id', '=', 'a.job_requisition_id')->where('a.id', $id)->whereNull('a.deleted_at')
            ->first(['a.id', 'a.status', 'a.job_requisition_id', 'a.candidate_id', 'c.first_names', 'c.surnames', 'c.email', 'j.title', 'j.legal_entity_id']) : null;
        if ($a === null) {
            throw ValidationException::withMessages(['application_id' => [(string) trans('validation.exists', ['attribute' => 'application_id'])]]);
        }
        if (in_array((string) $a->status, ['rejected', 'withdrawn', 'hired'], true)) {
            throw new AyniException('application_closed', 422, (string) trans('interviews.application_closed'));
        }

        return $a;
    }

    /**
     * Correo del candidato y de los entrevistadores, cifrados para el evento.
     *
     * @return array{candidate_email_enc: string|null, candidate_name: string, interviewer_emails_enc: list<string>}
     */
    private function recipients(string $interviewId, \stdClass $application): array
    {
        $emails = DB::table('interview_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.interview_id', $interviewId)
            ->whereNotNull('u.email')->pluck('u.email')->map(fn ($e) => Crypt::encryptString((string) $e))->all();
        $emails = array_values($emails);

        return ['candidate_email_enc' => is_string($application->email) && $application->email !== '' ? Crypt::encryptString((string) $application->email) : null,
            'candidate_name' => trim($application->first_names.' '.$application->surnames), 'interviewer_emails_enc' => $emails];
    }

    private function notify(string $event, string $id, \stdClass $application, string $token, string $origin): void
    {
        $r = $this->find($id);
        $this->outbox->record($event, 'interview', $id, ['interview_id' => $id, 'application_id' => (string) $application->id,
            'job_title' => (string) $application->title, 'starts_at' => self::iso($r->scheduled_start), 'ends_at' => self::iso($r->scheduled_end),
            'mode' => (string) $r->mode, 'location' => $r->location_text, 'meeting_url' => $r->meeting_url, 'calendar_event_ref' => $r->calendar_event_ref,
            'sequence' => (int) $r->reschedule_count, 'token_enc' => Crypt::encryptString($token), 'origin' => $origin] + $this->recipients($id, $application));
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
