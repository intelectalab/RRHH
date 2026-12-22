<?php

namespace App\Modules\Recruiting\Application;

use App\Modules\Recruiting\Domain\JobOfferStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\TemplateRenderer;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Labor\FutureHires;
use App\Shared\Organization\PositionOccupancy;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use App\Shared\Workflow\ApprovalRequests;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ENT-4 · ENT-5 · ENT-6 · Oferta laboral (ME-07) y contratación del candidato.
 *
 * - La carta oferta sale de una plantilla de tipo «oferta» del generador de documentos (DOC-4) con las variables
 *   {{oferta.nombre}}, {{oferta.cargo}}, {{oferta.salario}}, {{oferta.fecha_ingreso}} y los datos de la empresa; la vista previa es el texto final.
 * - El sueldo se compara con el rango de la vacante: fuera del rango la oferta exige una justificación y queda marcada
 *   (over_band); el flujo de aprobación recibe esa marca para pedir el nivel adicional (RN-ENT-03).
 * - Enviar a aprobación usa el flujo publicado para «job_offer» si existe (WFL-2); sin flujo aprueba quien tenga el
 *   permiso. RN-ENT-04: solo se envía al candidato una oferta aprobada; RN-ENT-08: en una vacante de cupo único no se
 *   envía otra si ya hay una aceptada.
 * - El candidato responde desde un enlace seguro que vence (RN-ENT-05, parámetro): acepta escribiendo su nombre como
 *   firma (queda la evidencia: nombre, fecha, dirección, navegador y huella del texto aceptado) o rechaza con motivo.
 * - RN-ENT-07: una oferta enviada no se edita; se retira y se emite una versión nueva que conserva la anterior.
 * - ENT-6 · Contratar es una acción explícita: abre el pre-ingreso (ONB-1) con los datos de la oferta como propuesta de
 *   alta, reutilizando a la persona si ya existe; el alta de la relación (COL-2) la confirma RRHH al validar el
 *   pre-ingreso, y con ella la posición pasa a ocupada en la fecha de ingreso. Emite candidate.hired y, cubierta la
 *   vacante, cierra las demás postulaciones con el aviso que la organización configure.
 */
final class JobOffers
{
    public const SUBJECT_TYPE = 'job_offer';

    public function __construct(
        private readonly JobOfferStateMachine $machine,
        private readonly TemplateRenderer $renderer,
        private readonly ApprovalRequests $approvals,
        private readonly PositionOccupancy $occupancy,
        private readonly ParameterResolver $parameters,
        private readonly FutureHires $futureHires,
        private readonly JobRequisitions $requisitions,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $application = $this->application(is_string($input['application_id'] ?? null) ? (string) $input['application_id'] : '');
        $requisition = DB::table('job_requisitions')->where('id', $application->job_requisition_id)->first();
        if ($requisition === null) {
            throw ValidationException::withMessages(['application_id' => [(string) trans('validation.exists', ['attribute' => 'application_id'])]]);
        }
        if (DB::table('job_offers')->where('application_id', $application->id)->whereNull('deleted_at')
            ->whereIn('status', ['draft', 'in_review', 'pending_approval', 'approved', 'sent'])->exists()) {
            throw new AyniException('offer_in_progress', 409, (string) trans('interviews.offer_in_progress'));
        }
        $data = $this->validated($input, $requisition, true);

        return DB::transaction(function () use ($application, $requisition, $data, $userId): array {
            $version = (int) DB::table('job_offers')->where('application_id', $application->id)->max('version') + 1;
            $id = (string) DB::table('job_offers')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'application_id' => $application->id,
                'job_requisition_id' => $requisition->id, 'legal_entity_id' => $requisition->legal_entity_id, 'version' => $version,
                'position_id' => $data['position_id'] ?? $requisition->position_id, 'job_profile_id' => $data['job_profile_id'] ?? $requisition->job_profile_id,
                'status' => 'draft', 'created_by_user_id' => $userId, 'replaces_offer_id' => $data['replaces_offer_id'] ?? null]
                + array_diff_key($data, ['position_id' => 1, 'job_profile_id' => 1, 'replaces_offer_id' => 1]));
            $this->render($id);
            $this->audit->record('job_offer.created', 'job_offer', $id, null, $this->auditable(['application_id' => $application->id, 'version' => $version] + $data));

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $o = $this->find($id);
        if ((string) $o->status !== 'draft') {
            throw new AyniException('not_editable', 409, (string) trans('interviews.offer_not_editable'));
        }
        $requisition = DB::table('job_requisitions')->where('id', $o->job_requisition_id)->first();
        $data = $this->validated($input + ['base_salary' => $o->base_salary, 'salary_justification' => $o->salary_justification,
            'document_template_id' => $o->document_template_id, 'proposed_start_date' => $o->proposed_start_date], $requisition, false);

        return DB::transaction(function () use ($id, $o, $data): array {
            DB::table('job_offers')->where('id', $id)->update($data);
            $this->render($id);
            $this->audit->record('job_offer.updated', 'job_offer', $id, $this->auditable(array_intersect_key((array) $o, $data)), $this->auditable($data));

            return $this->show($id);
        });
    }

