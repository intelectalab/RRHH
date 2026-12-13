<?php

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\IntegrationStateMachine;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-1 · Integraciones instaladas por la organización.
 *
 * - Instalar es elegir un conector del catálogo y darle nombre, configuración y credenciales; activar no requiere
 *   desplegar. La configuración y las credenciales solo admiten los campos que declara el conector.
 * - RN-INT-04: las credenciales se cifran (FieldCipher) y nunca vuelven por la API ni van a la auditoría: solo se
 *   informa qué claves están guardadas.
 * - Probar llama al conector (falso fuera de producción) y deja el resultado; activar exige los campos obligatorios.
 * - Desconectar la retira a la papelera, borra sus credenciales y desconecta los calendarios de los usuarios.
 */
final class Connections
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly IntegrationStateMachine $machine,
        private readonly ConnectorGateway $gateway,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?EffectivePermissions $perms, ?string $category = null, ?string $q = null): array
    {
        $query = Integration::query()->join('integration_connectors AS c', 'c.code', '=', 'integrations.connector_code')
            ->select('integrations.*')->orderBy('integrations.name');
        if ($category !== null) {
            $query->where('c.category', $category);
        }
        if ($q !== null && $q !== '') {
            $query->where(fn ($w) => $w->where('integrations.name', 'ilike', '%'.$q.'%')->orWhere('c.name', 'ilike', '%'.$q.'%'));
        }

        return array_values($query->get()->map(fn (Integration $i): array => $this->present($i, $perms, false))->all());
    }

    public function find(string $id): Integration
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $i = Integration::query()->whereKey($id)->first();
        abort_unless($i instanceof Integration, 404);

        return $i;
    }

    /** @param  array<string, mixed>  $input */
    public function create(array $input, ?string $userId): Integration
    {
        $connector = $this->catalog->find(is_string($input['connector_code'] ?? null) ? $input['connector_code'] : '');
        if ($connector === null) {
            throw $this->invalid('connector_code', (string) trans('integrations.errors.connector_unknown'));
        }
        $schema = $this->catalog->schema($connector);
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw $this->invalid('name', (string) trans('integrations.errors.name_required'));
        }
        $entity = $this->entity($input['legal_entity_id'] ?? null);
        $config = $this->config($schema, $input['config'] ?? [], []);
        $credentials = $this->credentials($schema, $input['credentials'] ?? [], []);

        return DB::transaction(function () use ($connector, $name, $entity, $config, $credentials, $input, $userId): Integration {
            $i = new Integration;
            $i->fill(['connector_code' => (string) $connector->code, 'name' => $name, 'legal_entity_id' => $entity, 'config' => $config,
                'credentials_enc' => $credentials === [] ? null : FieldCipher::encrypt((string) json_encode($credentials)),
                'use_fake_adapter' => (bool) ($input['use_fake_adapter'] ?? false), 'status' => 'draft', 'installed_by_user_id' => $userId])->save();
            $this->audit->record('integration.installed', 'integration', (string) $i->id, null, $this->snapshot($i));
            $this->outbox->record(DomainEventTypes::INTEGRATION_INSTALLED, 'integration', (string) $i->id, ['integration_id' => (string) $i->id, 'connector_code' => (string) $connector->code]);

            return $i->refresh();
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(Integration $i, array $input, ?int $expectedVersion): Integration
    {
        if ($expectedVersion !== null && $expectedVersion !== (int) $i->lock_version) {
            throw new AyniException('conflict', 409, (string) trans('errors.conflict'));
        }
        if (array_key_exists('connector_code', $input) && $input['connector_code'] !== $i->connector_code) {
            throw $this->invalid('connector_code', (string) trans('integrations.errors.connector_fixed'));
        }
        $connector = $this->catalog->find($i->connector_code);
        abort_unless($connector !== null, 404);
        $schema = $this->catalog->schema($connector);
        $changes = [];
        if (array_key_exists('name', $input)) {
            $name = trim((string) $input['name']);
            if ($name === '' || mb_strlen($name) > 120) {
                throw $this->invalid('name', (string) trans('integrations.errors.name_required'));
            }
            $changes['name'] = $name;
        }
        if (array_key_exists('legal_entity_id', $input)) {
            $changes['legal_entity_id'] = $this->entity($input['legal_entity_id']);
        }
        if (array_key_exists('config', $input)) {
            $changes['config'] = $this->config($schema, $input['config'], (array) ($i->config ?? []));
        }
        if (array_key_exists('credentials', $input)) {
            $merged = $this->credentials($schema, $input['credentials'], $this->storedCredentials($i));
            $changes['credentials_enc'] = $merged === [] ? null : FieldCipher::encrypt((string) json_encode($merged));
        }
        if (array_key_exists('use_fake_adapter', $input)) {
            $changes['use_fake_adapter'] = (bool) $input['use_fake_adapter'];
        }
        $before = $this->snapshot($i);
        $i->fill($changes)->save();
        $this->audit->record('integration.updated', 'integration', (string) $i->id, $before, $this->snapshot($i->refresh()));

        return $i;
    }

    public function test(Integration $i): Integration
    {
        try {
            $r = $this->gateway->context((string) $i->id, null, null, false)->test();
        } catch (AyniException $e) {
            throw $e;
        } catch (Throwable $e) {
            $r = ['ok' => false, 'message' => (string) trans('integrations.errors.provider_unavailable')];
        }
        $i->fill(['last_test_at' => CarbonImmutable::now(), 'last_test_ok' => $r['ok'], 'last_error' => $r['ok'] ? $i->last_error : mb_substr($r['message'], 0, 500)])->save();
        $this->audit->record('integration.tested', 'integration', (string) $i->id, null, ['ok' => $r['ok']]);

        return $i->refresh();
    }

    public function activate(Integration $i): Integration
    {
        $to = $this->machine->getNextState($i->status, IntegrationStateMachine::ACTIVATE);
        $connector = $this->catalog->find($i->connector_code);
        abort_unless($connector !== null, 404);
        $missing = [];
        $credentials = $this->storedCredentials($i);
        foreach ($this->catalog->schema($connector)['fields'] as $f) {
            $value = $f['secret'] ? ($credentials[$f['key']] ?? null) : (($i->config ?? [])[$f['key']] ?? null);
            if ($f['required'] && ($value === null || $value === '')) {
                $missing[] = ['field' => ($f['secret'] ? 'credentials.' : 'config.').$f['key'], 'rule' => 'required', 'message' => (string) trans('integrations.errors.field_required', ['field' => $f['label']])];
            }
        }
        if ($missing !== []) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.errors.missing_configuration'), $missing);
        }

        return $this->move($i, $to, 'integration.activated', ['consecutive_failures' => 0, 'paused_reason' => null]);
    }

    public function pause(Integration $i, ?string $reason): Integration
    {
        $to = $this->machine->getNextState($i->status, IntegrationStateMachine::PAUSE);

        return $this->move($i, $to, 'integration.paused', ['paused_reason' => $reason === null || trim($reason) === '' ? 'manual' : mb_substr(trim($reason), 0, 300)], $reason);
    }

    public function disconnect(Integration $i, ?string $reason): Integration
    {
        $to = $this->machine->getNextState($i->status, IntegrationStateMachine::DISCONNECT);

        return DB::transaction(function () use ($i, $to, $reason): Integration {
            $before = $this->snapshot($i);
            $i->fill(['status' => $to, 'credentials_enc' => null, 'paused_reason' => 'disconnected'])->save();
            DB::table('calendar_links')->where('integration_id', $i->id)->where('status', 'active')->update(['status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);
            $i->delete();
            $this->audit->record('integration.disconnected', 'integration', (string) $i->id, $before, ['status' => 'disconnected', 'credential_keys' => []], $reason);
            $this->outbox->record(DomainEventTypes::INTEGRATION_HEALTH_CHANGED, 'integration', (string) $i->id, ['integration_id' => (string) $i->id, 'status' => 'disconnected']);

            return $i;
        });
    }

    /** @return list<array<string, mixed>> */
    public function health(): array
    {
        return array_values(Integration::query()->orderBy('name')->get()->map(function (Integration $i): array {
            $p = $this->present($i, null, false);

            return ['id' => $p['id'], 'name' => $p['name'], 'connector_code' => $p['connector_code'], 'category' => $p['category'], 'status' => $p['status'],
                'health' => $p['health'], 'consecutive_failures' => $p['consecutive_failures'], 'last_sync_at' => $p['last_sync_at'], 'last_error' => $p['last_error']];
        })->all());
    }

    /** @return array<string, mixed> */
    public function present(Integration $i, ?EffectivePermissions $perms, bool $detail = true): array
    {
        $connector = $this->catalog->find($i->connector_code);
        $schema = $connector === null ? ['reads' => [], 'writes' => [], 'resources' => []] : $this->catalog->schema($connector);
        $last = DB::table('integration_sync_runs')->where('integration_id', $i->id)->orderByDesc('started_at')->orderByDesc('id')->limit($detail ? 5 : 1)->get();
        $actions = [];
        if ($perms !== null && ! $i->trashed()) {
            foreach ($this->machine->allowedActions($i->status) as $a) {
                if ($perms->has('integrations.connections.'.$a)) {
                    $actions[] = $a;
                }
            }
            if ($perms->has('integrations.connections.test')) {
                $actions[] = 'test';
            }
            if ($this->machine->canSync($i->status) && $perms->has('integrations.connections.sync')) {
                $actions[] = 'sync';
            }
            if ($perms->has('integrations.connections.update')) {
                $actions[] = 'update';
            }
        }

        return [
            'id' => (string) $i->id,
            'connector_code' => $i->connector_code,
            'connector_name' => $connector?->name,
            'category' => $connector?->category,
            'name' => $i->name,
            'legal_entity_id' => $i->legal_entity_id,
            'config' => (object) ($i->config ?? []),
            'credential_keys' => array_keys($this->storedCredentials($i)),
            'use_fake_adapter' => (bool) $i->use_fake_adapter,
            'status' => $i->trashed() ? 'paused' : $i->status,
            'health' => $this->healthOf($i, $last->first()),
            'consecutive_failures' => (int) $i->consecutive_failures,
            'last_sync_at' => $this->iso($i->last_sync_at),
            'last_error' => $i->last_error,
            'last_test_at' => $this->iso($i->last_test_at),
            'last_test_ok' => $i->last_test_ok,
            'paused_reason' => $i->paused_reason,
            'reads' => $schema['reads'],
            'writes' => $schema['writes'],
            'resources' => $schema['resources'],
            'last_runs' => $last->map(fn (\stdClass $r): array => Synchronizer::presentRun($r))->values()->all(),
            'allowed_actions' => $actions,
            'created_at' => $this->iso($i->created_at),
            'updated_at' => $this->iso($i->updated_at),
        ];
    }

    private function healthOf(Integration $i, ?\stdClass $lastRun): string
    {
        if ($i->trashed() || in_array($i->status, ['paused', 'error'], true)) {
            return 'down';
        }
        if ($i->status === 'draft') {
            return 'unknown';
        }
        if ((int) $i->consecutive_failures > 0 || ($lastRun !== null && in_array($lastRun->status, ['partial', 'failed'], true))) {
            return 'degraded';
        }

        return $lastRun === null && $i->last_test_ok === null ? 'unknown' : 'ok';
    }

    /** @param  array<string, mixed>  $extra */
    private function move(Integration $i, string $to, string $action, array $extra, ?string $reason = null): Integration
    {
        return DB::transaction(function () use ($i, $to, $action, $extra, $reason): Integration {
            $before = $this->snapshot($i);
            $i->fill(['status' => $to] + $extra)->save();
            $this->audit->record($action, 'integration', (string) $i->id, $before, $this->snapshot($i->refresh()), $reason);
            $this->outbox->record(DomainEventTypes::INTEGRATION_HEALTH_CHANGED, 'integration', (string) $i->id, ['integration_id' => (string) $i->id, 'status' => $to]);

            return $i;
        });
    }

    /** @return array<string, mixed> sin credenciales (RN-INT-04) */
    private function snapshot(Integration $i): array
    {
        return ['connector_code' => $i->connector_code, 'name' => $i->name, 'legal_entity_id' => $i->legal_entity_id, 'config' => $i->config,
            'credential_keys' => array_keys($this->storedCredentials($i)), 'use_fake_adapter' => (bool) $i->use_fake_adapter, 'status' => $i->status];
    }

    /** @return array<string, string> */
    private function storedCredentials(Integration $i): array
    {
        $enc = $i->credentials_enc;

        /** @var array<string, string> */
        return is_string($enc) && $enc !== '' ? (array) json_decode(FieldCipher::decrypt($enc), true) : [];
    }

    /**
     * @param  array{fields: list<array{key: string, label: string, secret: bool, required: bool}>}  $schema
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function config(array $schema, mixed $input, array $current): array
    {
        if (! is_array($input)) {
            throw $this->invalid('config', (string) trans('integrations.errors.config_object'));
        }
        $allowed = array_column(array_filter($schema['fields'], fn (array $f): bool => ! $f['secret']), 'key');
        foreach ($input as $k => $v) {
            if (! in_array($k, $allowed, true) || (! is_scalar($v) && $v !== null)) {
                throw $this->invalid('config.'.$k, (string) trans('integrations.errors.field_unknown'));
            }
            if ($v === null || $v === '') {
                unset($current[$k]);
            } else {
                $current[$k] = is_string($v) ? mb_substr(trim($v), 0, 500) : $v;
            }
        }

        return $current;
    }

    /**
     * @param  array{fields: list<array{key: string, label: string, secret: bool, required: bool}>}  $schema
     * @param  array<string, string>  $current
     * @return array<string, string>
     */
    private function credentials(array $schema, mixed $input, array $current): array
    {
        if (! is_array($input)) {
            throw $this->invalid('credentials', (string) trans('integrations.errors.config_object'));
        }
        $allowed = array_column(array_filter($schema['fields'], fn (array $f): bool => $f['secret']), 'key');
        foreach ($input as $k => $v) {
            if (! in_array($k, $allowed, true) || (! is_string($v) && $v !== null)) {
                throw $this->invalid('credentials.'.$k, (string) trans('integrations.errors.field_unknown'));
            }
            if ($v === null || $v === '') {
                unset($current[$k]);
            } else {
                $current[$k] = mb_substr($v, 0, 4000);
            }
        }

        return $current;
    }

    private function entity(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! is_string($id) || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1 || ! DB::table('legal_entities')->where('id', $id)->whereNull('deleted_at')->exists()) {
            throw $this->invalid('legal_entity_id', (string) trans('integrations.errors.entity_unknown'));
        }

        return $id;
    }

    private function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse($v)->toIso8601String();
    }

    private function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public static function invalidTransition(string $status): InvalidTransitionException
    {
        return new InvalidTransitionException($status);
    }
}
