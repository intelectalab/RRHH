<?php

namespace App\Modules\PublicApi\Application;

use App\Modules\PublicApi\Domain\PublicEvents;
use App\Modules\PublicApi\Domain\WebhookEndpointStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Pagination\OffsetPaginator;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API-4 · Suscripciones de webhook de la organización: dirección, eventos del catálogo público y secreto de firma.
 *
 *  - El secreto se genera en el servidor, se guarda cifrado y se muestra entero solo al crear y al rotar; después,
 *    solo sus últimos caracteres (secret_hint).
 *  - La dirección debe ser HTTPS y pública (no localhost ni redes privadas) para no abrir la red interna.
 *  - Pausar, reanudar, rotar el secreto y probar son acciones (regla 3); cada cambio queda en la auditoría.
 */
final class WebhookService
{
    public const API_VERSION = 'v1';

    public function __construct(
        private readonly WebhookEndpointStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly WebhookDeliveries $deliveries,
    ) {}

    /**
     * @param  array{page?: int, per_page?: int, status?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $q = DB::table('webhook_endpoints')->whereNull('deleted_at')->orderByDesc('created_at');
        $status = ['active' => 'active', 'paused' => 'paused', 'failing' => 'disabled_by_failures'][$filters['status'] ?? ''] ?? null;
        if ($status !== null) {
            $q->where('status', $status);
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

    /**
     * @param  array{name?: string|null, url: string, events: list<string>}  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $url = $this->validUrl($input['url']);
        $events = $this->validEvents($input['events']);
        $secret = self::newSecret();
        $id = DB::transaction(function () use ($input, $url, $events, $secret, $userId): string {
            $id = (string) DB::table('webhook_endpoints')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(),
                'name' => mb_substr(trim((string) ($input['name'] ?? '')) ?: (string) parse_url($url, PHP_URL_HOST), 0, 120),
                'url' => $url,
                'secret_enc' => FieldCipher::encrypt($secret),
                'event_types' => $this->pgArray($events),
                'status' => 'active',
                'api_version' => self::API_VERSION,
                'created_by_user_id' => $userId,
            ], 'id');
            $this->audit->record('webhook_endpoint.created', 'webhook_endpoint', $id, null, ['url' => $url, 'events' => $events]);

            return $id;
        });

        return ['secret' => $secret] + $this->show($id);
    }

    /**
     * Edita nombre, dirección o eventos (el estado no se edita: va por acciones).
     *
     * @param  array{name?: string|null, url?: string|null, events?: list<string>|null}  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $row = $this->find($id);
        $changes = [];
        if (isset($input['name']) && trim($input['name']) !== '') {
            $changes['name'] = mb_substr(trim($input['name']), 0, 120);
        }
        if (isset($input['url'])) {
            $changes['url'] = $this->validUrl($input['url']);
        }
        if (isset($input['events'])) {
            $changes['event_types'] = $this->pgArray($this->validEvents($input['events']));
        }
        if ($changes !== []) {
            DB::transaction(function () use ($row, $changes): void {
                DB::table('webhook_endpoints')->where('id', $row->id)->update($changes);
                $before = array_intersect_key(['name' => $row->name, 'url' => $row->url, 'event_types' => $row->event_types], $changes);
                $this->audit->record('webhook_endpoint.updated', 'webhook_endpoint', $row->id, $before, $changes);
            });
        }

        return $this->show($row->id);
    }

    public function delete(string $id): void
    {
        $row = $this->find($id);
        DB::transaction(function () use ($row): void {
            DB::table('webhook_endpoints')->where('id', $row->id)->update(['deleted_at' => now()]);
            DB::table('webhook_deliveries')->where('webhook_endpoint_id', $row->id)->where('status', 'pending')->update(['status' => 'dead', 'next_attempt_at' => null]);
            $this->audit->record('webhook_endpoint.deleted', 'webhook_endpoint', $row->id, ['url' => $row->url], null);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action): array
    {
        $row = $this->find($id);
        $next = $this->machine->getNextState((string) $row->status, $action);
        DB::transaction(function () use ($row, $next, $action): void {
            $changes = ['status' => $next];
            if ($action === WebhookEndpointStateMachine::RESUME) {
                $changes['failure_count'] = 0;
            }
            DB::table('webhook_endpoints')->where('id', $row->id)->update($changes);
            $this->audit->record('webhook_endpoint.'.$action, 'webhook_endpoint', $row->id, ['status' => $row->status], ['status' => $next]);
        });

        return $this->show($row->id);
    }

    /**
     * Genera un secreto nuevo; el anterior deja de valer en el acto.
     *
     * @return array<string, mixed>
     */
    public function rotateSecret(string $id): array
    {
        $row = $this->find($id);
        $secret = self::newSecret();
        DB::transaction(function () use ($row, $secret): void {
            DB::table('webhook_endpoints')->where('id', $row->id)->update(['secret_enc' => FieldCipher::encrypt($secret)]);
            $this->audit->record('webhook_endpoint.secret_rotated', 'webhook_endpoint', $row->id, null, null);
        });

        return ['secret' => $secret] + $this->show($row->id);
    }

