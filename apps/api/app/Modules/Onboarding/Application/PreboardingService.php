<?php

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingDocument;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingSubmission;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\DocumentArchive;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Labor\NewHires;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Security\BlindIndex;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ONB-1 · ONB-2 · Pre-ingreso del futuro colaborador.
 *
 * - RRHH registra el pre-ingreso con los datos básicos y la propuesta de alta; el futuro colaborador recibe un
 *   enlace personal en su correo (no necesita correo corporativo ni cuenta) y entra verificando su documento y un
 *   código de un solo uso. Su acceso se limita a su expediente (RN-ONB-06).
 * - Completa datos personales, dirección, contacto de emergencia y cuenta de pago, y sube los documentos pedidos.
 *   Todo queda cifrado en el expediente hasta la validación; no toca la ficha.
 * - RRHH revisa cada sección y documento: aprueba u observa con motivo (vuelve al futuro colaborador). Cada decisión
 *   guarda quién y cuándo. Con todo aprobado confirma el alta: la relación se crea por el mismo caso de uso del
 *   ingreso (COL-2, emite employee.hired), los datos entran a la ficha y los documentos al legajo.
 */
final class PreboardingService
{
    public const SECTIONS = ['personal', 'emergency_contact', 'bank_account'];

    private const MAX_CODE_ATTEMPTS = 5;

    private const SESSION_MINUTES = 120;

