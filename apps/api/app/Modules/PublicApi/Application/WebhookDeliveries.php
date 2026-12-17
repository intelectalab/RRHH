<?php

namespace App\Modules\PublicApi\Application;

use App\Modules\PublicApi\Domain\PublicEvents;
use App\Modules\PublicApi\Domain\WebhookEndpointStateMachine;
use App\Modules\PublicApi\Domain\WebhookSignature;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Ports\WebhookPort;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Pagination\OffsetPaginator;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * API-4 · Entregas de webhooks.
 *
 *  - Salen del outbox: el suscriptor del evento interno crea una entrega por suscripción activa que escucha el evento
 *    público (una sola por par evento-suscripción: el identificador del evento deduplica, regla 9).
 *  - Cada intento va firmado (X-Gestia-Signature) con el identificador del evento (X-Gestia-Event-Id) para que el
 *    receptor deduplique; el cuerpo lleva solo identificadores (RN-API-04).
 *  - RN-API-05: un intento fallido se reprograma con espera creciente (webhooks.espera_base_segundos × 2^(n-1)); al
 *    agotar webhooks.intentos_maximos la entrega queda «agotada», la suscripción se marca con error y se avisa a los
 *    administradores. El administrador reenvía una entrega desde el registro.
 */
final class WebhookDeliveries
{
    private const DEFAULT_MAX_ATTEMPTS = 8;

    private const DEFAULT_BASE_SECONDS = 60;

    private const DEFAULT_TIMEOUT = 10;

    private const MAX_WAIT_SECONDS = 21600;

    public function __construct(
        private readonly WebhookPort $sender,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
        private readonly Notifier $notifier,
        private readonly WebhookEndpointStateMachine $machine,
    ) {}