    /**
     * Envía un evento de prueba firmado (también una suscripción pausada: es para comprobar el receptor) y devuelve la
     * suscripción con el resultado en last_test; la entrega queda en el registro.
     *
     * @return array<string, mixed>
     */
    public function test(string $id): array
    {
        $row = $this->find($id);
        $delivery = $this->deliveries->enqueue((string) $row->id, PublicEvents::TEST_EVENT, null, ['message' => 'GestiaHR webhook test', 'endpoint_id' => (string) $row->id]);
        $this->audit->record('webhook_endpoint.tested', 'webhook_endpoint', $row->id, null, ['delivery_id' => $delivery]);
        $result = $this->deliveries->attempt($delivery);

        return $this->show((string) $row->id) + ['last_test' => $result];
    }

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('webhook_endpoints')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    private function validUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $ok = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && $host !== '' && ! isset($parts['user']) && mb_strlen($url) <= 500
            && $host !== 'localhost' && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.local') && ! str_ends_with($host, '.internal');
        $ip = trim($host, '[]');
        if ($ok && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $ok = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        if (! $ok) {
            throw $this->invalid('url', 'webhook_url_invalid');
        }

        return $url;
    }

    /**
     * @param  list<string>  $events
     * @return list<string>
     */
    private function validEvents(array $events): array
    {
        $events = array_values(array_unique(array_map('strval', $events)));
        if ($events === []) {
            throw $this->invalid('events', 'webhook_events_required');
        }
        foreach ($events as $event) {
            if (! in_array($event, PublicEvents::names(), true)) {
                throw $this->invalid('events', 'webhook_event_unknown', ['event' => $event]);
            }
        }

        return $events;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $secret = FieldCipher::decrypt((string) $r->secret_enc);

        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'url' => (string) $r->url,
            'events' => $this->parseArray((string) $r->event_types),
            'api_version' => (string) ($r->api_version ?? self::API_VERSION),
            'secret_hint' => '••••'.substr((string) $secret, -4),
            'status' => WebhookEndpointStateMachine::publicStatus((string) $r->status),
            'allowed_actions' => $this->machine->allowedActions((string) $r->status) === [] ? [] : array_values(array_filter($this->machine->allowedActions((string) $r->status), fn (string $a): bool => $a !== WebhookEndpointStateMachine::FAIL)),
            'failure_count' => (int) $r->failure_count,
            'last_success_at' => $r->last_success_at === null ? null : CarbonImmutable::parse((string) $r->last_success_at)->toIso8601String(),
            'last_failure_at' => $r->last_failure_at === null ? null : CarbonImmutable::parse((string) $r->last_failure_at)->toIso8601String(),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function invalid(string $field, string $code, array $meta = []): AyniException
    {
        $message = (string) trans("public_api.errors.{$code}", $meta);

        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => $code, 'message' => $message]]);
    }

    /**
     * @param  list<string>  $values
     */
    private function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /**
     * @return list<string>
     */
    private function parseArray(string $value): array
    {
        $inner = trim($value, '{}');

        return $inner === '' ? [] : array_map(fn (string $v): string => trim($v, '"'), explode(',', $inner));
    }
}
