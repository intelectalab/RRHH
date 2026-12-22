<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-8 · Movilidad interna y referidos (E-14).
 *
 * - El colaborador ve las vacantes publicadas en el canal interno y postula desde su portal: su ficha de candidato se
 *   enlaza con su persona y su relación laboral (fuente «interna»).
 * - Confidencialidad: el jefe actual no se entera de la postulación hasta la etapa que define la política
 *   (reclutamiento.aviso_jefe_postulacion_interna); al llegar a ella se le avisa una sola vez.
 * - RN-ATS-10: el colaborador refiere a alguien para una vacante abierta; queda con fuente «referido» y el referente
 *   solo ve el estado general (recibido, en proceso, contratado o cerrado), nunca etapas, notas ni motivos.
 */
final class InternalMobility
{
    public function __construct(
        private readonly Applications $applications,
        private readonly Candidates $candidates,
        private readonly ApplicationForms $forms,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Vacantes internas abiertas (canal interno publicado), con lo que el colaborador ya hizo en cada una.
     *
     * @param  array{id: string, person_id: string, legal_entity_id: string}  $employment
     * @return array<string, mixed>
     */
    public function internalJobs(array $employment): array
    {
        $now = now();
        $jobs = DB::table('job_postings AS p')->join('job_requisitions AS r', 'r.id', '=', 'p.job_requisition_id')
            ->leftJoin('sites AS s', 's.id', '=', 'r.site_id')
            ->whereNull('p.deleted_at')->whereNull('r.deleted_at')->where('p.channel', 'internal')->where('p.status', 'published')->where('r.status', 'open')
            ->where(fn ($w) => $w->whereNull('p.expires_at')->orWhere('p.expires_at', '>', $now))
            ->orderByDesc('p.published_at')->limit(100)
            ->get(['r.id', 'r.code', 'r.title', 'r.description', 'r.requirements', 'r.work_modality', 's.name AS site_name', 'p.expires_at']);
        $mine = DB::table('applications AS a')->join('candidates AS c', 'c.id', '=', 'a.candidate_id')->where('c.person_id', $employment['person_id'])
            ->whereNull('a.deleted_at')->pluck('a.status', 'a.job_requisition_id');
        $reward = $this->parameters->value('reclutamiento.recompensa_referido', $employment['legal_entity_id']);

        return ['jobs' => array_values($jobs->map(fn ($j) => ['requisition_id' => (string) $j->id, 'code' => (string) $j->code, 'title' => (string) $j->title,
            'description' => $j->description, 'requirements' => $j->requirements, 'modality' => $j->work_modality, 'location' => $j->site_name,
            'closes_at' => $j->expires_at === null ? null : CarbonImmutable::parse((string) $j->expires_at)->toIso8601String(),
            'my_application_status' => isset($mine[$j->id]) ? Applications::generalStatus((string) $mine[$j->id]) : null])->all()),
            'referral_reward' => is_string($reward) && $reward !== '' ? $reward : null, 'privacy' => $this->forms->privacyNotice()];
    }

    /**
     * El colaborador postula a una vacante interna.
     *
     * @param  array{id: string, person_id: string, legal_entity_id: string}  $employment
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function applyInternal(array $employment, string $userId, string $requisitionId, array $input): array
    {
        $r = $this->internalRequisition($requisitionId);
        $privacy = $this->forms->privacyNotice();
        if (($input['consent'] ?? false) !== true || ($input['consent_version'] ?? null) !== $privacy['version']) {
            throw new AyniException('consent_required', 422, (string) trans('recruiting.applications.consent_required'), [
                ['field' => 'consent', 'rule' => 'accepted', 'message' => (string) trans('recruiting.applications.consent_required')]]);
        }
        $form = $this->forms->forRequisition($r);
        $evaluated = $this->forms->evaluate($form, $input['answers'] ?? []);
        $person = DB::table('people')->where('id', $employment['person_id'])->first(['first_names', 'paternal_surname', 'maternal_surname']);
        $email = DB::table('users')->where('id', $userId)->value('email');

        return DB::transaction(function () use ($r, $employment, $userId, $input, $evaluated, $privacy, $person, $email): array {
            $existing = $this->candidates->findExisting(null, null, $employment['person_id']);
            if ($existing !== null && DB::table('applications')->where('candidate_id', $existing->id)->where('job_requisition_id', $r->id)->whereNull('deleted_at')->exists()) {
                throw new AyniException('already_applied', 409, (string) trans('recruiting.applications.already_applied'));
            }
            [$candidateId] = $this->candidates->upsertFromApplication(['first_names' => (string) ($person->first_names ?? ''), 'surnames' => trim(($person->paternal_surname ?? '').' '.($person->maternal_surname ?? '')),
                'email' => is_string($email) ? $email : null, 'person_id' => $employment['person_id'], 'employment_id' => $employment['id'],
                'is_internal' => true, 'source' => 'internal'], $userId);
            $consentId = $this->applications->consent($candidateId, $privacy, null, null, false, 'portal');
            $note = is_string($input['message'] ?? null) ? mb_substr(trim((string) $input['message']), 0, 1000) : null;
            $id = $this->applications->insert($r, $candidateId, ['source' => 'internal', 'is_internal' => true, 'consent_id' => $consentId,
                'answers' => json_encode($evaluated['answers'] + ($note === null || $note === '' ? [] : ['_message' => $note])),
                'flagged_for_review' => $evaluated['flags'] !== [], 'review_flags' => $evaluated['flags'] === [] ? null : json_encode($evaluated['flags'])],
                $userId, (string) trans('recruiting.applications.internal_note'));
            $this->audit->record('application.internal_applied', 'application', $id, null, ['requisition_id' => (string) $r->id]);
            $this->outbox->record(DomainEventTypes::CANDIDATE_APPLIED, 'application', $id, ['application_id' => $id, 'candidate_id' => $candidateId,
                'requisition_id' => (string) $r->id, 'internal' => true]);

            return ['application_id' => $id, 'requisition_id' => (string) $r->id, 'status' => 'received'];
        });
    }

    /**
     * RN-ATS-10 · El colaborador refiere a una persona para una vacante abierta (portal o interna).
     *
     * @param  array{id: string, person_id: string, legal_entity_id: string}  $employment
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function refer(array $employment, string $userId, array $input): array
    {
        $requisitionId = is_string($input['requisition_id'] ?? null) ? (string) $input['requisition_id'] : '';
        $r = preg_match('/^[0-9a-f-]{36}$/i', $requisitionId) === 1
            ? DB::table('job_requisitions')->where('id', $requisitionId)->whereNull('deleted_at')->where('status', 'open')->first() : null;
        if ($r === null) {
            throw ValidationException::withMessages(['requisition_id' => [(string) trans('recruiting.applications.requisition_not_open')]]);
        }
        $data = $this->candidates->validated(array_intersect_key($input, array_flip(['first_name', 'last_name', 'email', 'phone'])), true);
        $relationship = is_string($input['relationship'] ?? null) ? mb_substr(trim((string) $input['relationship']), 0, 120) : null;
        $note = is_string($input['note'] ?? null) ? mb_substr(trim((string) $input['note']), 0, 1000) : null;
        $cv = is_array($input['cv'] ?? null) ? $input['cv'] : null;

        return DB::transaction(function () use ($r, $employment, $userId, $data, $relationship, $note, $cv): array {
            $existing = $this->candidates->findExisting(null, $data['email'] ?? null);
            if ($existing !== null && DB::table('applications')->where('candidate_id', $existing->id)->where('job_requisition_id', $r->id)->whereNull('deleted_at')->exists()) {
                throw new AyniException('already_applied', 409, (string) trans('recruiting.referrals.already_in_process'));
            }
            $fileId = $this->candidates->storeCv($cv);
            [$candidateId] = $this->candidates->upsertFromApplication($data + ['source' => 'referral', 'source_detail' => $relationship]
                + ($fileId === null ? [] : ['cv_file_id' => $fileId]), $userId);
            $referralId = (string) DB::table('referrals')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'referrer_employment_id' => $employment['id'],
                'candidate_id' => $candidateId, 'job_requisition_id' => $r->id, 'referred_name' => trim(($data['first_names'] ?? '').' '.($data['surnames'] ?? '')),
                'referred_contact_enc' => Crypt::encryptString((string) json_encode(['email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null])),
                'relationship' => $relationship, 'status' => 'submitted', 'note' => $note]);
            $appId = $this->applications->insert($r, $candidateId, ['source' => 'referral', 'referral_id' => $referralId], $userId,
                (string) trans('recruiting.referrals.note'));
            DB::table('referrals')->where('id', $referralId)->update(['application_id' => $appId]);
            $this->audit->record('referral.created', 'referral', $referralId, null, ['requisition_id' => (string) $r->id, 'candidate_id' => $candidateId]);

            return $this->presentReferral((string) $referralId);
        });
    }

    /**
     * Referidos del colaborador con su estado general.
     *
     * @return list<array<string, mixed>>
     */
    public function myReferrals(string $employmentId): array
    {
        return array_values(DB::table('referrals')->where('referrer_employment_id', $employmentId)->orderByDesc('created_at')->limit(200)->pluck('id')
            ->map(fn ($id) => $this->presentReferral((string) $id))->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function presentReferral(string $id): array
    {
        $f = DB::table('referrals AS f')->leftJoin('job_requisitions AS r', 'r.id', '=', 'f.job_requisition_id')
            ->leftJoin('applications AS a', 'a.id', '=', 'f.application_id')->where('f.id', $id)
            ->first(['f.id', 'f.referred_name', 'f.relationship', 'f.status', 'f.created_at', 'r.title', 'a.status AS application_status']);
        if ($f === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        // Solo el estado general: nunca etapa, notas ni motivo de descarte.
        $general = $f->application_status === null ? 'received' : Applications::generalStatus((string) $f->application_status);

        return ['id' => (string) $f->id, 'referred_name' => (string) $f->referred_name, 'relationship' => $f->relationship, 'requisition_title' => $f->title,
            'status' => $general, 'created_at' => CarbonImmutable::parse((string) $f->created_at)->toIso8601String()];
    }

    /**
     * Aviso al jefe actual cuando la postulación interna llega a la etapa de la política (una sola vez).
     *
     * @return list<string> usuarios a avisar
     */
    public function managerNotice(string $applicationId, ?string $stageKind): array
    {
        $a = DB::table('applications')->where('id', $applicationId)->first();
        if ($a === null || ! (bool) $a->is_internal || $a->manager_notified_at !== null || $stageKind === null) {
            return [];
        }
        $c = DB::table('candidates')->where('id', $a->candidate_id)->first(['employment_id']);
        $r = DB::table('job_requisitions')->where('id', $a->job_requisition_id)->first(['legal_entity_id']);
        if ($c === null || $c->employment_id === null) {
            return [];
        }
        $policy = $this->parameters->value('reclutamiento.aviso_jefe_postulacion_interna', $r === null ? null : (string) $r->legal_entity_id);
        $policy = is_string($policy) ? $policy : 'offer';
        if ($policy === 'never' || ! isset(Pipelines::KIND_ORDER[$policy]) || (Pipelines::KIND_ORDER[$stageKind] ?? -1) < Pipelines::KIND_ORDER[$policy]) {
            return [];
        }
        $managerEmployment = app(MasterData::class)->managerAt((string) $c->employment_id, LocalDate::string());
        $userIds = $managerEmployment === null ? [] : DB::table('users')->join('employments AS e', 'e.person_id', '=', 'users.person_id')
            ->where('e.id', $managerEmployment)->whereNull('users.deleted_at')->pluck('users.id')->map(fn ($v) => (string) $v)->all();
        DB::table('applications')->where('id', $applicationId)->update(['manager_notified_at' => now()]);

        return array_values($userIds);
    }

    private function internalRequisition(string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('job_requisitions AS r')->where('r.id', $id)->whereNull('r.deleted_at')->where('r.status', 'open')
            ->whereExists(fn ($q) => $q->from('job_postings AS p')->whereColumn('p.job_requisition_id', 'r.id')->where('p.channel', 'internal')
                ->where('p.status', 'published')->whereNull('p.deleted_at'))->first(['r.*']) : null;
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $r;
    }
}