    /**
     * Crea las entregas de un evento interno del outbox. Devuelve los ids de las entregas creadas.
     *
     * @return list<string>
     */
    public function fanOut(OutboxEvent $event): array
    {
        $created = [];
        foreach (PublicEvents::fromInternal((string) $event->event_type) as $name) {
            $endpoints = DB::table('webhook_endpoints')->whereNull('deleted_at')->where('status', 'active')
                ->whereRaw('? = ANY(event_types)', [$name])->pluck('id');
            foreach ($endpoints as $endpointId) {
                $exists = DB::table('webhook_deliveries')->where('webhook_endpoint_id', $endpointId)->where('outbox_event_id', $event->id)
                    ->where('event_type', $name)->exists();
                if (! $exists) {
                    $created[] = $this->enqueue((string) $endpointId, $name, (string) $event->id, PublicEvents::data($name, (array) $event->payload), $event->occurred_at->toIso8601String());
                }
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function enqueue(string $endpointId, string $eventName, ?string $outboxEventId, array $data, ?string $occurredAt = null): string
    {
        $eventId = $outboxEventId ?? (string) Str::uuid();
        $payload = [
            'id' => $eventId,
            'type' => $eventName,
            'api_version' => WebhookService::API_VERSION,
            'occurred_at' => $occurredAt ?? now()->toIso8601String(),
            'tenant_id' => TenancyScope::requireTenant(),
            'data' => $data,
        ];
        if (isset(PublicEvents::CATALOG[$eventName])) {
            $payload['resource'] = (string) preg_replace_callback('#\{([a-z_]+)\}#', fn (array $m): string => (string) ($data[$m[1]] ?? ''), PublicEvents::CATALOG[$eventName]['resource']);
        }

        return (string) DB::table('webhook_deliveries')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(),
            'webhook_endpoint_id' => $endpointId,
            'outbox_event_id' => $outboxEventId,
            'event_type' => $eventName,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'attempt' => 0,
            'status' => 'pending',
            'next_attempt_at' => now(),
        ], 'id');
    }

    /**
     * Un intento de entrega. Devuelve la entrega con su resultado.
     *
     * @return array<string, mixed>
     */
    public function attempt(string $deliveryId): array
    {
        $delivery = DB::table('webhook_deliveries')->where('id', $deliveryId)->first();
        if ($delivery === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $endpoint = DB::table('webhook_endpoints')->where('id', $delivery->webhook_endpoint_id)->first();
        if ($endpoint === null || $endpoint->deleted_at !== null || ! in_array($delivery->status, ['pending', 'failed'], true)) {
            return $this->show($deliveryId);
        }

        $attempt = (int) $delivery->attempt + 1;
        $body = (string) $delivery->payload;
        $timestamp = now()->getTimestamp();
        $eventId = (string) (json_decode($body, true)['id'] ?? $delivery->id);
        $headers = [
            'User-Agent' => 'GestiaHR-Webhooks/1',
            'X-Gestia-Event' => (string) $delivery->event_type,
            'X-Gestia-Event-Id' => $eventId,
            'X-Gestia-Delivery' => (string) $delivery->id,
            'X-Gestia-Attempt' => (string) $attempt,
            WebhookSignature::HEADER => WebhookSignature::sign(FieldCipher::decrypt((string) $endpoint->secret_enc), $timestamp, $body),
        ];
        $timeout = max(1, min(30, (int) ($this->parameters->value('webhooks.tiempo_espera_segundos') ?? self::DEFAULT_TIMEOUT)));
        try {
            $result = $this->sender->post((string) $endpoint->url, $body, $headers, $timeout);
        } catch (Throwable $e) {
            $result = ['status' => null, 'body' => '', 'duration_ms' => 0, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
        $ok = $result['status'] !== null && $result['status'] >= 200 && $result['status'] < 300;

        DB::transaction(function () use ($delivery, $endpoint, $attempt, $result, $ok): void {
            $common = ['attempt' => $attempt, 'response_status' => $result['status'], 'duration_ms' => $result['duration_ms'],
                'response_body' => $result['error'] !== null ? $result['error'] : mb_substr($result['body'], 0, 2000)];
            if ($ok) {
                DB::table('webhook_deliveries')->where('id', $delivery->id)->update($common + ['status' => 'delivered', 'delivered_at' => now(), 'next_attempt_at' => null]);
                DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['last_success_at' => now(), 'failure_count' => 0]);

                return;
            }
            $max = max(1, (int) ($this->parameters->value('webhooks.intentos_maximos') ?? self::DEFAULT_MAX_ATTEMPTS));
            DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['last_failure_at' => now(), 'failure_count' => (int) $endpoint->failure_count + 1]);
            if ($attempt < $max) {
                $base = max(1, (int) ($this->parameters->value('webhooks.espera_base_segundos') ?? self::DEFAULT_BASE_SECONDS));
                $wait = min(self::MAX_WAIT_SECONDS, $base * (2 ** ($attempt - 1)));
                DB::table('webhook_deliveries')->where('id', $delivery->id)->update($common + ['status' => 'failed', 'next_attempt_at' => now()->addSeconds($wait)]);

                return;
            }
            DB::table('webhook_deliveries')->where('id', $delivery->id)->update($common + ['status' => 'dead', 'next_attempt_at' => null]);
            $this->exhausted($delivery, $endpoint, $attempt);
        });

        return $this->show((string) $delivery->id);
    }

    /**
     * Procesa las entregas vencidas de la organización activa. Devuelve cuántas intentó.
     */
    public function runDue(int $limit = 100): int
    {
        $ids = DB::table('webhook_deliveries')->whereIn('status', ['pending', 'failed'])->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->attempt((string) $id);
        }

        return count($ids);
    }

    /**
     * Reenvío manual desde el registro: la entrega vuelve a intentarse ahora (también una ya entregada o agotada).
     *
     * @return array<string, mixed>
     */
    public function retry(string $id): array
    {
        $row = $this->find($id);
        $endpoint = DB::table('webhook_endpoints')->where('id', $row->webhook_endpoint_id)->first();
        if ($endpoint === null || $endpoint->deleted_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('public_api.errors.webhook_endpoint_deleted'), [], ['from' => (string) $row->status, 'action' => 'retry']);
        }
        if ($row->status === 'pending') {
            throw new AyniException('invalid_transition', 409, (string) trans('errors.invalid_transition'), [], ['from' => 'pending', 'action' => 'retry', 'allowed_actions' => []]);
        }
        DB::table('webhook_deliveries')->where('id', $row->id)->update(['status' => 'pending', 'attempt' => 0, 'next_attempt_at' => now()]);
        $this->audit->record('webhook_delivery.retried', 'webhook_delivery', (string) $row->id, ['status' => $row->status], ['status' => 'pending']);

        return $this->attempt((string) $row->id);
    }

