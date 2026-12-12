<?php

namespace App\Modules\Compliance\Application;

use App\Modules\Compliance\Domain\Ports\TimestampAuthority;
use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * CUM-8 · Exportación de evidencia (E-01, E-02, RN-CUM-14). El paquete lleva el manifiesto con cada asiento de las
 * cadenas del asunto (contenido canónico y huellas), las cabezas de cadena del momento, la huella de las piezas (el
 * paquete del expediente de inspección) y un verificador que recalcula todo sin acceso al sistema. Quien no tiene
 * permiso para ver el contenido del libro recibe solo las huellas (la cadena se verifica igual; el contenido no viaja).
 * La exportación queda en evidence_exports (inmutable) y asentada en la cadena evidence_exports.
 */
final class EvidenceExports
{
    public const SUBJECTS = ['obligation', 'mailbox_notice', 'inspection_file'];

    public function __construct(
        private readonly ComplianceAccess $access,
        private readonly ComplianceLedger $ledger,
        private readonly TimestampAuthority $tsa,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(string $userId): array
    {
        $entities = $this->access->entities($userId, 'compliance.evidence_exports.view');

        return array_values(DB::table('evidence_exports as x')->leftJoin('users as u', 'u.id', '=', 'x.requested_by_user_id')->whereIn('x.subject_type', self::SUBJECTS)
            ->orderByDesc('x.created_at')->get(['x.*', 'u.display_name as requested_by_name'])
            ->filter(fn (\stdClass $x): bool => in_array($this->entityOf((string) $x->subject_type, (string) $x->subject_id), $entities, true))
            ->map(fn (\stdClass $x): array => $this->present($x))->values()->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        $x = DB::table('evidence_exports as x')->leftJoin('users as u', 'u.id', '=', 'x.requested_by_user_id')->where('x.id', $id)->whereIn('x.subject_type', self::SUBJECTS)
            ->first(['x.*', 'u.display_name as requested_by_name']);
        if ($x === null || ! $this->access->reachesEntity($userId, 'compliance.evidence_exports.view', (string) $this->entityOf((string) $x->subject_type, (string) $x->subject_id))) {
            throw ComplianceAccess::notFound();
        }

        return $this->present($x);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $type = $input['subject_type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::SUBJECTS, true)) {
            throw ComplianceAccess::invalid('subject_type', (string) trans('compliance.errors.subject_type'));
        }
        $subjectId = is_string($input['subject_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $input['subject_id']) === 1 ? $input['subject_id'] : '';
        $purpose = is_string($input['purpose'] ?? null) ? trim($input['purpose']) : '';
        if ($purpose === '') {
            throw ComplianceAccess::invalid('purpose', (string) trans('compliance.errors.purpose'));
        }
        $entity = $subjectId === '' ? null : $this->entityOf($type, $subjectId);
        if ($entity === null || ! $this->access->reachesEntity($userId, 'compliance.evidence_exports.create', $entity)) {
            throw $subjectId === '' ? ComplianceAccess::invalid('subject_id', (string) trans('compliance.errors.subject_id')) : ComplianceAccess::notFound();
        }
        $withContent = $this->access->has($userId, 'compliance.ledger.view');
        $chain = match ($type) {
            'obligation' => 'obligation:'.$subjectId,
            'mailbox_notice' => 'mailbox:'.$entity,
            default => 'inspection:'.$entity,
        };
        $tenant = TenancyScope::requireTenant();
        $entries = DB::table('compliance_ledger_entries')->where('chain_key', $chain)->orderBy('seq')
            ->get(['seq', 'entry_type', 'subject_type', 'subject_id', 'actor_kind', 'actor_user_id', 'payload_canonical', 'payload_hash', 'prev_hash', 'entry_hash',
                DB::raw("to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') as occurred_at_utc")])
            ->map(fn (\stdClass $e): array => ['seq' => (int) $e->seq, 'entry_type' => (string) $e->entry_type, 'subject_type' => (string) $e->subject_type,
                'subject_id' => (string) $e->subject_id, 'actor_kind' => (string) $e->actor_kind, 'actor_user_id' => $e->actor_user_id === null ? '' : (string) $e->actor_user_id,
                'occurred_at' => (string) $e->occurred_at_utc, 'payload_canonical' => $withContent ? (string) $e->payload_canonical : null,
                'payload_hash' => (string) $e->payload_hash, 'prev_hash' => (string) $e->prev_hash, 'entry_hash' => (string) $e->entry_hash])->all();
        $pieces = [];
        if ($type === 'inspection_file') {
            $d = DB::table('inspection_dossiers')->where('id', $subjectId)->first(['dossier_scope', 'stored_file_id']);
            $scope = json_decode((string) ($d->dossier_scope ?? '{}'), true);
            if (is_array($scope) && isset($scope['package_sha256'])) {
                $pieces[] = ['name' => 'expediente.zip', 'stored_file_id' => $d?->stored_file_id, 'sha256' => $scope['package_sha256'], 'manifest_sha256' => $scope['manifest_sha256'] ?? null];
            }
        }
        $heads = $this->ledger->heads([$chain]);
        $manifest = ['tenant_id' => $tenant, 'subject_type' => $type, 'subject_id' => $subjectId, 'chain_key' => $chain, 'genesis_hash' => str_repeat('0', 64),
            'hash_algorithm' => 'SHA-256', 'includes_content' => $withContent, 'exported_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'entries' => $entries, 'pieces' => $pieces, 'chain_heads' => $heads];
        $canonical = ComplianceLedger::canonical($manifest);
        $manifestSha = hash('sha256', $canonical);
        $stamp = $this->tsa->stamp($manifestSha);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'evi');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('manifiesto.json', $canonical);
        $zip->addFromString('manifiesto.sha256', $manifestSha."  manifiesto.json\n");
        $zip->addFromString('sello_de_tiempo.txt', $stamp['authority']."\n".$stamp['token']."\n");
        $zip->addFromString('verificar.py', (string) file_get_contents(__DIR__.'/../Resources/verificar.py'));
        $zip->addFromString('LEEME.txt', (string) trans('compliance.evidence.readme'));
        $zip->close();
        $contents = (string) file_get_contents($tmp);
        @unlink($tmp);
        $stored = $this->files->upload($contents, 'evidencia-'.$type.'-'.substr($subjectId, 0, 8).'.zip', 'application/zip', $tenant, $userId, 'confidential');

        $id = DB::transaction(function () use ($tenant, $type, $subjectId, $userId, $purpose, $canonical, $manifestSha, $heads, $stored, $stamp, $chain): string {
            $id = (string) DB::table('evidence_exports')->insertGetId(['tenant_id' => $tenant, 'subject_type' => $type, 'subject_id' => $subjectId,
                'requested_by_user_id' => $userId, 'purpose' => mb_substr($purpose, 0, 1000), 'includes_identity' => false, 'manifest' => $canonical,
                'manifest_sha256' => $manifestSha, 'chain_heads' => ComplianceLedger::canonical($heads), 'package_file_id' => $stored->id,
                'package_sha256' => (string) $stored->sha256, 'timestamp_token' => DB::raw('convert_to('.DB::getPdo()->quote($stamp['token']).", 'UTF8')")]);
            $this->ledger->append('evidence_exports', 'evidence.exported', $type, $subjectId,
                ['export_id' => $id, 'chain_key' => $chain, 'manifest_sha256' => $manifestSha, 'package_sha256' => (string) $stored->sha256], 'user', $userId);
            $this->audit->record('compliance.evidence_exported', 'EvidenceExport', $id, null, ['subject_type' => $type, 'subject_id' => $subjectId, 'manifest_sha256' => $manifestSha]);

            return $id;
        });

        return $this->show($userId, $id);
    }

    /** @return array{url: string, expires_in: int} */
    public function download(string $userId, string $id): array
    {
        $x = $this->show($userId, $id);
        $ttl = (int) config('files.signed_url_ttl_seconds', 300);

        return ['url' => $this->files->getSignedUrl((string) $x['package_file_id'], TenancyScope::requireTenant(), $userId, $ttl), 'expires_in' => $ttl];
    }

    private function entityOf(string $type, string $id): ?string
    {
        $v = match ($type) {
            'obligation' => DB::table('compliance_obligations')->where('id', $id)->value('legal_entity_id'),
            'mailbox_notice' => DB::table('mailbox_notices')->where('id', $id)->value('legal_entity_id'),
            'inspection_file' => DB::table('inspection_dossiers')->where('id', $id)->value('legal_entity_id'),
            default => null,
        };

        return $v === null ? null : (string) $v;
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $x): array
    {
        $m = json_decode((string) $x->manifest, true);

        return ['id' => (string) $x->id, 'subject_type' => (string) $x->subject_type, 'subject_id' => (string) $x->subject_id, 'purpose' => (string) $x->purpose,
            'requested_by_user_id' => (string) $x->requested_by_user_id, 'requested_by_name' => $x->requested_by_name, 'manifest_sha256' => (string) $x->manifest_sha256,
            'package_file_id' => $x->package_file_id, 'package_sha256' => $x->package_sha256, 'chain_key' => is_array($m) ? ($m['chain_key'] ?? null) : null,
            'entries' => is_array($m) ? count((array) ($m['entries'] ?? [])) : 0, 'includes_content' => is_array($m) && (bool) ($m['includes_content'] ?? false),
            'chain_heads' => json_decode((string) $x->chain_heads, true), 'created_at' => (string) $x->created_at];
    }
}
