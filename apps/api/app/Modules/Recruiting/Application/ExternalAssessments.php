<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * INT-7 · Evaluaciones psicométricas y verificaciones de antecedentes por proveedores externos.
 *
 * - Pedirla registra la verificación «pedida» y el evento en la bandeja de salida; el suscriptor la envía al proveedor
 *   por el conector (clave: la verificación, así un reintento no la duplica) y queda «en curso».
 * - Antecedentes penales y crediticios exigen confirmar la autorización del candidato.
 * - El resultado llega en la sincronización de la integración y queda en la ficha del candidato, cifrado; leerlo exige
 *   permiso sensible y queda en el registro de accesos.
 * - La evaluación externa es un insumo: no descarta ni ordena candidatos (la decisión es del equipo de selección).
 */
final class ExternalAssessments
{
    public const KINDS = ['identity', 'references', 'education', 'criminal_record', 'credit', 'psychometric', 'other'];

    private const NEEDS_CONSENT = ['criminal_record', 'credit'];

    public function __construct(
        private readonly ConnectorGateway $gateway,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function request(string $candidateId, array $input, string $userId): array
    {
        $kind = $input['kind'] ?? null;
        if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
            throw $this->invalid('kind', (string) trans('integrations.assessments.kind_invalid'));
        }
        if (in_array($kind, self::NEEDS_CONSENT, true) && ($input['consent_confirmed'] ?? false) !== true) {
            throw $this->invalid('consent_confirmed', (string) trans('integrations.assessments.consent_required'));
        }
        $application = $input['application_id'] ?? null;
        if ($application !== null && (! is_string($application) || preg_match('/^[0-9a-f-]{36}$/i', $application) !== 1
            || ! DB::table('applications')->where('id', $application)->where('candidate_id', $candidateId)->exists())) {
            throw $this->invalid('application_id', (string) trans('integrations.assessments.application_unknown'));
        }
        $integration = is_string($input['integration_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $input['integration_id']) === 1 ? $input['integration_id'] : '00000000-0000-0000-0000-000000000000';
        $context = $this->gateway->context($integration, $userId, ['ats']);

        $id = DB::transaction(function () use ($candidateId, $application, $kind, $context, $userId): string {
            $id = (string) DB::table('background_checks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'candidate_id' => $candidateId, 'application_id' => $application,
                'kind' => $kind, 'provider' => $context->connectorCode, 'integration_id' => $context->integrationId, 'status' => 'requested', 'requested_by_user_id' => $userId]);
            $this->audit->record('external_assessment.requested', 'background_check', $id, null, ['candidate_id' => $candidateId, 'kind' => $kind, 'integration_id' => $context->integrationId]);
            $event = $this->outbox->record(DomainEventTypes::EXTERNAL_ASSESSMENT_REQUESTED, 'background_check', $id, ['background_check_id' => $id, 'integration_id' => $context->integrationId]);
            $this->outbox->deliverSoon($event);

            return $id;
        });

        return $this->present((object) (array) DB::table('background_checks')->where('id', $id)->first(), false);
    }

    /** Envío al proveedor (suscriptor). */
    public function send(string $checkId): void
    {
        $c = DB::table('background_checks')->where('id', $checkId)->first();
        if ($c === null || $c->status !== 'requested' || $c->integration_id === null) {
            return;
        }
        $candidate = DB::table('candidates')->where('id', $c->candidate_id)->first(['first_names', 'surnames', 'email']);
        $context = $this->gateway->context((string) $c->integration_id, null, ['ats'], false);
        $r = $context->push('assessment_requests', [['key' => $checkId, 'kind' => (string) $c->kind, 'candidate' => ['name' => trim(($candidate->first_names ?? '').' '.($candidate->surnames ?? '')),
            'email' => $candidate?->email]]], 'assessment:'.$checkId)[0] ?? null;
        if ($r !== null && $r['ok']) {
            DB::transaction(function () use ($context, $checkId, $r): void {
                DB::table('background_checks')->where('id', $checkId)->update(['status' => 'in_progress', 'updated_at' => now()]);
                $context->map('background_check', $checkId, (string) $r['external_id']);
            });
        } else {
            DB::table('background_checks')->where('id', $checkId)->update(['status' => 'failed', 'result_summary_enc' => FieldCipher::encrypt((string) json_encode(['error' => $r['error'] ?? null])), 'updated_at' => now()]);
        }
    }

    /**
     * Resultados del proveedor (sincronización de la integración).
     *
     * @return array{total: int, failed: int, log: list<array<string, mixed>>}
     */
    public function receive(SyncContext $context): array
    {
        $records = $context->pull('assessment_results')['records'];
        $failed = 0;
        $log = [];
        foreach ($records as $r) {
            $id = isset($r['key']) ? (string) $r['key'] : ($context->entityId('background_check', (string) ($r['external_id'] ?? '')) ?? '');
            $c = $id === '' ? null : DB::table('background_checks')->where('id', $id)->where('integration_id', $context->integrationId)->first();
            if ($c === null) {
                $failed++;
                $log[] = ['key' => (string) ($r['external_id'] ?? $id), 'message' => (string) trans('integrations.errors.integration_unknown')];

                continue;
            }
            if (in_array($c->status, ['completed', 'cancelled'], true)) {
                continue;
            }
            $status = ($r['status'] ?? '') === 'failed' ? 'failed' : 'completed';
            $result = ['score' => $r['score'] ?? null, 'summary' => isset($r['summary']) ? mb_substr((string) $r['summary'], 0, 2000) : null];
            DB::table('background_checks')->where('id', $id)->update(['status' => $status, 'result_summary_enc' => FieldCipher::encrypt((string) json_encode($result)),
                'completed_at' => isset($r['completed_at']) ? CarbonImmutable::parse((string) $r['completed_at']) : now(), 'updated_at' => now()]);
            $this->audit->record('external_assessment.received', 'background_check', $id, ['status' => (string) $c->status], ['status' => $status]);
        }

        return ['total' => count($records), 'failed' => $failed, 'log' => $log];
    }

    /** @return list<array<string, mixed>> */
    public function forCandidate(string $candidateId, bool $withResult): array
    {
        return array_values(DB::table('background_checks')->where('candidate_id', $candidateId)->orderByDesc('created_at')->get()
            ->map(fn (\stdClass $c): array => $this->present($c, $withResult))->all());
    }

    /** @return array<string, mixed> */
    public function present(\stdClass $c, bool $withResult): array
    {
        $out = ['id' => (string) $c->id, 'candidate_id' => (string) $c->candidate_id, 'application_id' => $c->application_id, 'kind' => (string) $c->kind,
            'provider' => $c->provider, 'integration_id' => $c->integration_id, 'status' => (string) $c->status,
            'requested_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(),
            'completed_at' => $c->completed_at === null ? null : CarbonImmutable::parse($c->completed_at)->toIso8601String()];
        if ($withResult) {
            $out['result'] = $c->result_summary_enc === null ? null : json_decode(FieldCipher::decrypt((string) $c->result_summary_enc), true);
        }

        return $out;
    }

    private function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }
}