    /**
     * Transiciones del equipo (ME-07): review, submit, return, approve, send, withdraw.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, array $input = [], string $origin = ''): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : null;
        if (in_array($action, ['return', 'withdraw'], true) && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('interviews.reason_required')]]);
        }

        return DB::transaction(function () use ($id, $action, $userId, $input, $reason, $origin): array {
            $o = DB::table('job_offers')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($o === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $o->status, $action)) {
                throw new InvalidTransitionException((string) $o->status, $this->machine->allowedActions((string) $o->status));
            }
            $flow = $this->activeFlow($id);
            if (in_array($action, ['approve', 'return'], true) && (string) $o->status === 'pending_approval' && $flow !== null && ($input['_from_flow'] ?? false) !== true) {
                throw new AyniException('managed_by_flow', 409, (string) trans('interviews.offer_managed_by_flow'));
            }
            $next = $this->machine->getNextState((string) $o->status, $action);
            $extra = [];
            $event = null;
            $payload = [];
            switch ($action) {
                case 'review':
                    $rendered = $this->render($id);
                    if ($rendered === null || $rendered['unknown'] !== []) {
                        throw new AyniException('template_incomplete', 422, (string) trans('interviews.template_incomplete'), [], ['missing' => $rendered['unknown'] ?? []]);
                    }
                    $event = DomainEventTypes::OFFER_CREATED;
                    break;
                case 'submit':
                    $extra = ['submitted_at' => now(), 'return_reason' => null];
                    break;
                case 'return':
                    $extra = ['return_reason' => $reason, 'workflow_instance_id' => null];
                    if ($flow !== null && ($input['_from_flow'] ?? false) !== true) {
                        $this->approvals->cancel($flow, $reason);
                    }
                    break;
                case 'approve':
                    $extra = ['approved_at' => now(), 'approved_by_user_id' => ($input['_from_flow'] ?? false) === true ? null : $userId];
                    $event = DomainEventTypes::OFFER_APPROVED;
                    break;
                case 'send':
                    $this->assertSendable($o);
                    $days = max(1, (int) ($this->parameters->value('reclutamiento.oferta_vencimiento_dias', $o->legal_entity_id === null ? null : (string) $o->legal_entity_id) ?? 7));
                    $token = Str::random(48);
                    $expires = CarbonImmutable::now()->addDays($days)->endOfDay();
                    $extra = ['sent_at' => now(), 'expires_at' => $expires, 'candidate_token_hash' => hash('sha256', $token)];
                    $event = DomainEventTypes::OFFER_SENT;
                    $candidate = $this->candidateOf((string) $o->application_id);
                    $payload = ['expires_at' => $expires->toIso8601String(), 'token_enc' => Crypt::encryptString($token), 'origin' => $origin,
                        'email_enc' => $candidate->email === null || $candidate->email === '' ? null : Crypt::encryptString((string) $candidate->email),
                        'candidate_name' => trim($candidate->first_names.' '.$candidate->surnames)];
                    break;
                case 'withdraw':
                    $extra = ['withdraw_reason' => $reason, 'candidate_token_hash' => null];
                    $event = DomainEventTypes::OFFER_WITHDRAWN;
                    break;
            }
            DB::table('job_offers')->where('id', $id)->update(['status' => $next] + $extra);
            if ($action === 'send') {
                // La carta enviada lleva su vencimiento.
                $this->render($id);
            }
            if ($action === 'submit' && $userId !== null && $this->hasFlow()) {
                try {
                    $flowId = $this->approvals->start(self::SUBJECT_TYPE, $id, $userId, ['legal_entity_id' => $o->legal_entity_id,
                        'position_id' => $o->position_id, 'over_band' => (bool) $o->over_band, 'currency' => $o->currency]);
                    DB::table('job_offers')->where('id', $id)->update(['workflow_instance_id' => $flowId]);
                } catch (BusinessRuleViolatedException) {
                    // Ningún flujo aplica a esta oferta: la aprueba quien tenga el permiso.
                }
            }
            $this->audit->record('job_offer.'.$action, 'job_offer', $id, ['status' => (string) $o->status], ['status' => $next] + array_filter(['reason' => $reason]), $reason);
            if ($event !== null) {
                $this->outbox->record($event, 'job_offer', $id, ['offer_id' => $id, 'application_id' => (string) $o->application_id] + $payload);
            }

            return $this->show($id);
        });
    }

    /**
     * RN-ENT-07 · Versión nueva de una oferta retirada, rechazada o vencida: copia en borrador que la reemplaza.
     *
     * @return array<string, mixed>
     */
    public function revise(string $id, ?string $userId): array
    {
        $o = $this->find($id);
        if (! in_array((string) $o->status, ['withdrawn', 'declined', 'expired'], true)) {
            throw new InvalidTransitionException((string) $o->status, $this->machine->allowedActions((string) $o->status));
        }

        return $this->create(['application_id' => (string) $o->application_id, 'document_template_id' => $o->document_template_id,
            'base_salary' => $o->base_salary, 'currency' => $o->currency, 'proposed_start_date' => $o->proposed_start_date,
            'contract_type_id' => $o->contract_type_id, 'benefits_text' => $o->benefits_text, 'salary_justification' => $o->salary_justification,
            'position_id' => $o->position_id, 'job_profile_id' => $o->job_profile_id, 'replaces_offer_id' => $id], $userId);
    }

