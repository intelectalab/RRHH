<?php

namespace App\Modules\Learning\Infrastructure\Integrations;

use App\Modules\Learning\Application\Enrollments;
use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-7 · Catálogo de cursos externo.
 *
 * - course_catalog: trae los cursos del proveedor como cursos externos publicados (modalidad «external»), relacionados
 *   con su identificador externo; uno ya traído se actualiza.
 * - enrollments: inscribe en el proveedor a quienes tienen asignado un curso externo y aún no están allá (correo y
 *   nombre del colaborador; clave: la inscripción).
 * - course_completions: un curso completado afuera completa la inscripción aquí con su nota (certificado, nivel de
 *   competencia y eventos como cualquier curso completado).
 */
final class LearningSyncHandler implements SyncHandler
{
    public function __construct(private readonly Enrollments $enrollments) {}

    public function categories(): array
    {
        return ['lms'];
    }

    public function resources(): array
    {
        return ['course_catalog', 'enrollments', 'course_completions'];
    }

    public function direction(string $resource): string
    {
        return $resource === 'enrollments' ? 'outbound' : 'inbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        return match ($resource) {
            'course_catalog' => $this->catalog($context),
            'enrollments' => $this->enroll($context),
            default => $this->completions($context),
        };
    }

    /** @return array{total: int, failed: int, log: list<array<string, mixed>>} */
    private function catalog(SyncContext $context): array
    {
        $records = $context->pull('course_catalog')['records'];
        $failed = 0;
        $log = [];
        foreach ($records as $r) {
            $external = trim((string) ($r['external_id'] ?? ''));
            $title = trim((string) ($r['title'] ?? ''));
            if ($external === '' || $title === '') {
                $failed++;
                $log[] = ['message' => (string) trans('integrations.sync.no_code')];

                continue;
            }
            $id = $context->entityId('course', $external);
            $data = ['title' => mb_substr($title, 0, 200), 'description' => isset($r['description']) ? mb_substr((string) $r['description'], 0, 4000) : null,
                'duration_minutes' => isset($r['duration_minutes']) ? (int) $r['duration_minutes'] : null, 'updated_at' => now()];
            if ($id !== null && DB::table('courses')->where('id', $id)->whereNull('deleted_at')->exists()) {
                DB::table('courses')->where('id', $id)->update($data);
            } else {
                $code = 'EXT-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $context->connectorCode.$external) ?? $external, 0, 30));
                $id = (string) DB::table('courses')->insertGetId($data + ['tenant_id' => TenancyScope::requireTenant(), 'code' => $code, 'modality' => 'external',
                    'status' => 'published', 'published_at' => now()]);
            }
            $context->map('course', (string) $id, $external, ['url' => $r['url'] ?? null]);
        }

        return ['total' => count($records), 'failed' => $failed, 'log' => $log];
    }

    /** @return array{total: int, failed: int, log: list<array<string, mixed>>} */
    private function enroll(SyncContext $context): array
    {
        $courses = DB::table('integration_mappings')->where('integration_id', $context->integrationId)->where('entity_type', 'course')->pluck('external_id', 'entity_id');
        if ($courses->isEmpty()) {
            return ['total' => 0, 'failed' => 0, 'log' => []];
        }
        $pending = DB::table('enrollments AS en')->join('employments AS e', 'e.id', '=', 'en.employment_id')->join('people AS p', 'p.id', '=', 'e.person_id')
            ->whereIn('en.course_id', $courses->keys()->all())->whereIn('en.status', ['not_started', 'in_progress', 'overdue'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('integration_mappings AS m')->where('m.integration_id', $context->integrationId)->where('m.entity_type', 'enrollment')->whereColumn('m.entity_id', 'en.id'))
            ->get(['en.id', 'en.course_id', 'en.employment_id', 'p.first_names', 'p.paternal_surname']);
        $records = [];
        foreach ($pending as $en) {
            $records[] = ['key' => (string) $en->id, 'course_external_id' => (string) $courses[$en->course_id], 'learner' => ['name' => trim($en->first_names.' '.$en->paternal_surname),
                'email' => $this->email((string) $en->employment_id)]];
        }
        if ($records === []) {
            return ['total' => 0, 'failed' => 0, 'log' => []];
        }
        $failed = 0;
        $log = [];
        foreach ($context->push('enrollments', $records, 'enrollments:'.hash('sha256', (string) json_encode(array_column($records, 'key')))) as $r) {
            if ($r['ok'] && $r['external_id'] !== null) {
                $context->map('enrollment', $r['key'], $r['external_id']);
            } else {
                $failed++;
                $log[] = ['key' => $r['key'], 'message' => (string) $r['error']];
            }
        }

        return ['total' => count($records), 'failed' => $failed, 'log' => $log];
    }

    /** @return array{total: int, failed: int, log: list<array<string, mixed>>} */
    private function completions(SyncContext $context): array
    {
        $records = $context->pull('course_completions')['records'];
        $failed = 0;
        $log = [];
        foreach ($records as $r) {
            $enrollment = $context->entityId('enrollment', (string) ($r['external_id'] ?? ''));
            if ($enrollment === null) {
                $failed++;
                $log[] = ['key' => (string) ($r['external_id'] ?? ''), 'message' => (string) trans('integrations.sync.enrollment_unknown')];

                continue;
            }
            $status = DB::table('enrollments')->where('id', $enrollment)->value('status');
            if (($r['status'] ?? '') !== 'completed' || in_array($status, ['completed', 'cancelled'], true)) {
                continue;
            }
            try {
                $this->enrollments->complete($enrollment, $context->userId);
                $score = $r['score'] ?? null;
                DB::table('enrollments')->where('id', $enrollment)->update(['score' => is_numeric($score) ? (string) $score : null,
                    'completed_at' => isset($r['completed_at']) ? CarbonImmutable::parse((string) $r['completed_at']) : now()]);
            } catch (Throwable $e) {
                $failed++;
                $log[] = ['key' => $enrollment, 'message' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        return ['total' => count($records), 'failed' => $failed, 'log' => $log];
    }

    private function email(string $employmentId): ?string
    {
        $enc = DB::table('employments AS e')->join('users AS u', 'u.person_id', '=', 'e.person_id')->join('user_identities AS i', 'i.user_id', '=', 'u.id')
            ->where('e.id', $employmentId)->where('i.kind', 'email')->orderByDesc('i.is_primary')->value('i.identifier_enc');

        return $enc === null ? null : FieldCipher::decrypt((string) $enc);
    }
}