    /**
     * @param  array{page?: int, per_page?: int, status?: string|null, endpoint_id?: string|null, event?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $q = DB::table('webhook_deliveries')->orderByDesc('created_at');
        $status = ['pending' => 'pending', 'delivered' => 'delivered', 'failed' => 'failed', 'exhausted' => 'dead'][$filters['status'] ?? ''] ?? null;
        if ($status !== null) {
            $q->where('status', $status);
        }
        if (is_string($filters['endpoint_id'] ?? null) && Str::isUuid($filters['endpoint_id'])) {
            $q->where('webhook_endpoint_id', $filters['endpoint_id']);
        }
        if (is_string($filters['event'] ?? null) && $filters['event'] !== '') {
            $q->where('event_type', $filters['event']);
        }
        $page = OffsetPaginator::paginate($q, (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 25));
        $page['data'] = array_values(array_map(fn (array $r): array => $this->present((object) $r), $page['data']));

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    private function exhausted(\stdClass $delivery, \stdClass $endpoint, int $attempts): void
    {
        $this->outbox->record(DomainEventTypes::WEBHOOK_DELIVERY_FAILED, 'webhook_delivery', (string) $delivery->id, [
            'webhook_delivery_id' => (string) $delivery->id, 'webhook_endpoint_id' => (string) $endpoint->id, 'event_type' => (string) $delivery->event_type, 'attempts' => $attempts,
        ]);
        if ($this->machine->can((string) $endpoint->status, WebhookEndpointStateMachine::FAIL)) {
            DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['status' => $this->machine->getNextState((string) $endpoint->status, WebhookEndpointStateMachine::FAIL)]);
            $this->audit->record('webhook_endpoint.fail', 'webhook_endpoint', (string) $endpoint->id, ['status' => $endpoint->status], ['status' => 'disabled_by_failures']);
            try {
                $this->notifier->notify('webhook.failing', $this->adminUsers(), ['endpoint' => (string) $endpoint->name, 'url' => (string) $endpoint->url, 'count' => (string) $attempts],
                    'webhook_endpoint', (string) $endpoint->id);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function adminUsers(): array
    {
        $users = [];
        foreach (DB::table('roles')->where('system_role_code', 'admin_empresa')->whereNull('deleted_at')->pluck('id') as $roleId) {
            $users = [...$users, ...$this->notifier->usersWithRole((string) $roleId)];
        }

        return array_values(array_unique(array_map('strval', $users)));
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('webhook_deliveries')->where('id', $id)->first() : null;
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $payload = json_decode((string) $r->payload, true);
        $iso = fn (mixed $v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();

        return [
            'id' => (string) $r->id,
            'endpoint_id' => (string) $r->webhook_endpoint_id,
            'event' => (string) $r->event_type,
            'event_id' => is_array($payload) && isset($payload['id']) ? (string) $payload['id'] : null,
            'attempts' => (int) $r->attempt,
            'response_code' => $r->response_status === null ? null : (int) $r->response_status,
            'response_body' => $r->response_body === null ? null : (string) $r->response_body,
            'duration_ms' => $r->duration_ms === null ? null : (int) $r->duration_ms,
            'next_attempt_at' => $iso($r->next_attempt_at),
            'delivered_at' => $iso($r->delivered_at),
            'status' => $r->status === 'dead' ? 'exhausted' : (string) $r->status,
            'payload' => is_array($payload) ? $payload : null,
            'created_at' => $iso($r->created_at),
        ];
    }
}
