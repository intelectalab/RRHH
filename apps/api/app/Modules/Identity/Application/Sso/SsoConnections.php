<?php

namespace App\Modules\Identity\Application\Sso;

use App\Modules\Identity\Application\UserService;
use App\Modules\Identity\Infrastructure\Models\SsoConnection;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-5 · Conexiones de inicio de sesión único (SAML u OIDC) de la organización.
 *
 * - Los dominios marcados como obligados (enforced) no admiten clave: sus usuarios entran por SSO. El ingreso con
 *   documento o usuario sigue para el personal operativo.
 * - Con aprovisionamiento, el primer ingreso crea el usuario con el rol que mapea su grupo del proveedor o el rol por
 *   defecto; después los roles y el alcance se administran en GestiaHR (RN-INT-08).
 * - Sincronizar el directorio da de baja (suspende) a quien el proveedor desactivó o ya no lista.
 * - El secreto del cliente se cifra y no vuelve por la API (RN-INT-04).
 */
final class SsoConnections
{
    private const TRANSITIONS = ['draft' => ['activate' => 'active'], 'active' => ['deactivate' => 'inactive'], 'inactive' => ['activate' => 'active']];

    public function __construct(
        private readonly IntegrationManager $integrations,
        private readonly UserService $users,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?EffectivePermissions $perms): array
    {
        return array_values(SsoConnection::query()->orderBy('name')->get()->map(fn (SsoConnection $c): array => $this->present($c, $perms))->all());
    }

    public function find(string $id): SsoConnection
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $c = SsoConnection::query()->whereKey($id)->first();
        abort_unless($c instanceof SsoConnection, 404);

