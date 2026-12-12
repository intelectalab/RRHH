<?php

namespace App\Modules\Partners\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Identity\DelegatedAccounts;
use App\Shared\Security\PartnerContext;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * EST-1 · RN-EST-01 · Trabajo del estudio dentro de una organización cliente: siempre en el contexto de esa
 * organización (TenancyScope::runAs, con su RLS), solo si la delegación al estudio sigue vigente y con la cuenta
 * delegada de la persona del estudio (rol y alcance que dio el cliente). Así la auditoría queda en el cliente,
 * marcada «partner» y con el nombre real de la persona (RN-EST-06). Ninguna consulta mezcla clientes.
 */
final class ClientWorkspace
{
    public function __construct(
        private readonly DelegatedAccounts $accounts,
        private readonly PartnerContext $partners,
    ) {}

    /**
     * Solo lectura de estados y fechas (RN-EST-05): no necesita cuenta delegada, pero sí delegación vigente.
     *
     * @template T
     *
     * @param  callable(\stdClass): T  $fn
     * @return T|null
     */
    public function read(string $clientTenantId, string $firmId, callable $fn): mixed
    {
        return TenancyScope::runAs($clientTenantId, function () use ($firmId, $fn): mixed {
            $grant = $this->grant($firmId);

            return $grant === null ? null : $fn($grant);
        });
    }

    /**
     * @template T
     *
     * @param  array{id: string, name: string, email: string|null}  $firmUser
     * @param  callable(string, \stdClass): T  $fn  recibe el id de la cuenta delegada y la delegación
     * @return T
     */
    public function asDelegate(string $clientTenantId, string $firmId, array $firmUser, callable $fn): mixed
    {
        return TenancyScope::runAs($clientTenantId, function () use ($firmId, $firmUser, $fn): mixed {
            $grant = $this->grant($firmId);
            if ($grant === null) {
                throw new AyniException('partner_access_revoked', 403, (string) trans('partners.access_revoked'));
            }
            $userId = $this->delegate($grant, $firmUser);
            $guard = Auth::guard('ayni');
            $previous = $guard->user();
            $delegate = Auth::createUserProvider('users')?->retrieveById($userId);
            if ($delegate instanceof Authenticatable) {
                $guard->setUser($delegate);
            }
            try {
                return $fn($userId, $grant);
            } finally {
                if ($previous instanceof Authenticatable) {
                    $guard->setUser($previous);
                }
            }
        });
    }

    /**
     * @param  array{id: string, name: string, email: string|null}  $firmUser
     */
    private function delegate(\stdClass $grant, array $firmUser): string
    {
        $row = DB::table('partner_delegated_users')->where('partner_access_grant_id', $grant->id)->where('firm_user_id', $firmUser['id'])->first(['id', 'user_id']);
        $name = (string) trans('partners.delegate_name', ['name' => $firmUser['name'], 'firm' => (string) $grant->firm_name]);
        $userId = $this->accounts->ensure($row?->user_id, $name, $firmUser['email'], (string) $grant->role_id, $grant->legal_entity_id);
        if ($row === null) {
            DB::table('partner_delegated_users')->insert([
                'tenant_id' => TenancyScope::requireTenant(), 'partner_access_grant_id' => $grant->id, 'user_id' => $userId,
                'firm_user_id' => $firmUser['id'], 'firm_user_name' => mb_substr($firmUser['name'], 0, 200), 'firm_user_email' => $firmUser['email'],
            ]);
            $this->partners->forget();
        } else {
            DB::table('partner_delegated_users')->where('id', $row->id)->update([
                'user_id' => $userId, 'firm_user_name' => mb_substr($firmUser['name'], 0, 200), 'firm_user_email' => $firmUser['email'], 'updated_at' => now(),
            ]);
        }

        return $userId;
    }

    private function grant(string $firmId): ?\stdClass
    {
        return DB::table('partner_access_grants')->where('partner_firm_id', $firmId)->whereNull('revoked_at')
            ->orderByDesc('granted_at')->first(['id', 'role_id', 'legal_entity_id', 'firm_name', 'granted_at']);
    }
}
