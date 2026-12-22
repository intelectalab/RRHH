<?php

namespace App\Modules\Learning\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\DocumentArchive;
use App\Shared\Documents\SimplePdf;
use App\Shared\Documents\TemplateRenderer;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LMS-4 · Certificados.
 *
 * - Se emiten al completar el curso con la plantilla del curso (generador de documentos, DOC-5) o, si no tiene, con
 *   un PDF simple; quedan archivados en el legajo (visible para el colaborador) con un código de verificación
 *   consultable (RN-LMS-09).
 * - Con vigencia (validity_months), avisan antes de vencer y crean la inscripción de recertificación con la
 *   anticipación del parámetro aprendizaje.recertificacion_anticipacion_dias (RN-LMS-03).
 * - Los certificados externos se registran con su archivo; revocar deja la verificación como «revocado».
 */
final class Certificates
{
    public function __construct(
        private readonly DocumentArchive $documents,
        private readonly TemplateRenderer $templates,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
        private readonly LearningAccess $access,
    ) {}

    /**
     * Emite el certificado de una inscripción completada (idempotente: una inscripción, un certificado).
     */
    public function issueFor(string $enrollmentId, ?string $userId): string
    {
        $existing = DB::table('certificates')->where('enrollment_id', $enrollmentId)->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }
        $e = DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')->where('e.id', $enrollmentId)
            ->first(['e.employment_id', 'e.course_id', 'e.completed_at', 'e.score', 'c.title', 'c.validity_months', 'c.certificate_template_id', 'c.duration_minutes', 'c.code']);
        abort_unless($e !== null, 404);
        $issued = CarbonImmutable::parse($e->completed_at ?? now())->toDateString();
        $expires = $e->validity_months === null ? null : CarbonImmutable::parse($issued)->addMonthsNoOverflow((int) $e->validity_months)->toDateString();
        $code = $this->newCode();
        $person = (string) $this->access->personName((string) $e->employment_id);
        $rendered = $e->certificate_template_id === null ? null : $this->templates->renderPublished((string) $e->certificate_template_id, (string) $e->employment_id, [
            'curso.titulo' => (string) $e->title, 'curso.codigo' => (string) $e->code, 'certificado.codigo' => $code,
            'certificado.fecha' => $issued, 'certificado.vencimiento' => $expires,
        ]);
        $title = (string) trans('learning.certificates.title', ['course' => $e->title]);
        $body = $rendered['body'] ?? (string) trans('learning.certificates.body', [
            'person' => $person, 'course' => $e->title, 'date' => $issued,
            'hours' => $e->duration_minutes === null ? '—' : (string) round(((int) $e->duration_minutes) / 60, 1),
            'expires' => $expires ?? (string) trans('learning.certificates.no_expiry'),
        ]);
        $pdf = SimplePdf::render($rendered['title'] ?? $title, $body, (string) trans('learning.certificates.footer', ['code' => $code, 'path' => '/verificar-certificado/'.$code]));
        $personId = DB::table('employments')->where('id', $e->employment_id)->value('person_id');
        $documentId = $this->documents->create([
            'category_id' => $this->documents->category('capacitacion', (string) trans('learning.certificates.category'), 'learning.enrollments.view'),
            'title' => $title, 'employment_id' => (string) $e->employment_id, 'person_id' => $personId === null ? null : (string) $personId,
            'subject_type' => 'certificate', 'subject_id' => null, 'source' => 'generated', 'status' => 'active', 'issued_on' => $issued,
            'classification' => 'internal', 'visible_to_employee' => true,
            'document_template_version_id' => $rendered['template_version_id'] ?? null,
        ], $pdf, 'certificado-'.$code.'.pdf', 'application/pdf', $userId);
        $id = (string) DB::table('certificates')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $e->employment_id, 'enrollment_id' => $enrollmentId, 'course_id' => $e->course_id,
            'title' => (string) $e->title, 'issued_on' => $issued, 'expires_on' => $expires, 'verification_code' => $code, 'document_id' => $documentId,
            'is_external' => false,
        ]);
        DB::table('documents')->where('id', $documentId)->update(['subject_id' => $id]);
        DB::table('enrollments')->where('id', $enrollmentId)->update(['expires_on' => $expires]);
        $this->outbox->record(DomainEventTypes::CERTIFICATE_ISSUED, 'certificate', $id, ['certificate_id' => $id, 'employment_id' => (string) $e->employment_id, 'verification_code' => $code]);
        $this->audit->record('learning.certificate.issued', 'certificate', $id, null, ['title' => $e->title, 'verification_code' => $code, 'expires_on' => $expires]);

        return $id;
    }

    /**
     * Certificado externo (de un proveedor o de otra institución).
     *
     * @param  array<string, mixed>  $input
     */
    public function registerExternal(array $input): string
    {
        if (! DB::table('employments')->where('id', $input['employment_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.enrollments.employment_unknown'));
        }
        if (isset($input['stored_file_id']) && ! DB::table('stored_files')->where('id', $input['stored_file_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.file_unknown'));
        }
        if (isset($input['expires_on']) && $input['expires_on'] < $input['issued_on']) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.certificates.invalid_dates'));
        }
        $code = $this->newCode();
        $id = (string) DB::transaction(function () use ($input, $code): string {
            $id = (string) DB::table('certificates')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $input['employment_id'], 'course_id' => $input['course_id'] ?? null,
                'title' => (string) $input['title'], 'issued_on' => $input['issued_on'], 'expires_on' => $input['expires_on'] ?? null,
                'verification_code' => $code, 'is_external' => true, 'issuer_name' => $input['issuer_name'] ?? null, 'stored_file_id' => $input['stored_file_id'] ?? null,
            ]);
            $this->outbox->record(DomainEventTypes::CERTIFICATE_ISSUED, 'certificate', $id, ['certificate_id' => $id, 'employment_id' => (string) $input['employment_id'], 'verification_code' => $code]);

            return $id;
        });
        $this->audit->record('learning.certificate.registered', 'certificate', $id, null, $this->view($id));

        return $id;
    }

    public function revoke(string $id, string $reason): void
    {
        $c = $this->row($id);
        if ($c->revoked_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.certificates.already_revoked'));
        }
        DB::table('certificates')->where('id', $id)->update(['revoked_at' => now(), 'revocation_reason' => $reason, 'updated_at' => now()]);
        $this->audit->record('learning.certificate.revoked', 'certificate', $id, ['revoked_at' => null], ['revoked_at' => now()->toIso8601String()], $reason);
    }

    /**
     * Archivo del certificado: el PDF del legajo o el archivo cargado del externo.
     *
     * @return array{name: string, mime: string, contents: string}
     */
    public function file(string $id, ?string $userId): array
    {
        $c = $this->row($id);
        $file = $c->document_id !== null ? $this->documents->download((string) $c->document_id, $userId)
            : ($c->stored_file_id !== null ? $this->files->contentsForDownload((string) $c->stored_file_id, null, $userId) : null);
        if ($file === null) {
            throw new AyniException('not_found', 404, (string) trans('learning.certificates.no_file'));
        }

        return $file;
    }

    /**
     * RN-LMS-09 · Verificación pública por código: vigente, vencido o revocado, sin datos de más.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $code): ?array
    {
        $c = DB::table('certificates')->where('verification_code', strtoupper(trim($code)))->first();
        if ($c === null) {
            return null;
        }
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->leftJoin('legal_entities as le', 'le.id', '=', 'e.legal_entity_id')
            ->where('e.id', $c->employment_id)->first(['p.first_names', 'p.paternal_surname', 'le.legal_name']);
        $org = $p?->legal_name;

        return [
            'verification_code' => (string) $c->verification_code, 'status' => $this->status($c), 'title' => (string) $c->title,
            'holder_name' => $p === null ? null : trim($p->first_names.' '.mb_substr((string) $p->paternal_surname, 0, 1).'.'),
            'issued_on' => (string) $c->issued_on, 'expires_on' => $c->expires_on === null ? null : (string) $c->expires_on,
            'issuer' => $c->is_external ? $c->issuer_name : $org, 'is_external' => (bool) $c->is_external,
        ];
    }

    /**
     * LMS-4 · RN-LMS-03 · Certificados por vencer: aviso a la persona y su jefe, y nueva inscripción para recertificar
     * (si el curso sigue publicado). Idempotente: se marca el aviso.
     *
     * @param  callable(string, string, string, bool): ?string  $recertify  crea la inscripción (curso, relación, fecha límite, obligatorio)
     */
    public function sweepExpiring(callable $recertify): int
    {
        $days = (int) ($this->parameters->value('aprendizaje.recertificacion_anticipacion_dias') ?? 30);
        $limit = LocalDate::today()->addDays($days)->toDateString();
        $rows = DB::table('certificates as c')->leftJoin('courses as co', 'co.id', '=', 'c.course_id')->whereNull('c.revoked_at')->whereNull('c.expiry_notified_at')
            ->whereNotNull('c.expires_on')->where('c.expires_on', '<=', $limit)->where('c.expires_on', '>=', LocalDate::string())
            ->get(['c.id', 'c.employment_id', 'c.course_id', 'c.title', 'c.expires_on', 'co.status as course_status', 'co.is_mandatory']);
        $count = 0;
        foreach ($rows as $c) {
            DB::transaction(function () use ($c, $recertify): void {
                $recert = null;
                if ($c->course_id !== null && $c->course_status === 'published') {
                    $recert = $recertify((string) $c->course_id, (string) $c->employment_id, (string) $c->expires_on, (bool) $c->is_mandatory);
                }
                DB::table('certificates')->where('id', $c->id)->update(['expiry_notified_at' => now(), 'recertification_enrollment_id' => $recert, 'updated_at' => now()]);
                $this->outbox->record(DomainEventTypes::CERTIFICATE_EXPIRING, 'certificate', (string) $c->id, ['certificate_id' => (string) $c->id, 'employment_id' => (string) $c->employment_id, 'expires_on' => (string) $c->expires_on]);
                $users = array_values(array_filter([$this->access->userOf((string) $c->employment_id), $this->access->managerUserOf((string) $c->employment_id)]));
                if ($users !== []) {
                    $this->notifier->notify('learning.certificate_expiring', $users, ['certificate' => (string) $c->title,
                        'employee' => (string) $this->access->personName((string) $c->employment_id), 'date' => (string) $c->expires_on], 'certificate', (string) $c->id);
                }
            });
            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $id): array
    {
        $c = $this->row($id);

        return [
            'id' => (string) $c->id, 'employment_id' => (string) $c->employment_id, 'person_name' => $this->access->personName((string) $c->employment_id),
            'enrollment_id' => $c->enrollment_id, 'course_id' => $c->course_id, 'title' => (string) $c->title, 'issued_on' => (string) $c->issued_on,
            'expires_on' => $c->expires_on === null ? null : (string) $c->expires_on, 'verification_code' => (string) $c->verification_code,
            'is_external' => (bool) $c->is_external, 'issuer_name' => $c->issuer_name, 'status' => $this->status($c),
            'revoked_at' => $c->revoked_at === null ? null : CarbonImmutable::parse($c->revoked_at)->toIso8601String(), 'revocation_reason' => $c->revocation_reason,
            'has_file' => $c->document_id !== null || $c->stored_file_id !== null,
        ];
    }

    public function status(\stdClass $c): string
    {
        if ($c->revoked_at !== null) {
            return 'revoked';
        }
        if ($c->expires_on === null) {
            return 'valid';
        }
        $today = LocalDate::string();
        if ((string) $c->expires_on < $today) {
            return 'expired';
        }
        $days = (int) ($this->parameters->value('aprendizaje.recertificacion_anticipacion_dias') ?? 30);

        return (string) $c->expires_on <= LocalDate::today()->addDays($days)->toDateString() ? 'expiring' : 'valid';
    }

    public function row(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $c = DB::table('certificates')->where('id', $id)->first();
        abort_unless($c !== null, 404);

        return $c;
    }

    private function newCode(): string
    {
        do {
            $code = strtoupper(Str::random(4).'-'.Str::random(4).'-'.Str::random(4));
            $code = (string) preg_replace('/[^A-Z0-9-]/', 'X', $code);
        } while (DB::table('certificates')->where('verification_code', $code)->exists());

        return $code;
    }
}
