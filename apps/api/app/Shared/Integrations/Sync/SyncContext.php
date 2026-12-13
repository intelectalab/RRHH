<?php

namespace App\Shared\Integrations\Sync;

use App\Shared\Integrations\Ports\ConnectorPort;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * INT-1 · Lo que un manejador o un suscriptor necesita de una integración: su configuración, el conector y la
 * correspondencia de identificadores propios y externos (integration_mappings). Las credenciales descifradas solo se
 * entregan al adaptador; no se exponen ni se registran (RN-INT-04).
 */
final class SyncContext
{
    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $credentials
     */
    public function __construct(
        public readonly string $integrationId,
        public readonly string $connectorCode,
        public readonly string $category,
        public readonly ?string $legalEntityId,
        public readonly array $config,
        private readonly array $credentials,
        private readonly ConnectorPort $port,
        public readonly ?string $userId = null,
    ) {}

    /** @return array{ok: bool, message: string} */
    public function test(): array
    {
        return $this->port->test($this->connectorCode, $this->config, $this->credentials);
    }

    /**
     * @param  array<string, mixed>  $extraConfig
     * @return array{records: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function pull(string $resource, ?string $cursor = null, array $extraConfig = []): array
    {
        return $this->port->pull($this->connectorCode, $resource, $extraConfig + $this->config, $this->credentials, $cursor);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, mixed>  $extraConfig
     * @return list<array{key: string, ok: bool, external_id: string|null, error: string|null}>
     */
    public function push(string $resource, array $records, string $idempotencyKey, array $extraConfig = []): array
    {
        return $this->port->push($this->connectorCode, $resource, $extraConfig + $this->config, $this->credentials, $records, $idempotencyKey);
    }

    public function isFake(): bool
    {
        return $this->port->isFake();
    }

    /** @param  array<string, mixed>|null  $data */
    public function map(string $entityType, string $entityId, string $externalId, ?array $data = null): void
    {
        DB::table('integration_mappings')->upsert([[
            'tenant_id' => TenancyScope::requireTenant(), 'integration_id' => $this->integrationId, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'external_id' => $externalId, 'external_data' => $data === null ? null : json_encode($data), 'synced_at' => now(), 'updated_at' => now(),
        ]], ['tenant_id', 'integration_id', 'entity_type', 'entity_id'], ['external_id', 'external_data', 'synced_at', 'updated_at']);
    }

    public function externalId(string $entityType, string $entityId): ?string
    {
        $v = DB::table('integration_mappings')->where('integration_id', $this->integrationId)->where('entity_type', $entityType)->where('entity_id', $entityId)->value('external_id');

        return $v === null ? null : (string) $v;
    }

    public function entityId(string $entityType, string $externalId): ?string
    {
        $v = DB::table('integration_mappings')->where('integration_id', $this->integrationId)->where('entity_type', $entityType)->where('external_id', $externalId)->value('entity_id');

        return $v === null ? null : (string) $v;
    }
}