        return $c;
    }

    /** @param  array<string, mixed>  $input */
    public function create(array $input): SsoConnection
    {
        $data = $this->validated($input, null);

        return DB::transaction(function () use ($data): SsoConnection {
            $c = new SsoConnection;
            $this->apply($c, $data + ['status' => 'draft']);
            $this->audit->record('sso_connection.created', 'sso_connection', (string) $c->id, null, $this->snapshot($c));

            return $c->refresh();
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(SsoConnection $c, array $input, ?int $expectedVersion): SsoConnection
    {
        if ($expectedVersion !== null && $expectedVersion !== (int) $c->lock_version) {
            throw new AyniException('conflict', 409, (string) trans('errors.conflict'));
        }
        $data = $this->validated($input, $c);
        $before = $this->snapshot($c);
        $this->apply($c, $data);
        $this->audit->record('sso_connection.updated', 'sso_connection', (string) $c->id, $before, $this->snapshot($c->refresh()));

        return $c;
    }

    public function transition(SsoConnection $c, string $action): SsoConnection
    {
        $to = self::TRANSITIONS[$c->status][$action] ?? null;
        if ($to === null) {
            throw new InvalidTransitionException($c->status, array_keys(self::TRANSITIONS[$c->status] ?? []));
        }
        if ($action === 'activate' && $this->domains($c) === []) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.sso.domains_required'),
                [['field' => 'domains', 'rule' => 'required', 'message' => (string) trans('integrations.sso.domains_required')]]);
        }
        $before = $this->snapshot($c);
        $c->fill(['status' => $to])->save();
        $this->audit->record('sso_connection.'.($action === 'activate' ? 'activated' : 'deactivated'), 'sso_connection', (string) $c->id, $before, $this->snapshot($c->refresh()));

        return $c;
    }

    /**
     * Baja de usuarios que el proveedor desactivó o ya no lista. Solo toca usuarios que entraron por esta conexión.
     *
     * @return array{connection: SsoConnection, deactivated: int, checked: int}
     */
    public function syncDirectory(SsoConnection $c): array
    {
        if ($c->status !== 'active') {
            throw new InvalidTransitionException($c->status, array_keys(self::TRANSITIONS[$c->status] ?? []));
        }
        try {
            $entries = $this->integrations->sso($c->protocol)->directory($this->connectionData($c));
        } catch (Throwable) {
            throw new AyniException('upstream_unavailable', 503, (string) trans('integrations.errors.provider_unavailable'));
        }
        $active = [];
        foreach ($entries as $e) {
            if ($e['active']) {
                $active[] = $e['subject'];
            }
        }
        $deactivated = 0;
        $checked = 0;
        foreach ($this->linkedUsers($c) as $subject => $userId) {
            $checked++;
            if (in_array($subject, $active, true)) {
                continue;
            }
            $user = User::query()->whereKey($userId)->first();
            if ($user instanceof User && in_array($user->status, [User::STATUS_ACTIVE, User::STATUS_INVITED, User::STATUS_LOCKED], true)) {
                try {
                    $this->users->suspend($user, (string) trans('integrations.sso.deprovisioned'));
                    $deactivated++;
                } catch (Throwable) {
                    // El último administrador no se suspende; queda en el resumen como revisado.
                }
            }
        }
        $c->fill(['last_directory_sync_at' => CarbonImmutable::now()])->save();
        $this->audit->record('sso_connection.directory_synced', 'sso_connection', (string) $c->id, null, ['checked' => $checked, 'deactivated' => $deactivated]);

        return ['connection' => $c->refresh(), 'deactivated' => $deactivated, 'checked' => $checked];
    }

    /** @return array<string, mixed> */
    public function present(SsoConnection $c, ?EffectivePermissions $perms): array
    {
        $actions = [];
        if ($perms !== null) {
            foreach (array_keys(self::TRANSITIONS[$c->status] ?? []) as $a) {
                if ($perms->has('integrations.sso.'.$a)) {
                    $actions[] = $a;
                }
            }
            if ($c->status === 'active' && $perms->has('integrations.sso.sync_directory')) {
                $actions[] = 'sync_directory';
            }
            if ($perms->has('integrations.sso.update')) {
                $actions[] = 'update';
            }
        }

        return [
            'id' => (string) $c->id, 'name' => $c->name, 'protocol' => $c->protocol, 'issuer' => $c->issuer, 'metadata_url' => $c->metadata_url,
            'client_id' => $c->client_id, 'has_client_secret' => $c->client_secret_enc !== null && $c->client_secret_enc !== '', 'certificate' => $c->certificate,
            'domains' => $this->domains($c), 'enforced' => (bool) $c->enforced, 'auto_provision' => (bool) $c->auto_provision,
            'default_role_id' => $c->default_role_id, 'group_role_map' => (object) $this->groupMap($c), 'status' => $c->status,
            'last_directory_sync_at' => $c->last_directory_sync_at === null ? null : CarbonImmutable::parse($c->last_directory_sync_at)->toIso8601String(),
            'users_count' => count($this->linkedUsers($c)), 'allowed_actions' => $actions,
            'created_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($c->updated_at)->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> datos que necesita el adaptador, con el secreto descifrado */
    public function connectionData(SsoConnection $c): array
    {
        return ['id' => (string) $c->id, 'protocol' => $c->protocol, 'issuer' => $c->issuer, 'metadata_url' => $c->metadata_url, 'client_id' => $c->client_id,
            'client_secret' => $c->client_secret_enc === null || $c->client_secret_enc === '' ? null : FieldCipher::decrypt($c->client_secret_enc), 'certificate' => $c->certificate];
    }

    /** @return list<string> */
    public function domains(SsoConnection $c): array
    {
        $raw = DB::table('sso_connections')->where('id', $c->id)->value('domains');

        return self::parseArray(is_string($raw) ? $raw : null);
    }

    /** @return array<string, string> grupo del proveedor => role_id */
    public function groupMap(SsoConnection $c): array
    {
        $raw = DB::table('sso_connections')->where('id', $c->id)->value('group_role_map');

        /** @var array<string, string> */
        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }

    /** @return list<string> */
    public static function parseArray(?string $pg): array
    {
        if ($pg === null || $pg === '{}' || $pg === '') {
            return [];
        }

        return array_values(array_filter(array_map(fn (?string $v): string => trim((string) $v, '" '), str_getcsv(trim($pg, '{}'))), fn (string $v): bool => $v !== ''));
    }

    /** @return array<string, string> sujeto en el proveedor => user_id */
    public function linkedUsers(SsoConnection $c): array
    {
        $out = [];
        foreach (DB::table('user_identities')->where('kind', 'sso')->get(['user_id', 'identifier_enc']) as $row) {
            $value = FieldCipher::decrypt((string) $row->identifier_enc);
            if (str_starts_with($value, strtolower((string) $c->id).':')) {
                $out[substr($value, strlen((string) $c->id) + 1)] = (string) $row->user_id;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data */
    private function apply(SsoConnection $c, array $data): void
    {
        $domains = $data['domains'] ?? null;
        $map = $data['group_role_map'] ?? null;
        unset($data['domains'], $data['group_role_map']);
        if (array_key_exists('client_secret', $data)) {
            $secret = $data['client_secret'];
            unset($data['client_secret']);
            $data['client_secret_enc'] = $secret === null || $secret === '' ? null : FieldCipher::encrypt((string) $secret);
        }
        $c->fill($data)->save();
        $extra = [];
        if (is_array($domains)) {
            $extra['domains'] = '{'.implode(',', array_map(fn (string $d): string => '"'.$d.'"', $domains)).'}';
        }
        if (is_array($map)) {
            $extra['group_role_map'] = json_encode((object) $map);
        }
        if ($extra !== []) {
            DB::table('sso_connections')->where('id', $c->id)->update($extra);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?SsoConnection $current): array
    {
        $out = [];
        $creating = $current === null;
        foreach (['name' => 120, 'issuer' => 500, 'metadata_url' => 1000, 'client_id' => 300] as $field => $max) {
            if (array_key_exists($field, $input) || ($creating && $field === 'name')) {
                $v = $input[$field] ?? null;
                if ($v !== null && (! is_string($v) || mb_strlen($v) > $max)) {
                    throw $this->invalid($field);
                }
                if ($field === 'name' && (! is_string($v) || trim($v) === '')) {
                    throw $this->invalid('name');
                }
                if ($field === 'metadata_url' && is_string($v) && $v !== '' && ! str_starts_with($v, 'https://')) {
                    throw $this->invalid('metadata_url');
                }
                $out[$field] = is_string($v) ? trim($v) : null;
            }
        }
        if (array_key_exists('protocol', $input) || $creating) {
            if (! in_array($input['protocol'] ?? null, ['saml', 'oidc'], true)) {
                throw $this->invalid('protocol');
            }
            $out['protocol'] = $input['protocol'];
        }
        if (array_key_exists('client_secret', $input)) {
            if ($input['client_secret'] !== null && (! is_string($input['client_secret']) || mb_strlen($input['client_secret']) > 2000)) {
                throw $this->invalid('client_secret');
            }
            $out['client_secret'] = $input['client_secret'];
        }
        if (array_key_exists('certificate', $input)) {
            if ($input['certificate'] !== null && (! is_string($input['certificate']) || mb_strlen($input['certificate']) > 20000)) {
                throw $this->invalid('certificate');
            }
            $out['certificate'] = $input['certificate'];
        }
        foreach (['enforced', 'auto_provision'] as $flag) {
            if (array_key_exists($flag, $input)) {
                if (! is_bool($input[$flag])) {
                    throw $this->invalid($flag);
                }
                $out[$flag] = $input[$flag];
            }
        }
        if (array_key_exists('domains', $input)) {
            if (! is_array($input['domains'])) {
                throw $this->invalid('domains');
            }
            $domains = [];
            foreach ($input['domains'] as $d) {
                $d = is_string($d) ? mb_strtolower(trim($d)) : '';
                if (preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) !== 1) {
                    throw $this->invalid('domains');
                }
                $taken = DB::table('sso_connections')->whereNull('deleted_at')->where('status', '<>', 'inactive')
                    ->when($current !== null, fn ($q) => $q->where('id', '<>', $current?->id))->whereRaw('? = ANY(domains)', [$d])->exists();
                if ($taken) {
                    throw new AyniException('validation_failed', 422, (string) trans('integrations.sso.domain_taken'), [['field' => 'domains', 'rule' => 'unique', 'message' => $d]]);
                }
                $domains[] = $d;
            }
            $out['domains'] = array_values(array_unique($domains));
        }
        foreach (['default_role_id'] as $f) {
            if (array_key_exists($f, $input)) {
                $out[$f] = $this->role($input[$f], $f);
            }
        }
        if (array_key_exists('group_role_map', $input)) {
            if (! is_array($input['group_role_map'])) {
                throw $this->invalid('group_role_map');
            }
            $map = [];
            foreach ($input['group_role_map'] as $group => $roleId) {
                if (! is_string($group) || trim($group) === '') {
                    throw $this->invalid('group_role_map');
                }
                $map[trim($group)] = (string) $this->role($roleId, 'group_role_map');
            }
            $out['group_role_map'] = $map;
        }

        return $out;
    }

    private function role(mixed $id, string $field): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! is_string($id) || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1 || ! DB::table('roles')->where('id', $id)->whereNull('deleted_at')->exists()) {
            throw $this->invalid($field);
        }

        return $id;
    }

    /** @return array<string, mixed> sin el secreto */
    private function snapshot(SsoConnection $c): array
    {
        return ['name' => $c->name, 'protocol' => $c->protocol, 'issuer' => $c->issuer, 'client_id' => $c->client_id, 'domains' => $this->domains($c),
            'enforced' => (bool) $c->enforced, 'auto_provision' => (bool) $c->auto_provision, 'default_role_id' => $c->default_role_id, 'status' => $c->status];
    }

    private function invalid(string $field): AyniException
    {
        $message = (string) trans('integrations.sso.invalid_field', ['field' => $field]);

        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }
}