    /** Resultado del flujo de aprobación (WFL-4). */
    public function fromFlow(string $id, string $outcome, ?string $reason): void
    {
        $o = DB::table('job_offers')->where('id', $id)->first();
        if ($o === null || (string) $o->status !== 'pending_approval') {
            return;
        }
        if ($outcome === 'approved') {
            $this->transition($id, 'approve', null, ['_from_flow' => true]);
        } else {
            $this->transition($id, 'return', null, ['_from_flow' => true, 'reason' => $reason ?? (string) trans('interviews.offer_flow_'.$outcome)]);
        }
    }

    /** RN-ENT-05 · Ofertas enviadas cuyo plazo venció: pasan a «Vencida». Devuelve cuántas. */
    public function expireDue(): int
    {
        $n = 0;
        foreach (DB::table('job_offers')->where('status', 'sent')->whereNull('deleted_at')->where('expires_at', '<', now())->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$n): void {
                $o = DB::table('job_offers')->where('id', $id)->lockForUpdate()->first();
                if ($o === null || (string) $o->status !== 'sent') {
                    return;
                }
                DB::table('job_offers')->where('id', $id)->update(['status' => 'expired', 'candidate_token_hash' => null]);
                $this->audit->record('job_offer.expired', 'job_offer', (string) $id, ['status' => 'sent'], ['status' => 'expired']);
                $this->outbox->record(DomainEventTypes::OFFER_EXPIRED, 'job_offer', (string) $id, ['offer_id' => (string) $id, 'application_id' => (string) $o->application_id]);
                $n++;
            });
        }

        return $n;
    }

    // ── Enlace del candidato ───────────────────────────────────────────────────────────────────────────

    public function byToken(string $token): \stdClass
    {
        $o = $token === '' ? null : DB::table('job_offers')->where('candidate_token_hash', hash('sha256', $token))->whereNull('deleted_at')->first();
        if ($o === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $o;
    }

    /**
     * Lo que ve el candidato: el documento final, el vencimiento y si aún puede responder.
     *
     * @return array<string, mixed>
     */
    public function forCandidate(\stdClass $o): array
    {
        $company = DB::table('legal_entities')->where('id', $o->legal_entity_id)->first(['trade_name', 'legal_name']);
        $title = DB::table('job_requisitions')->where('id', $o->job_requisition_id)->value('title');

        return ['company' => $company === null ? null : (string) ($company->trade_name ?? $company->legal_name), 'job_title' => $title,
            'status' => (string) $o->status, 'document' => $o->rendered_body, 'expires_at' => self::iso($o->expires_at),
            'can_respond' => (string) $o->status === 'sent' && ! $this->isExpired($o)];
    }

    /**
     * El candidato acepta (firma escribiendo su nombre) o rechaza con motivo. Queda la evidencia.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function respond(string $token, string $answer, array $input, string $ip, string $userAgent): array
    {
        $o = $this->byToken($token);
        if ((string) $o->status !== 'sent') {
            throw new InvalidTransitionException((string) $o->status, []);
        }
        if ($this->isExpired($o)) {
            // Fuera de plazo: la oferta vence en el acto y no se puede aceptar.
            $this->expireDue();
            throw new AyniException('offer_expired', 409, (string) trans('interviews.offer_expired'));
        }
        $candidate = $this->candidateOf((string) $o->application_id);
        if ($answer === 'accept') {
            $signed = is_string($input['signed_name'] ?? null) ? trim((string) $input['signed_name']) : '';
            if ($signed === '' || ($input['accept_terms'] ?? false) !== true) {
                throw ValidationException::withMessages(['signed_name' => [(string) trans('interviews.signature_required')]]);
            }
            if (mb_strtolower(preg_replace('/\s+/', ' ', $signed) ?? '') !== mb_strtolower(trim($candidate->first_names.' '.$candidate->surnames))) {
                throw ValidationException::withMessages(['signed_name' => [(string) trans('interviews.signature_mismatch')]]);
            }
            $evidence = ['signed_name' => $signed, 'accepted_at' => now()->toIso8601String(), 'ip' => $ip, 'user_agent' => mb_substr($userAgent, 0, 300),
                'document_sha256' => hash('sha256', (string) $o->rendered_body), 'version' => (int) $o->version];
            $update = ['status' => 'accepted', 'responded_at' => now(), 'acceptance_evidence' => json_encode($evidence), 'candidate_token_hash' => null];
            $event = DomainEventTypes::OFFER_ACCEPTED;
        } else {
            $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : '';
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => [(string) trans('interviews.reason_required')]]);
            }
            $update = ['status' => 'declined', 'responded_at' => now(), 'decline_reason' => mb_substr($reason, 0, 1000), 'candidate_token_hash' => null];
            $event = DomainEventTypes::OFFER_DECLINED;
        }
        DB::transaction(function () use ($o, $update, $event, $candidate): void {
            DB::table('job_offers')->where('id', $o->id)->update($update);
            $this->audit->record('job_offer.'.$update['status'], 'job_offer', (string) $o->id, ['status' => 'sent'], ['status' => $update['status']]);
            $this->outbox->record($event, 'job_offer', (string) $o->id, ['offer_id' => (string) $o->id, 'application_id' => (string) $o->application_id,
                'candidate_id' => (string) $candidate->id]);
        });

        $fresh = DB::table('job_offers')->where('id', $o->id)->first();

        return $fresh === null ? [] : $this->forCandidate($fresh);
    }

    // ── ENT-6 · Contratación ───────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input  document_type, document_number (si el candidato no los tiene), contract_type_id, overrides de la propuesta
     * @return array<string, mixed>
     */
    public function hire(string $id, array $input, string $userId, string $origin): array
    {
        $o = $this->find($id);
        if ((string) $o->status !== 'accepted') {
            throw new AyniException('offer_not_accepted', 409, (string) trans('interviews.offer_not_accepted'));
        }
        if ($o->hired_at !== null) {
            throw new AyniException('already_hired', 409, (string) trans('interviews.already_hired'));
        }
        $candidate = $this->candidateOf((string) $o->application_id);
        $errors = [];
        $docType = is_string($input['document_type'] ?? null) ? strtolower((string) $input['document_type']) : null;
        $docNumber = is_string($input['document_number'] ?? null) ? trim((string) $input['document_number']) : null;
        if ($docNumber === null && $candidate->document_number_enc !== null) {
            $docNumber = FieldCipher::decrypt((string) $candidate->document_number_enc);
            $docType ??= 'dni';
        }
        if ($docType === null || ! in_array($docType, ['dni', 'ce', 'passport', 'ptp', 'cpp', 'other'], true)) {
            $errors['document_type'] = [(string) trans('validation.required', ['attribute' => 'document_type'])];
        }
        if ($docNumber === null || mb_strlen($docNumber) < 4 || mb_strlen($docNumber) > 30) {
            $errors['document_number'] = [(string) trans('validation.required', ['attribute' => 'document_number'])];
        }
        $contractType = $input['contract_type_id'] ?? $o->contract_type_id;
        if (! is_string($contractType) || ! DB::table('contract_types')->where('id', $contractType)->exists()) {
            $errors['contract_type_id'] = [(string) trans('validation.required', ['attribute' => 'contract_type_id'])];
        }
        if (! is_string($candidate->email) || filter_var($candidate->email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = [(string) trans('interviews.candidate_email_required')];
        }
        if ($o->proposed_start_date === null || CarbonImmutable::parse((string) $o->proposed_start_date)->isBefore(LocalDate::today())) {
            $errors['proposed_start_date'] = [(string) trans('interviews.start_date_past')];
        }
        if ($errors !== [] || $docType === null || $docNumber === null || ! is_string($contractType)) {
            throw ValidationException::withMessages($errors);
        }
        $surnames = preg_split('/\s+/', trim((string) $candidate->surnames), 2) ?: [''];
        $person = ['first_names' => (string) $candidate->first_names, 'paternal_surname' => (string) $surnames[0],
            'maternal_surname' => $surnames[1] ?? null, 'document_type' => $docType, 'document_number' => $docNumber,
            'personal_email' => (string) $candidate->email, 'mobile_phone' => $candidate->phone];
        // ENT-6 · La persona no se duplica: si ya existe con ese documento, el alta la reutiliza.
        $existing = $this->futureHires->existingPerson($docType, $docNumber);
        $hire = array_filter(['legal_entity_id' => (string) $o->legal_entity_id, 'hire_date' => (string) $o->proposed_start_date,
            'contract_type_id' => $contractType, 'position_id' => $o->position_id, 'job_profile_id' => $o->job_profile_id,
            'org_unit_id' => DB::table('job_requisitions')->where('id', $o->job_requisition_id)->value('org_unit_id'),
            'site_id' => DB::table('job_requisitions')->where('id', $o->job_requisition_id)->value('site_id'),
            'base_salary' => $o->base_salary === null ? null : (string) $o->base_salary, 'person_id' => $existing], fn ($v) => $v !== null);

        return DB::transaction(function () use ($o, $id, $candidate, $person, $hire, $existing, $userId, $origin): array {
            $result = $this->futureHires->startPreboarding($person, $hire, $userId, $origin);
            DB::table('job_offers')->where('id', $id)->update(['hired_at' => now(), 'onboarding_process_id' => $result['process_id']]);
            DB::table('applications')->where('id', $o->application_id)->update(['status' => 'hired']);
            if ($existing !== null && $candidate->person_id === null) {
                DB::table('candidates')->where('id', $candidate->id)->update(['person_id' => $existing]);
            }
            $this->audit->record('candidate.hired', 'job_offer', $id, null, ['application_id' => (string) $o->application_id,
                'onboarding_process_id' => $result['process_id'], 'person_reused' => $existing !== null]);
            $this->outbox->record(DomainEventTypes::CANDIDATE_HIRED, 'candidate', (string) $candidate->id, ['candidate_id' => (string) $candidate->id,
                'job_opening_id' => (string) $o->job_requisition_id, 'offer_id' => $id, 'onboarding_process_id' => $result['process_id'],
                'position_id' => $o->position_id, 'hire_date' => (string) $o->proposed_start_date]);
            $this->closeIfFilled((string) $o->job_requisition_id, (string) $o->application_id, $userId);

            return $this->show($id);
        });
    }

    /**
     * Vacante cubierta: las demás postulaciones activas se cierran con el aviso configurado y la vacante pasa a cubierta.
     */
    private function closeIfFilled(string $requisitionId, string $hiredApplicationId, string $userId): void
    {
        $req = DB::table('job_requisitions')->where('id', $requisitionId)->first();
        if ($req === null) {
            return;
        }
        $hired = DB::table('applications')->where('job_requisition_id', $requisitionId)->where('status', 'hired')->whereNull('deleted_at')->count();
        if ($hired < (int) $req->openings) {
            return;
        }
        $notice = $this->parameters->value('reclutamiento.comunicacion_cierre', $req->legal_entity_id === null ? null : (string) $req->legal_entity_id) ?? 'email';
        $others = DB::table('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')->where('a.job_requisition_id', $requisitionId)
            ->where('a.id', '!=', $hiredApplicationId)->whereNull('a.deleted_at')->whereNotIn('a.status', ['hired', 'rejected', 'withdrawn'])
            ->get(['a.id', 'c.email', 'c.first_names']);
        foreach ($others as $a) {
            DB::table('applications')->where('id', $a->id)->update(['status' => 'rejected', 'rejection_reason_code' => 'position_filled']);
            if ($notice === 'email' && is_string($a->email) && $a->email !== '') {
                $this->outbox->record(DomainEventTypes::APPLICATION_CLOSING_NOTICE, 'application', (string) $a->id, ['application_id' => (string) $a->id,
                    'email_enc' => Crypt::encryptString((string) $a->email), 'first_names' => (string) $a->first_names, 'job_title' => (string) $req->title]);
            }
        }
        $this->audit->record('job_requisition.filled_by_hire', 'job_requisition', $requisitionId, null, ['closed_applications' => $others->count(), 'notice' => $notice]);
        if (in_array((string) $req->status, ['open', 'on_hold'], true)) {
            $this->requisitions->transition($requisitionId, 'close', $userId);
        }
    }

    // ── Consultas ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Vista previa: el documento final tal como lo verá el candidato.
     *
     * @return array{body: string|null, missing: list<string>, template_version_id: string|null}
     */
    public function preview(string $id): array
    {
        $r = $this->render($id);

        return ['body' => $r['body'] ?? null, 'missing' => $r['unknown'] ?? [], 'template_version_id' => $r['template_version_id'] ?? null];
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
    public function present(\stdClass $o): array
    {
        $candidate = DB::table('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')->where('a.id', $o->application_id)
            ->first(['c.id', 'c.first_names', 'c.surnames']);
        $req = DB::table('job_requisitions')->where('id', $o->job_requisition_id)->first(['title', 'code', 'salary_min', 'salary_max', 'currency']);
        $flow = $this->activeFlow((string) $o->id);
        $cur = (string) ($o->currency ?? 'PEN');
        $money = fn ($v) => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => $cur];
        $actions = $this->machine->allowedActions((string) $o->status);
        if ($flow !== null) {
            $actions = array_diff($actions, ['approve', 'return']);
        }
        $actions = array_values(array_diff($actions, ['accept', 'decline', 'expire']));
        if (in_array((string) $o->status, ['withdrawn', 'declined', 'expired'], true)) {
            $actions[] = 'revise';
        }
        if ((string) $o->status === 'accepted' && $o->hired_at === null) {
            $actions[] = 'hire';
        }

        return ['id' => (string) $o->id, 'application_id' => (string) $o->application_id, 'candidate_id' => $candidate?->id,
            'candidate_name' => $candidate === null ? null : trim($candidate->first_names.' '.$candidate->surnames),
            'requisition_id' => $o->job_requisition_id, 'requisition_title' => $req?->title, 'legal_entity_id' => $o->legal_entity_id,
            'position_id' => $o->position_id, 'job_profile_id' => $o->job_profile_id, 'version' => (int) $o->version, 'replaces_offer_id' => $o->replaces_offer_id,
            'template_id' => $o->document_template_id, 'salary' => $money($o->base_salary),
            'salary_band' => $req === null || ($req->salary_min === null && $req->salary_max === null) ? null : ['min' => $money($req->salary_min), 'max' => $money($req->salary_max)],
            'over_band' => (bool) $o->over_band, 'salary_justification' => $o->salary_justification, 'start_date' => $o->proposed_start_date,
            'contract_type_id' => $o->contract_type_id, 'benefits_text' => $o->benefits_text, 'document_body' => $o->rendered_body,
            'status' => (string) $o->status, 'managed_by_flow' => $flow !== null, 'approval' => $flow === null ? null : $this->approvals->summary($flow),
            'return_reason' => $o->return_reason, 'withdraw_reason' => $o->withdraw_reason, 'decline_reason' => $o->decline_reason,
            'sent_at' => self::iso($o->sent_at), 'expires_at' => self::iso($o->expires_at), 'responded_at' => self::iso($o->responded_at),
            'acceptance' => $o->acceptance_evidence === null ? null : json_decode((string) $o->acceptance_evidence, true),
            'hired_at' => self::iso($o->hired_at), 'onboarding_process_id' => $o->onboarding_process_id,
            'allowed_actions' => array_values(array_unique($actions))];
    }

    public function find(string $id): \stdClass
    {
        $o = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('job_offers')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($o === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $o;
    }

    // ── Reglas ─────────────────────────────────────────────────────────────────────────────────────────

    /** RN-ENT-08 y cupo de la posición al enviar. */
    private function assertSendable(\stdClass $o): void
    {
        $req = DB::table('job_requisitions')->where('id', $o->job_requisition_id)->first(['openings']);
        if ($req !== null && (int) $req->openings === 1 && DB::table('job_offers')->where('job_requisition_id', $o->job_requisition_id)
            ->where('status', 'accepted')->where('id', '!=', $o->id)->whereNull('deleted_at')->exists()) {
            throw new AyniException('offer_already_accepted', 409, (string) trans('interviews.offer_already_accepted'));
        }
        if ($o->position_id !== null && $o->proposed_start_date !== null) {
            $this->occupancy->assertAssignable((string) $o->position_id, (string) $o->proposed_start_date);
        }
    }

    /**
     * @return array{title: string, body: string, template_version_id: string, unknown: list<string>}|null
     */
    private function render(string $id): ?array
    {
        $o = $this->find($id);
        if ($o->document_template_id === null) {
            return null;
        }
        $candidate = $this->candidateOf((string) $o->application_id);
        $job = $o->job_profile_id === null ? null : DB::table('job_profiles')->where('id', $o->job_profile_id)->value('name');
        $job ??= DB::table('job_requisitions')->where('id', $o->job_requisition_id)->value('title');
        $values = ['oferta.nombre' => trim($candidate->first_names.' '.$candidate->surnames), 'oferta.cargo' => $job === null ? null : (string) $job,
            'oferta.salario' => $o->base_salary === null ? null : ($o->currency ?? 'PEN').' '.number_format((float) (string) BigDecimal::of((string) $o->base_salary)->toScale(2), 2, '.', ','),
            'oferta.fecha_ingreso' => $o->proposed_start_date === null ? null : CarbonImmutable::parse((string) $o->proposed_start_date)->format('d/m/Y'),
            'oferta.vencimiento' => $o->expires_at === null ? null : CarbonImmutable::parse((string) $o->expires_at)->format('d/m/Y')];
        $r = $this->renderer->renderOffer((string) $o->document_template_id, $values, $o->legal_entity_id === null ? null : (string) $o->legal_entity_id);
        if ($r !== null) {
            // El vencimiento se conoce al enviar: antes de eso no cuenta como dato faltante.
            $r['unknown'] = array_values(array_diff($r['unknown'], $o->expires_at === null ? ['oferta.vencimiento'] : []));
            DB::table('job_offers')->where('id', $id)->update(['rendered_body' => $r['body'], 'document_template_version_id' => $r['template_version_id']]);
        }

        return $r;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?\stdClass $requisition, bool $creating): array
    {
        $errors = [];
        $out = [];
        $template = $input['document_template_id'] ?? ($input['template_id'] ?? null);
        if ($template !== null && (! is_string($template) || ! DB::table('document_templates')->where('id', $template)->where('kind', 'offer')->where('status', 'active')->whereNull('deleted_at')->exists())) {
            $errors['template_id'] = [(string) trans('interviews.offer_template_invalid')];
        } elseif ($creating && $template === null) {
            $errors['template_id'] = [(string) trans('validation.required', ['attribute' => 'template_id'])];
        }
        $out['document_template_id'] = $template;
        $salary = $input['salary'] ?? ($input['base_salary'] ?? null);
        if (is_array($salary)) {
            $salary = $salary['amount'] ?? null;
        }
        if (! is_numeric($salary) || BigDecimal::of((string) $salary)->isNegativeOrZero()) {
            $errors['salary'] = [(string) trans('interviews.invalid_salary')];
        } else {
            $out['base_salary'] = (string) BigDecimal::of((string) $salary)->toScale(2);
        }
        $currency = $input['currency'] ?? (is_array($input['salary'] ?? null) ? ($input['salary']['currency'] ?? null) : null) ?? ($requisition === null ? null : $requisition->currency) ?? 'PEN';
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = [(string) trans('validation.in', ['attribute' => 'currency'])];
        }
        $out['currency'] = $currency;
        $start = $input['start_date'] ?? ($input['proposed_start_date'] ?? null);
        if (! is_string($start) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1 || CarbonImmutable::parse($start)->isBefore(LocalDate::today())) {
            $errors['start_date'] = [(string) trans('interviews.start_date_past')];
        }
        $out['proposed_start_date'] = $start;
        foreach (['contract_type_id' => 'contract_types', 'position_id' => 'positions', 'job_profile_id' => 'job_profiles'] as $k => $table) {
            if (array_key_exists($k, $input) && $input[$k] !== null) {
                if (! is_string($input[$k]) || ! DB::table($table)->where('id', $input[$k])->exists()) {
                    $errors[$k] = [(string) trans('validation.exists', ['attribute' => $k])];
                }
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('benefits_text', $input)) {
            $out['benefits_text'] = is_string($input['benefits_text']) ? mb_substr($input['benefits_text'], 0, 5000) : null;
        }
        if (array_key_exists('replaces_offer_id', $input)) {
            $out['replaces_offer_id'] = $input['replaces_offer_id'];
        }
        $justification = is_string($input['salary_justification'] ?? null) ? trim((string) $input['salary_justification']) : null;
        $out['salary_justification'] = $justification === '' ? null : $justification;
        // ENT-4 · Dentro de la banda de la vacante, o con justificación.
        $over = false;
        if (isset($out['base_salary']) && $requisition !== null) {
            $amount = BigDecimal::of($out['base_salary']);
            $over = ($requisition->salary_max !== null && $amount->isGreaterThan(BigDecimal::of((string) $requisition->salary_max)))
                || ($requisition->salary_min !== null && $amount->isLessThan(BigDecimal::of((string) $requisition->salary_min)));
            if ($over && $out['salary_justification'] === null) {
                $errors['salary_justification'] = [(string) trans('interviews.justification_required')];
            }
        }
        $out['over_band'] = $over;
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private function application(string $id): \stdClass
    {
        $a = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('applications')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($a === null) {
            throw ValidationException::withMessages(['application_id' => [(string) trans('validation.exists', ['attribute' => 'application_id'])]]);
        }
        if (in_array((string) $a->status, ['rejected', 'withdrawn', 'hired'], true)) {
            throw new AyniException('application_closed', 422, (string) trans('interviews.application_closed'));
        }

        return $a;
    }

    private function candidateOf(string $applicationId): \stdClass
    {
        $c = DB::table('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')->where('a.id', $applicationId)
            ->first(['c.id', 'c.first_names', 'c.surnames', 'c.email', 'c.phone', 'c.person_id', 'c.document_number_enc']);
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $c;
    }

    private function isExpired(\stdClass $o): bool
    {
        return $o->expires_at !== null && CarbonImmutable::parse((string) $o->expires_at)->isPast();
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
     * El sueldo no va en claro a la auditoría (campo sensible).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        foreach (['base_salary', 'rendered_body'] as $k) {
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