    public function __construct(
        private readonly NewHires $hires,
        private readonly FileService $files,
        private readonly DocumentArchive $archive,
        private readonly ParameterResolver $parameters,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $person  first_names, paternal_surname, maternal_surname, document_type, document_number, personal_email, mobile_phone
     * @param  array<string, mixed>  $hire  propuesta de alta (legal_entity_id, hire_date, contract_type_id…)
     * @param  list<array{code: string, title: string}>  $documents
     * @return array{process: OnboardingProcess, submission: PreboardingSubmission}
     */
    public function invite(array $person, array $hire, array $documents, ?string $userId, string $origin): array
    {
        $documentHash = BlindIndex::for('national_id', (string) $person['document_type'].':'.(string) $person['document_number']);
        $open = PreboardingSubmission::query()->where('document_hash', $documentHash)
            ->whereIn('onboarding_process_id', OnboardingProcess::query()->where('status', 'preboarding')->select('id'))->exists();
        if ($open) {
            throw new AyniException('conflict', 409, (string) trans('onboarding.preboarding.already_open'));
        }

        return DB::transaction(function () use ($person, $hire, $documents, $origin, $documentHash): array {
            $process = new OnboardingProcess;
            $process->fill(['kind' => 'onboarding', 'status' => 'preboarding', 'reference_date' => $hire['hire_date'],
                'legal_entity_id' => $hire['legal_entity_id'], 'hire_proposal' => $hire])->save();
            $token = Str::random(48);
            $submission = new PreboardingSubmission;
            $submission->fill([
                'onboarding_process_id' => $process->id, 'access_token_hash' => hash('sha256', $token), 'document_hash' => $documentHash,
                'personal_data_enc' => FieldCipher::encrypt((string) json_encode(['identity' => $person, 'personal' => null], JSON_THROW_ON_ERROR)),
                'status' => 'invited', 'invited_at' => now(), 'expires_at' => $this->linkExpiry((string) $hire['legal_entity_id']), 'review' => [],
            ])->save();
            foreach ($documents as $doc) {
                (new PreboardingDocument)->fill(['preboarding_submission_id' => $submission->id, 'document_code' => $doc['code'], 'title' => $doc['title'], 'status' => 'requested'])->save();
            }
            $this->audit->record('preboarding.invited', 'onboarding_process', (string) $process->id, null, [
                'hire_date' => $hire['hire_date'], 'legal_entity_id' => $hire['legal_entity_id'], 'documents' => array_column($documents, 'code'),
            ]);
            $this->sendLink($process, $submission, $token, (string) $person['personal_email'], $origin);

            return ['process' => $process->refresh(), 'submission' => $submission->refresh()];
        });
    }

    /** Nuevo enlace (el anterior deja de valer) y sesión cerrada. */
    public function resend(OnboardingProcess $process, string $origin): PreboardingSubmission
    {
        $this->assertPreboarding($process);
        $submission = $this->submissionOf($process);
        $token = Str::random(48);

        return DB::transaction(function () use ($process, $submission, $token, $origin): PreboardingSubmission {
            $submission->forceFill(['access_token_hash' => hash('sha256', $token), 'session_token_hash' => null, 'session_expires_at' => null,
                'code_hash' => null, 'code_attempts' => 0, 'invited_at' => now(), 'expires_at' => $this->linkExpiry($process->legal_entity_id)])->save();
            $this->audit->record('preboarding.invitation_resent', 'onboarding_process', (string) $process->id, null, null);
            $this->sendLink($process, $submission, $token, (string) ($this->identity($submission)['personal_email'] ?? ''), $origin);

            return $submission->refresh();
        });
    }

    // ── Lado del futuro colaborador (enlace personal) ──────────────────────────────────────────────────

    /** Expediente vigente del enlace; 404 si no existe, venció o el proceso ya no está en pre-ingreso. */
    public function byToken(string $token): PreboardingSubmission
    {
        $submission = PreboardingSubmission::query()->where('access_token_hash', hash('sha256', $token))->first();
        $process = $submission === null ? null : OnboardingProcess::query()->find($submission->onboarding_process_id);
        if (! $submission instanceof PreboardingSubmission || ! $process instanceof OnboardingProcess || $process->status !== 'preboarding'
            || $submission->status === 'validated' || ($submission->expires_at !== null && ! $submission->expires_at->isFuture())) {
            throw new AyniException('not_found', 404, (string) trans('onboarding.preboarding.link_invalid'));
        }

        return $submission;
    }

    /** Envía el código de un solo uso al correo personal si el documento coincide con el del pre-ingreso. */
    public function requestCode(PreboardingSubmission $submission, string $documentType, string $documentNumber): void
    {
        if (! hash_equals((string) $submission->document_hash, BlindIndex::for('national_id', $documentType.':'.$documentNumber))) {
            throw ValidationException::withMessages(['document_number' => [(string) trans('onboarding.preboarding.document_mismatch')]]);
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $process = OnboardingProcess::query()->findOrFail($submission->onboarding_process_id);
        $minutes = (int) ($this->parameters->value('onboarding.codigo_verificacion_minutos', $process->legal_entity_id) ?? 15);
        DB::transaction(function () use ($submission, $code, $minutes): void {
            $submission->forceFill(['code_hash' => $this->codeHash($submission, $code), 'code_expires_at' => now()->addMinutes(max(1, $minutes)), 'code_attempts' => 0])->save();
            $this->outbox->record(DomainEventTypes::PREBOARDING_CODE_REQUESTED, 'preboarding_submission', (string) $submission->id, [
                'process_id' => $submission->onboarding_process_id, 'submission_id' => $submission->id, 'code_enc' => Crypt::encryptString($code),
                'email_enc' => Crypt::encryptString((string) ($this->identity($submission)['personal_email'] ?? '')), 'minutes' => $minutes,
            ]);
        });
    }

    /**
     * Documento y código correctos → sesión temporal del expediente.
     *
     * @return array{session_token: string, expires_at: string}
     */
    public function openSession(PreboardingSubmission $submission, string $code): array
    {
        if ($submission->code_hash === null || $submission->code_expires_at === null || $submission->code_expires_at->isPast()
            || (int) $submission->code_attempts >= self::MAX_CODE_ATTEMPTS) {
            throw new AyniException('code_expired', 422, (string) trans('onboarding.preboarding.code_expired'));
        }
        if (! hash_equals((string) $submission->code_hash, $this->codeHash($submission, $code))) {
            $submission->forceFill(['code_attempts' => (int) $submission->code_attempts + 1])->save();
            throw ValidationException::withMessages(['code' => [(string) trans('onboarding.preboarding.code_invalid')]]);
        }
        $session = Str::random(48);
        $expires = now()->addMinutes(self::SESSION_MINUTES);
        $submission->forceFill(['session_token_hash' => hash('sha256', $session), 'session_expires_at' => $expires, 'code_hash' => null,
            'status' => $submission->status === 'invited' ? 'in_progress' : $submission->status])->save();

        return ['session_token' => $session, 'expires_at' => $expires->toIso8601String()];
    }

    public function assertSession(PreboardingSubmission $submission, ?string $session): void
    {
        if ($session === null || $submission->session_token_hash === null || $submission->session_expires_at === null
            || $submission->session_expires_at->isPast() || ! hash_equals((string) $submission->session_token_hash, hash('sha256', $session))) {
            throw new AyniException('unauthenticated', 401, (string) trans('onboarding.preboarding.session_required'));
        }
    }

    /**
     * Guarda las secciones que envía el futuro colaborador. Una sección aprobada ya no se cambia; tras enviar, solo
     * se corrigen las observadas.
     *
     * @param  array<string, array<string, mixed>|null>  $sections
     */
    public function save(PreboardingSubmission $submission, array $sections): PreboardingSubmission
    {
        $review = (array) ($submission->review ?? []);
        foreach (array_keys($sections) as $section) {
            $state = $review[$section]['status'] ?? null;
            $locked = $state === 'approved' || (in_array($submission->status, ['submitted', 'validated'], true)) || ($submission->status === 'rejected' && $state !== 'observed');
            if ($locked) {
                throw new AyniException('section_locked', 409, (string) trans('onboarding.preboarding.section_locked', ['section' => $section]));
            }
        }
        $data = $this->decrypt($submission);
        if (array_key_exists('personal', $sections)) {
            $data['personal'] = $sections['personal'];
            $submission->personal_data_enc = FieldCipher::encrypt((string) json_encode($data, JSON_THROW_ON_ERROR));
        }
        if (array_key_exists('bank_account', $sections)) {
            $submission->bank_data_enc = $sections['bank_account'] === null ? null : FieldCipher::encrypt((string) json_encode($sections['bank_account'], JSON_THROW_ON_ERROR));
        }
        if (array_key_exists('emergency_contact', $sections)) {
            $submission->emergency_contact_enc = $sections['emergency_contact'] === null ? null : FieldCipher::encrypt((string) json_encode($sections['emergency_contact'], JSON_THROW_ON_ERROR));
        }
        foreach (array_keys($sections) as $section) {
            if (($review[$section]['status'] ?? null) === 'observed') {
                $review[$section]['status'] = 'corrected';
            }
        }
        $submission->review = $review;
        $submission->save();

        return $submission->refresh();
    }

    public function upload(PreboardingSubmission $submission, string $code, string $contents, string $fileName, string $mime): PreboardingDocument
    {
        $doc = PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->where('document_code', $code)->first();
        if (! $doc instanceof PreboardingDocument) {
            throw new AyniException('not_found', 404, (string) trans('onboarding.preboarding.document_unknown'));
        }
        if ($doc->status === 'approved' || in_array($submission->status, ['submitted', 'validated'], true) || ($submission->status === 'rejected' && $doc->status !== 'observed')) {
            throw new AyniException('section_locked', 409, (string) trans('onboarding.preboarding.section_locked', ['section' => $doc->title]));
        }

        return DB::transaction(function () use ($doc, $contents, $fileName, $mime): PreboardingDocument {
            $file = $this->files->upload($contents, $fileName, $mime, TenancyScope::requireTenant(), null, StoredFile::CLASSIFICATION_RESTRICTED);
            $doc->forceFill(['stored_file_id' => $file->id, 'status' => 'uploaded', 'uploaded_at' => now()])->save();

            return $doc->refresh();
        });
    }

    /** Envía el expediente a revisión: datos personales y contacto completos, y cada documento pedido subido. */
    public function submit(PreboardingSubmission $submission): PreboardingSubmission
    {
        if (! in_array($submission->status, ['invited', 'in_progress', 'rejected'], true)) {
            throw new InvalidTransitionException((string) $submission->status, []);
        }
        $data = $this->decrypt($submission);
        $missing = [];
        if (empty($data['personal'])) {
            $missing[] = 'personal';
        }
        if ($submission->emergency_contact_enc === null) {
            $missing[] = 'emergency_contact';
        }
        foreach (PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->whereIn('status', ['requested', 'observed'])->get() as $doc) {
            $missing[] = 'document:'.$doc->document_code;
        }
        if ($missing !== []) {
            throw new AyniException('preboarding_incomplete', 422, (string) trans('onboarding.preboarding.incomplete'), [], ['missing' => $missing]);
        }

        return DB::transaction(function () use ($submission): PreboardingSubmission {
            $submission->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
            $this->outbox->record(DomainEventTypes::PREBOARDING_SUBMITTED, 'preboarding_submission', (string) $submission->id, [
                'process_id' => $submission->onboarding_process_id, 'submission_id' => $submission->id,
            ]);

            return $submission->refresh();
        });
    }

    // ── Revisión de RRHH (ONB-2) ───────────────────────────────────────────────────────────────────────

    public function reviewSection(OnboardingProcess $process, string $section, string $decision, ?string $reason, string $userId): PreboardingSubmission
    {
        $submission = $this->reviewable($process);

        return DB::transaction(function () use ($process, $submission, $section, $decision, $reason, $userId): PreboardingSubmission {
            $review = (array) ($submission->review ?? []);
            $before = $review[$section] ?? null;
            $review[$section] = ['status' => $decision === 'approve' ? 'approved' : 'observed', 'reason' => $reason, 'by' => $userId, 'at' => now()->toIso8601String()];
            $submission->review = $review;
            if ($decision === 'observe') {
                $submission->status = 'rejected';
            }
            $submission->save();
            $this->audit->record('preboarding.section_'.($decision === 'approve' ? 'approved' : 'observed'), 'onboarding_process', (string) $process->id,
                $before === null ? null : [$section => $before], [$section => $review[$section]], $reason);
            if ($decision === 'observe') {
                $this->observed($submission, $section, (string) $reason);
            }

            return $submission->refresh();
        });
    }

    public function reviewDocument(OnboardingProcess $process, PreboardingDocument $doc, string $decision, ?string $reason, string $userId): PreboardingDocument
    {
        $submission = $this->reviewable($process);
        if ($decision === 'approve' && $doc->status !== 'uploaded') {
            throw new InvalidTransitionException((string) $doc->status, $doc->status === 'uploaded' ? ['approve', 'observe'] : []);
        }

        return DB::transaction(function () use ($submission, $doc, $decision, $reason, $userId): PreboardingDocument {
            $from = (string) $doc->status;
            $doc->forceFill(['status' => $decision === 'approve' ? 'approved' : 'observed', 'observation' => $decision === 'observe' ? $reason : null,
                'reviewed_by_user_id' => $userId, 'reviewed_at' => now()])->save();
            $this->audit->record('preboarding.document_'.($decision === 'approve' ? 'approved' : 'observed'), 'preboarding_document', (string) $doc->id,
                ['status' => $from], ['status' => $doc->status, 'document_code' => $doc->document_code], $reason);
            if ($decision === 'observe') {
                $submission->forceFill(['status' => 'rejected'])->save();
                $this->observed($submission, 'document:'.$doc->document_code, (string) $reason);
            }

            return $doc->refresh();
        });
    }

    /**
     * Confirma el alta con todo aprobado: relación laboral (COL-2), datos a la ficha y documentos al legajo.
     *
     * @param  array<string, mixed>  $extra  base_salary, pay_frequency, employee_code (opcionales)
     * @return array{employment_id: string, person_id: string, applied: list<string>}
     */
    public function confirmHire(OnboardingProcess $process, array $extra, string $userId, bool $canSetSalary): array
    {
        $submission = $this->reviewable($process);
        $data = $this->decrypt($submission);
        $review = (array) ($submission->review ?? []);
        $pending = [];
        foreach (self::SECTIONS as $section) {
            $has = match ($section) {
                'personal' => ! empty($data['personal']),
                'emergency_contact' => $submission->emergency_contact_enc !== null,
                default => $submission->bank_data_enc !== null,
            };
            if ($has && ($review[$section]['status'] ?? null) !== 'approved') {
                $pending[] = $section;
            }
        }
        foreach (PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->where('status', '!=', 'approved')->get() as $doc) {
            $pending[] = 'document:'.$doc->document_code;
        }
        if ($submission->status !== 'submitted' || $pending !== []) {
            throw new AyniException('preboarding_not_validated', 422, (string) trans('onboarding.preboarding.not_validated'), [], ['pending' => $pending]);
        }
        $identity = (array) ($data['identity'] ?? []);
        $personal = (array) ($data['personal'] ?? []);
        $proposal = (array) ($process->hire_proposal ?? []);

        return DB::transaction(function () use ($process, $submission, $identity, $personal, $proposal, $extra, $userId, $canSetSalary): array {
            $person = array_filter([
                'first_names' => $identity['first_names'] ?? null, 'paternal_surname' => $identity['paternal_surname'] ?? null,
                'maternal_surname' => $identity['maternal_surname'] ?? null, 'document_type' => $identity['document_type'] ?? null,
                'document_number' => $identity['document_number'] ?? null, 'personal_email' => $personal['personal_email'] ?? ($identity['personal_email'] ?? null),
                'mobile_phone' => $personal['mobile_phone'] ?? ($identity['mobile_phone'] ?? null), 'birth_date' => $personal['birth_date'] ?? null,
                'nationality_code' => $personal['nationality_code'] ?? null, 'marital_status' => $personal['marital_status'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
            $hired = $this->hires->hire(array_filter($proposal + $extra, fn ($v) => $v !== null) + ['person' => $person], $userId, $canSetSalary);
            $applied = $this->hires->applyIntake($hired['employment_id'], [
                'address' => is_array($personal['address'] ?? null) ? $personal['address'] : null,
                'emergency_contact' => $submission->emergency_contact_enc === null ? null : (array) json_decode(FieldCipher::decrypt((string) $submission->emergency_contact_enc), true),
                'bank_account' => $submission->bank_data_enc === null ? null : (array) json_decode(FieldCipher::decrypt((string) $submission->bank_data_enc), true),
            ], $userId);
            $this->archiveDocuments($submission, $hired, $userId);
            $process->forceFill(['employment_id' => $hired['employment_id'], 'person_id' => $hired['person_id']])->save();
            $submission->forceFill(['status' => 'validated', 'validated_by_user_id' => $userId, 'validated_at' => now(),
                'session_token_hash' => null, 'session_expires_at' => null, 'expires_at' => now()])->save();
            $this->audit->record('preboarding.hire_confirmed', 'onboarding_process', (string) $process->id, null,
                ['employment_id' => $hired['employment_id'], 'applied' => $applied]);
            $this->outbox->record(DomainEventTypes::PREBOARDING_COMPLETED, 'onboarding_process', (string) $process->id, [
                'process_id' => $process->id, 'submission_id' => $submission->id, 'employment_id' => $hired['employment_id'],
            ]);

            return $hired + ['applied' => $applied];
        });
    }

    // ── Presentación ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo que ve el futuro colaborador de su propio expediente.
     *
     * @return array<string, mixed>
     */
    public function presentForCandidate(PreboardingSubmission $submission, bool $withData): array
    {
        $process = OnboardingProcess::query()->findOrFail($submission->onboarding_process_id);
        $data = $this->decrypt($submission);
        $identity = (array) ($data['identity'] ?? []);
        $out = [
            'first_name' => $identity['first_names'] ?? null,
            'company_name' => DB::table('legal_entities')->where('id', $process->legal_entity_id)->value('trade_name')
                ?? DB::table('legal_entities')->where('id', $process->legal_entity_id)->value('legal_name'),
            'hire_date' => $process->reference_date?->toDateString(), 'status' => $submission->status,
            'expires_at' => $submission->expires_at?->toIso8601String(),
            'currency' => DB::table('legal_entities')->where('id', $process->legal_entity_id)->value('currency'),
        ];
        if ($withData) {
            $out['personal'] = $data['personal'] ?? null;
            $out['emergency_contact'] = $submission->emergency_contact_enc === null ? null : json_decode(FieldCipher::decrypt((string) $submission->emergency_contact_enc), true);
            $out['bank_account'] = $submission->bank_data_enc === null ? null : json_decode(FieldCipher::decrypt((string) $submission->bank_data_enc), true);
            $out['review'] = $this->reviewForCandidate((array) ($submission->review ?? []));
            $out['documents'] = $this->documents($submission, false);
        }

        return $out;
    }

    /**
     * Lo que ve RRHH al revisar (datos sensibles: quien lo pide ya tiene review_preboarding; la lectura se registra).
     *
     * @return array<string, mixed>
     */
    public function presentForReview(OnboardingProcess $process, string $userId): array
    {
        $submission = $this->submissionOf($process);
        $data = $this->decrypt($submission);
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'view', 'data_category' => 'identity_document',
            'subject_person_id' => $process->person_id, 'entity_type' => 'PreboardingSubmission', 'entity_id' => $submission->id,
            'fields' => '{identity,personal,emergency_contact,bank_account}', 'purpose' => 'preboarding_review', 'ip' => request()->ip(),
            'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);

        return [
            'id' => $submission->id, 'status' => $submission->status, 'invited_at' => $submission->invited_at?->toIso8601String(),
            'submitted_at' => $submission->submitted_at?->toIso8601String(), 'validated_at' => $submission->validated_at?->toIso8601String(),
            'expires_at' => $submission->expires_at?->toIso8601String(), 'identity' => $data['identity'] ?? null, 'personal' => $data['personal'] ?? null,
            'emergency_contact' => $submission->emergency_contact_enc === null ? null : json_decode(FieldCipher::decrypt((string) $submission->emergency_contact_enc), true),
            'bank_account' => $submission->bank_data_enc === null ? null : json_decode(FieldCipher::decrypt((string) $submission->bank_data_enc), true),
            'review' => (array) ($submission->review ?? []), 'documents' => $this->documents($submission, true),
            'hire_proposal' => $process->hire_proposal,
        ];
    }

    /**
     * Resumen sin datos sensibles para el listado y el detalle del proceso (avance de lo solicitado, ONB-1).
     *
     * @return array<string, mixed>|null
     */
    public function summary(OnboardingProcess $process): ?array
    {
        $submission = PreboardingSubmission::query()->where('onboarding_process_id', $process->id)->first();
        if (! $submission instanceof PreboardingSubmission) {
            return null;
        }
        $review = (array) ($submission->review ?? []);
        $data = $this->decrypt($submission);
        $sections = [
            'personal' => ! empty($data['personal']), 'emergency_contact' => $submission->emergency_contact_enc !== null,
            'bank_account' => $submission->bank_data_enc !== null,
        ];
        $docs = PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->get(['status']);
        $items = count($sections) + $docs->count();
        $done = count(array_filter($sections)) + $docs->whereIn('status', ['uploaded', 'approved'])->count();

        return [
            'status' => $submission->status, 'full_name' => trim(implode(' ', array_filter([
                $data['identity']['first_names'] ?? null, $data['identity']['paternal_surname'] ?? null, $data['identity']['maternal_surname'] ?? null]))),
            'invited_at' => $submission->invited_at?->toIso8601String(), 'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'expires_at' => $submission->expires_at?->toIso8601String(), 'completion' => intdiv($done * 100, $items),
            'sections' => array_map(fn (string $s, bool $filled): array => ['section' => $s, 'filled' => $filled, 'review' => $review[$s]['status'] ?? null],
                array_keys($sections), array_values($sections)),
            'documents' => ['requested' => $docs->count(), 'uploaded' => $docs->whereIn('status', ['uploaded', 'approved'])->count(),
                'approved' => $docs->where('status', 'approved')->count(), 'observed' => $docs->where('status', 'observed')->count()],
        ];
    }

    public function submissionOf(OnboardingProcess $process): PreboardingSubmission
    {
        $submission = PreboardingSubmission::query()->where('onboarding_process_id', $process->id)->first();
        if (! $submission instanceof PreboardingSubmission) {
            throw new AyniException('not_found', 404, (string) trans('onboarding.preboarding.none'));
        }

        return $submission;
    }

    /**
     * @return array<string, mixed>
     */
    private function identity(PreboardingSubmission $submission): array
    {
        return (array) ($this->decrypt($submission)['identity'] ?? []);
    }

    /**
     * @return array{identity?: array<string, mixed>, personal?: array<string, mixed>|null}
     */
    private function decrypt(PreboardingSubmission $submission): array
    {
        if ($submission->personal_data_enc === null) {
            return [];
        }
        $data = json_decode(FieldCipher::decrypt((string) $submission->personal_data_enc), true);

        return is_array($data) ? $data : [];
    }

    private function reviewable(OnboardingProcess $process): PreboardingSubmission
    {
        $this->assertPreboarding($process);
        $submission = $this->submissionOf($process);
        if (! in_array($submission->status, ['submitted', 'rejected'], true)) {
            throw new InvalidTransitionException((string) $submission->status, [], (string) trans('onboarding.preboarding.not_submitted'));
        }

        return $submission;
    }

    private function assertPreboarding(OnboardingProcess $process): void
    {
        if ($process->status !== 'preboarding') {
            throw new InvalidTransitionException((string) $process->status, [], (string) trans('onboarding.preboarding.closed'));
        }
    }

    /**
     * @param  array{employment_id: string, person_id: string}  $hired
     */
    private function archiveDocuments(PreboardingSubmission $submission, array $hired, string $userId): void
    {
        $docs = PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->where('status', 'approved')->whereNotNull('stored_file_id')->get();
        if ($docs->isEmpty()) {
            return;
        }
        $category = $this->archive->category('preboarding', (string) trans('onboarding.preboarding.category'), 'documents.documents.view');
        $entity = DB::table('employments')->where('id', $hired['employment_id'])->value('legal_entity_id');
        foreach ($docs as $doc) {
            $file = $this->files->contentsForDownload((string) $doc->stored_file_id, null, $userId);
            $documentId = $this->archive->create([
                'category_id' => $category, 'title' => (string) $doc->title, 'employment_id' => $hired['employment_id'], 'person_id' => $hired['person_id'],
                'legal_entity_id' => is_string($entity) ? $entity : null, 'subject_type' => 'preboarding_document', 'subject_id' => (string) $doc->id,
                'source' => 'upload', 'status' => 'active',
            ], $file['contents'], $file['name'], $file['mime'], $userId);
            $doc->forceFill(['document_id' => $documentId])->save();
        }
    }

    private function observed(PreboardingSubmission $submission, string $item, string $reason): void
    {
        $this->outbox->record(DomainEventTypes::PREBOARDING_OBSERVED, 'preboarding_submission', (string) $submission->id, [
            'process_id' => $submission->onboarding_process_id, 'submission_id' => $submission->id, 'item' => $item, 'reason' => $reason,
            'email_enc' => Crypt::encryptString((string) ($this->identity($submission)['personal_email'] ?? '')),
        ]);
    }

    private function sendLink(OnboardingProcess $process, PreboardingSubmission $submission, string $token, string $email, string $origin): void
    {
        $this->outbox->record(DomainEventTypes::PREBOARDING_INVITED, 'preboarding_submission', (string) $submission->id, [
            'process_id' => $process->id, 'submission_id' => $submission->id, 'token_enc' => Crypt::encryptString($token),
            'email_enc' => Crypt::encryptString($email), 'origin' => $origin, 'expires_at' => $submission->expires_at?->toIso8601String(),
        ]);
    }

    private function linkExpiry(?string $legalEntityId): CarbonImmutable
    {
        $days = (int) ($this->parameters->value('onboarding.preingreso_vigencia_dias', $legalEntityId) ?? 30);

        return CarbonImmutable::now()->addDays(max(1, $days));
    }

    private function codeHash(PreboardingSubmission $submission, string $code): string
    {
        return hash_hmac('sha256', $submission->id.'|'.$code, (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $review
     * @return array<string, array{status: string|null, reason: string|null}>
     */
    private function reviewForCandidate(array $review): array
    {
        $out = [];
        foreach ($review as $section => $r) {
            $out[$section] = ['status' => is_array($r) ? ($r['status'] ?? null) : null, 'reason' => is_array($r) && ($r['status'] ?? null) === 'observed' ? ($r['reason'] ?? null) : null];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(PreboardingSubmission $submission, bool $internal): array
    {
        return array_values(PreboardingDocument::query()->where('preboarding_submission_id', $submission->id)->orderBy('created_at')->get()
            ->map(fn (PreboardingDocument $d): array => array_filter([
                'id' => $d->id, 'code' => $d->document_code, 'title' => $d->title, 'status' => $d->status, 'observation' => $d->observation,
                'uploaded_at' => $d->uploaded_at?->toIso8601String(),
                'reviewed_at' => $internal ? $d->reviewed_at?->toIso8601String() : null,
                'reviewed_by_name' => $internal && $d->reviewed_by_user_id !== null ? DB::table('users')->where('id', $d->reviewed_by_user_id)->value('display_name') : null,
                'document_id' => $internal ? $d->document_id : null,
            ], fn ($v) => $v !== null))->values()->all());
    }
}
