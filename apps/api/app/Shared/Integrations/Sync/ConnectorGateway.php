<?php

namespace App\Shared\Integrations\Sync;

use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Security\FieldCipher;
use Illuminate\Support\Facades\DB;

/**
 * INT-1 · Acceso de los módulos a las integraciones de la organización activa sin depender del módulo de
 * integraciones ni de un proveedor: elegir la integración activa de una categoría y obtener su contexto.
 */
final class ConnectorGateway
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    /**
     * Integración activa de alguna de las categorías; con empresa, primero la de la empresa y luego la de toda la organización.
     *
     * @param  list<string>  $categories
     */
    public function active(array $categories, ?string $legalEntityId = null): ?string
    {
        $row = DB::table('integrations AS i')->join('integration_connectors AS c', 'c.code', '=', 'i.connector_code')
            ->whereIn('c.category', $categories)->where('i.status', 'active')->whereNull('i.deleted_at')
            ->where(fn ($q) => $legalEntityId === null ? $q->whereNull('i.legal_entity_id') : $q->whereNull('i.legal_entity_id')->orWhere('i.legal_entity_id', $legalEntityId))
            ->orderByRaw('i.legal_entity_id IS NULL')->orderBy('i.created_at')->value('i.id');

        return $row === null ? null : (string) $row;
    }

    /**
     * @param  list<string>|null  $categories  si se indica, la integración debe ser de una de ellas
     */
    public function context(string $integrationId, ?string $userId = null, ?array $categories = null, bool $requireActive = true): SyncContext
    {
        $i = DB::table('integrations AS i')->join('integration_connectors AS c', 'c.code', '=', 'i.connector_code')
            ->where('i.id', $integrationId)->whereNull('i.deleted_at')->first(['i.*', 'c.category']);
        if ($i === null || ($categories !== null && ! in_array((string) $i->category, $categories, true))) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.errors.integration_unknown'),
                [['field' => 'integration_id', 'rule' => 'exists', 'message' => (string) trans('integrations.errors.integration_unknown')]]);
        }
        if ($requireActive && $i->status !== 'active') {
            throw new AyniException('integration_not_active', 409, (string) trans('integrations.errors.not_active'));
        }
        /** @var array<string, mixed> $config */
        $config = is_string($i->config) ? (array) json_decode($i->config, true) : [];
        /** @var array<string, string> $credentials */
        $credentials = is_string($i->credentials_enc) && $i->credentials_enc !== '' ? (array) json_decode(FieldCipher::decrypt($i->credentials_enc), true) : [];

        return new SyncContext((string) $i->id, (string) $i->connector_code, (string) $i->category, $i->legal_entity_id === null ? null : (string) $i->legal_entity_id,
            $config, $credentials, $this->integrations->connector((string) $i->connector_code, (bool) $i->use_fake_adapter), $userId);
    }
}
