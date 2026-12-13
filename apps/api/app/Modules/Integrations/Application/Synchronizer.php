<?php

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\IntegrationStateMachine;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-1 · Sincronización de una integración.
 *
 * - Pedirla crea la ejecución «en curso» y el evento en la bandeja de salida en la misma transacción; el suscriptor la
 *   corre fuera de la solicitud con el manejador de la categoría (registrado por el módulo dueño de los datos).
 * - Cada ejecución guarda el resultado, los registros, los fallidos y el detalle de errores.
 * - RN-INT-03: si el conector falla, el proceso de negocio sigue; la integración queda con error visible y los datos
 *   no se pierden (lo pendiente se reintenta en la siguiente sincronización).
 * - RN-INT-06: tras integraciones.fallos_para_pausar fallos seguidos se pausa sola y se avisa a quien la administra.
 */
final class Synchronizer
{
    public function __construct(
        private readonly SyncHandlerRegistry $handlers,
        private readonly ConnectorGateway $gateway,
        private readonly IntegrationStateMachine $machine,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
        private readonly ParameterResolver $parameters,
        private readonly Notifier $notifier,
    ) {}

    /** @return array<string, mixed> la ejecución creada */
    public function request(Integration $i, ?string $resource, ?string $userId): array
    {
        if (! $this->machine->canSync($i->status)) {
            throw new InvalidTransitionException($i->status);
        }
        $category = (string) DB::table('integration_connectors')->where('code', $i->connector_code)->value('category');
        $handler = $this->handlers->for($category);
        if ($handler === null || $handler->resources() === []) {
            throw new AyniException('nothing_to_sync', 422, (string) trans('integrations.errors.nothing_to_sync'));
        }
        if ($resource !== null && ! in_array($resource, $handler->resources(), true)) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.errors.resource_unknown'),
                [['field' => 'resource', 'rule' => 'in', 'message' => implode(', ', $handler->resources())]]);
        }
        $resources = $resource === null ? $handler->resources() : [$resource];

        $runId = DB::transaction(function () use ($i, $resources, $handler, $userId): string {
            $runId = (string) DB::table('integration_sync_runs')->insertGetId(['tenant_id' => $i->tenant_id, 'integration_id' => $i->id,
                'direction' => $handler->direction($resources[0]), 'resource' => count($resources) === 1 ? $resources[0] : 'all',
                'status' => 'running', 'started_at' => now(), 'log' => json_encode(['resources' => $resources, 'requested_by' => $userId])]);
            $event = $this->outbox->record(DomainEventTypes::INTEGRATION_SYNC_REQUESTED, 'integration', (string) $i->id, ['integration_id' => (string) $i->id, 'run_id' => $runId]);
            $this->audit->record('integration.sync_requested', 'integration', (string) $i->id, null, ['run_id' => $runId, 'resources' => $resources]);
            $this->outbox->deliverSoon($event);

            return $runId;
        });

        return self::presentRun(DB::table('integration_sync_runs')->where('id', $runId)->first());
    }

    /** Corre la ejecución (suscriptor del evento). Repetirla no hace nada si ya terminó. */
    public function execute(string $runId): void
    {
        $run = DB::table('integration_sync_runs')->where('id', $runId)->first();
        if ($run === null || $run->status !== 'running') {
            return;
        }
        $i = Integration::query()->whereKey($run->integration_id)->first();
        $meta = is_string($run->log) ? (array) json_decode($run->log, true) : [];
        /** @var list<string> $resources */
        $resources = array_values((array) ($meta['resources'] ?? []));
        $userId = isset($meta['requested_by']) ? (string) $meta['requested_by'] : null;
        $total = 0;
        $failed = 0;
        $log = [];
        $error = null;
        if (! $i instanceof Integration || ! $this->machine->canSync($i->status)) {
            $error = (string) trans('integrations.errors.not_active');
        } else {
            $category = (string) DB::table('integration_connectors')->where('code', $i->connector_code)->value('category');
            $handler = $this->handlers->for($category);
            foreach ($resources as $resource) {
                try {
                    if ($handler === null) {
                        throw new AyniException('nothing_to_sync', 422, (string) trans('integrations.errors.nothing_to_sync'));
                    }
                    $r = $handler->run($this->gateway->context((string) $i->id, $userId, [$category]), $resource);
                    $total += $r['total'];
                    $failed += $r['failed'];
                    foreach ($r['log'] as $line) {
                        $log[] = ['resource' => $resource] + $line;
                    }
                } catch (Throwable $e) {
                    // RN-INT-04: el mensaje del proveedor puede traer datos; se guarda recortado y nunca con credenciales.
                    $error = mb_substr($e instanceof AyniException ? $e->getMessage() : (string) trans('integrations.errors.provider_unavailable').' '.$e->getMessage(), 0, 500);
                    $log[] = ['resource' => $resource, 'error' => $error];
                    break;
                }
            }
        }
        $status = $error !== null ? 'failed' : ($failed > 0 ? 'partial' : 'succeeded');
        DB::transaction(function () use ($runId, $run, $i, $status, $total, $failed, $log, $error, $resources): void {
            DB::table('integration_sync_runs')->where('id', $runId)->update(['status' => $status, 'finished_at' => now(), 'records_total' => $total,
                'records_failed' => $failed, 'log' => json_encode(['resources' => $resources, 'entries' => array_slice($log, 0, 200)]), 'error' => $error]);
            if ($i instanceof Integration) {
                $this->afterRun($i, $status, $error);
            }
            $this->outbox->record(DomainEventTypes::INTEGRATION_SYNC_COMPLETED, 'integration', (string) $run->integration_id, ['integration_id' => (string) $run->integration_id, 'run_id' => $runId, 'status' => $status]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function runs(Integration $i, int $limit = 50): array
    {
        return array_values(DB::table('integration_sync_runs')->where('integration_id', $i->id)->orderByDesc('started_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (\stdClass $r): array => self::presentRun($r))->all());
    }

    /** @return array<string, mixed> */
    public static function presentRun(?\stdClass $r): array
    {
        abort_unless($r !== null, 404);
        $log = is_string($r->log) ? (array) json_decode($r->log, true) : [];

        return ['id' => (string) $r->id, 'integration_id' => (string) $r->integration_id, 'direction' => (string) $r->direction, 'resource' => (string) $r->resource,
            'status' => (string) $r->status, 'started_at' => CarbonImmutable::parse($r->started_at)->toIso8601String(),
            'finished_at' => $r->finished_at === null ? null : CarbonImmutable::parse($r->finished_at)->toIso8601String(),
            'records_total' => $r->records_total === null ? null : (int) $r->records_total, 'records_failed' => $r->records_failed === null ? null : (int) $r->records_failed,
            'error' => $r->error, 'entries' => array_values((array) ($log['entries'] ?? []))];
    }

    private function afterRun(Integration $i, string $status, ?string $error): void
    {
        if ($status !== 'failed') {
            $i->fill(['last_sync_at' => now(), 'consecutive_failures' => 0, 'last_error' => null] + ($i->status === 'error' ? ['status' => 'active'] : []))->save();

            return;
        }
        $failures = (int) $i->consecutive_failures + 1;
        $limit = max(1, (int) $this->parameters->value('integraciones.fallos_para_pausar'));
        $pause = $failures >= $limit;
        $before = ['status' => $i->status, 'consecutive_failures' => (int) $i->consecutive_failures];
        $i->fill(['consecutive_failures' => $failures, 'last_error' => $error, 'status' => $pause ? 'paused' : 'error',
            'paused_reason' => $pause ? 'consecutive_failures' : $i->paused_reason])->save();
        if ($pause) {
            $this->audit->record('integration.auto_paused', 'integration', (string) $i->id, $before, ['status' => 'paused', 'consecutive_failures' => $failures], 'RN-INT-06');
            $this->outbox->record(DomainEventTypes::INTEGRATION_HEALTH_CHANGED, 'integration', (string) $i->id, ['integration_id' => (string) $i->id, 'status' => 'paused']);
            $this->notifier->notify('integration.paused', $this->administrators(), ['integration' => $i->name, 'failures' => (string) $failures], 'integration', (string) $i->id);
        }
    }

    /** @return list<string> */
    private function administrators(): array
    {
        return array_values(DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->whereNull('r.deleted_at')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->where('rp.permission_code', 'integrations.connections.update')
            ->join('users as u', 'u.id', '=', 'ur.user_id')->where('u.status', 'active')->whereNull('u.deleted_at')
            ->distinct()->pluck('ur.user_id')->map(fn ($id): string => (string) $id)->all());
    }
}
