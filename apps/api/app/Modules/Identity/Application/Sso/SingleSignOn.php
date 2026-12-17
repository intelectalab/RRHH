<?php

namespace App\Modules\Identity\Application\Sso;

use App\Modules\Identity\Infrastructure\Models\SsoConnection;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\UserIdentity;
use App\Shared\Audit\AuditLogger;
use App\Shared\Cache\TenantCache;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Security\BlindIndex;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * INT-5 · Ingreso por SSO.
 *
 * - Descubrir: por el dominio del correo se sabe si hay SSO (y si es obligatorio) y se arma la URL del proveedor con
 *   un state de un solo uso ligado a la organización y a la conexión.
 * - Volver del proveedor: el adaptador valida la respuesta; el usuario se busca por su identidad SSO o por su correo.
 *   Sin usuario, con aprovisionamiento se crea activo con el rol de su grupo o el rol por defecto (RN-INT-08); sin
 *   aprovisionamiento, 422 sso_user_not_found. Un usuario suspendido no entra.
 */
final class SingleSignOn
{
    private const STATE_MINUTES = 10;

    public function __construct(
        private readonly SsoConnections $connections,
        private readonly IntegrationManager $integrations,
        private readonly AuditLogger $audit,
        private readonly TenantCache $cache,
    ) {}

    /** @return array{sso: bool, enforced: bool, connection_id: string|null, protocol: string|null, authorization_url: string|null, state: string|null} */
    public function discover(string $email, string $redirectUri): array
    {
        $c = $this->forEmail($email);
        if ($c === null) {
            return ['sso' => false, 'enforced' => false, 'connection_id' => null, 'protocol' => null, 'authorization_url' => null, 'state' => null];
        }
        $state = Str::random(40);
        $this->cache->put($this->stateKey($state), ['tenant' => TenancyScope::requireTenant(), 'connection' => (string) $c->id], now()->addMinutes(self::STATE_MINUTES));

        return ['sso' => true, 'enforced' => (bool) $c->enforced, 'connection_id' => (string) $c->id, 'protocol' => $c->protocol,
            'authorization_url' => $this->integrations->sso($c->protocol)->authorizationUrl($this->connections->connectionData($c), $state, $redirectUri), 'state' => $state];
    }

    /** @param  array<string, mixed>  $response */
    public function callback(string $connectionId, array $response, string $redirectUri): User
    {
        // Una conexión de otra organización no existe aquí (404); una inactiva no admite ingresos.
        $c = SsoConnection::query()->whereKey($connectionId)->first();
        abort_unless($c instanceof SsoConnection, 404);
        $state = is_string($response['state'] ?? null) ? $response['state'] : '';
        $saved = $state === '' ? null : $this->cache->get($this->stateKey($state));
        if ($state !== '') {
            $this->cache->forget($this->stateKey($state));
        }
        if ($c->status !== 'active' || ! is_array($saved) || ($saved['tenant'] ?? null) !== TenancyScope::requireTenant() || ($saved['connection'] ?? null) !== $connectionId) {
            throw $this->rejected('sso_invalid_response', (string) trans('integrations.sso.invalid_state'));
        }
        try {
            $identity = $this->integrations->sso($c->protocol)->identify($this->connections->connectionData($c), $response, $redirectUri);
        } catch (Throwable) {
            throw $this->rejected('sso_invalid_response', (string) trans('integrations.sso.invalid_response'));
        }
        $email = mb_strtolower(trim($identity['email']));
        if (! in_array(substr((string) strrchr($email, '@'), 1), $this->connections->domains($c), true)) {
            throw $this->rejected('sso_invalid_response', (string) trans('integrations.sso.domain_mismatch'));
        }
        $key = strtolower((string) $c->id).':'.$identity['subject'];

        $user = $this->userBy('sso', $key) ?? $this->userBy('email', $email);
        if ($user === null) {
            if (! $c->auto_provision) {
                throw $this->rejected('sso_user_not_found', (string) trans('integrations.sso.user_not_found'));
            }
            $user = $this->provision($c, $identity, $email, $key);
        } elseif (! UserIdentity::query()->where('user_id', $user->id)->where('kind', 'sso')->where('identifier_hash', BlindIndex::for('sso', $key))->exists()) {
            $user->identities()->create(UserIdentity::attributesFor('sso', $key) + ['verified_at' => now()]);
        }
        if ($user->status === User::STATUS_INVITED) {
            $user->forceFill(['status' => User::STATUS_ACTIVE])->save();
        }
        if (! $user->canSignIn()) {
            throw $this->rejected('sso_user_disabled', (string) trans('integrations.sso.user_disabled'));
        }
        $user->forceFill(['last_login_at' => now()])->save();
        DB::table('login_attempts')->insert(['tenant_id' => TenancyScope::requireTenant(), 'identifier_hash' => BlindIndex::for('sso', $key), 'user_id' => $user->id,
            'succeeded' => true, 'failure_reason' => null, 'ip' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 500), 'occurred_at' => now()]);

        return $user;
    }

    /** Conexión activa que cubre el dominio del correo. */
    public function forEmail(string $email): ?SsoConnection
    {
        $domain = mb_strtolower(substr((string) strrchr(trim($email), '@'), 1));
        if ($domain === '') {
            return null;
        }
        $c = SsoConnection::query()->where('status', 'active')->whereRaw('? = ANY(domains)', [$domain])->first();

        return $c instanceof SsoConnection ? $c : null;
    }

    /** @param  array{subject: string, email: string, name: string|null, groups: list<string>}  $identity */
    private function provision(SsoConnection $c, array $identity, string $email, string $key): User
    {
        $map = $this->connections->groupMap($c);
        $roles = [];
        foreach ($identity['groups'] as $g) {
            if (isset($map[$g])) {
                $roles[] = $map[$g];
            }
        }
        if ($roles === [] && $c->default_role_id !== null) {
            $roles[] = $c->default_role_id;
        }
        if ($roles === []) {
            throw $this->rejected('sso_user_not_found', (string) trans('integrations.sso.no_role'));
        }

        return DB::transaction(function () use ($identity, $email, $key, $roles, $c): User {
            $user = User::create(['display_name' => $identity['name'] ?? $email, 'status' => User::STATUS_ACTIVE, 'locale' => null]);
            $user->identities()->create(UserIdentity::attributesFor('email', $email) + ['is_primary' => true, 'verified_at' => now()]);
            $user->identities()->create(UserIdentity::attributesFor('sso', $key) + ['verified_at' => now()]);
            foreach (array_values(array_unique($roles)) as $roleId) {
                $user->roleAssignments()->create(['role_id' => $roleId]);
            }
            $this->audit->record('user.provisioned_by_sso', 'user', (string) $user->id, null, ['connection_id' => (string) $c->id, 'role_ids' => array_values(array_unique($roles))]);

            return $user;
        });
    }

    private function userBy(string $kind, string $identifier): ?User
    {
        $identity = UserIdentity::query()->with('user')->where('kind', $kind)->where('identifier_hash', BlindIndex::for($kind, $identifier))->first();
        $user = $identity?->user;

        return $user instanceof User ? $user : null;
    }

    private function stateKey(string $state): string
    {
        return 'sso-state:'.hash('sha256', $state);
    }

    private function rejected(string $code, string $message): AyniException
    {
        return new AyniException($code, 422, $message, [['field' => 'sso', 'rule' => $code, 'message' => $message]]);
    }
}
