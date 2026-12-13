<?php

namespace App\Modules\Certificates\Infrastructure\Channels;

use App\Modules\Certificates\Application\CertificateService;
use App\Shared\Documents\CertificateRequestChannel;
use App\Shared\Documents\DocumentArchive;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * WHA-3 · Constancias desde WhatsApp con el mismo servicio que el portal (ESS-4): los tipos disponibles salen de los
 * permisos del usuario, la emisión es automática o pasa por aprobación según la organización, y abrir la constancia
 * emitida queda en el registro de accesos (regla 7) como en el portal.
 */
final class ServiceCertificateRequestChannel implements CertificateRequestChannel
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly PermissionResolver $permissions,
        private readonly DocumentArchive $archive,
    ) {}

    public function issuedFor(array $employmentIds, int $limit = 3): array
    {
        if ($employmentIds === []) {
            return [];
        }

        return array_values(DB::table('certificate_requests')->whereIn('employment_id', $employmentIds)->where('status', 'issued')->whereNotNull('document_id')
            ->orderByDesc('issued_at')->limit(max(1, $limit))->get(['id', 'kind', 'issued_at'])
            ->map(fn (object $r): array => ['id' => (string) $r->id, 'kind' => (string) $r->kind, 'name' => (string) trans('certificates.kinds.'.$r->kind),
                'issued_at' => substr((string) $r->issued_at, 0, 10)])->all());
    }

    public function request(string $employmentId, string $kind, string $userId): array
    {
        $r = $this->certificates->request(['employment_id' => $employmentId, 'kind' => $kind, 'purpose' => null], $userId, $this->permissions->for($userId));

        return ['id' => (string) $r->id, 'kind' => (string) $r->kind, 'status' => (string) $r->status];
    }

    public function openFor(string $certificateRequestId, string $userId): array
    {
        $r = DB::table('certificate_requests AS c')->join('employments AS e', 'e.id', '=', 'c.employment_id')->join('users AS u', 'u.person_id', '=', 'e.person_id')
            ->where('c.id', $certificateRequestId)->where('u.id', $userId)->where('c.status', 'issued')->first(['c.document_id', 'c.kind', 'e.person_id']);
        $file = $r === null || $r->document_id === null ? null : $this->archive->download((string) $r->document_id, $userId);
        if ($r === null || $file === null) {
            throw new AyniException('not_found', 404);
        }
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'download',
            'data_category' => $r->kind === 'income_certificate' ? 'salary' : 'other', 'subject_person_id' => $r->person_id,
            'entity_type' => 'document', 'entity_id' => $r->document_id, 'fields' => '{file}', 'purpose' => 'certificate',
            'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);

        return ['contents' => (string) $file['contents'], 'name' => (string) $file['name'], 'mime' => (string) $file['mime']];
    }
}
