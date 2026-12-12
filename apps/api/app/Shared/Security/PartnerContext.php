<?php

namespace App\Shared\Security;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * EST-2 · RN-EST-06 · Reconoce las cuentas con las que actúa una persona de un estudio contable dentro de la
 * organización activa, para que su auditoría quede marcada «partner» con el nombre real de esa persona.
 */
final class PartnerContext
{
    /** @var array<string, array{firm_user_id: string, firm_user_name: string, firm_name: string}|false> */
    private array $memo = [];

    /**
     * @return array{firm_user_id: string, firm_user_name: string, firm_name: string}|null
     */
    public function delegate(string $userId): ?array
    {
        $tenant = TenancyScope::current();
        if ($tenant === null) {
            return null;
        }
        $key = $tenant.':'.$userId;
        if (! array_key_exists($key, $this->memo)) {
            $row = DB::table('partner_delegated_users as d')->join('partner_access_grants as g', 'g.id', '=', 'd.partner_access_grant_id')
                ->where('d.user_id', $userId)->orderByDesc('d.updated_at')
                ->first(['d.firm_user_id', 'd.firm_user_name', 'g.firm_name']);
            $this->memo[$key] = $row === null ? false : [
                'firm_user_id' => (string) $row->firm_user_id, 'firm_user_name' => (string) $row->firm_user_name, 'firm_name' => (string) $row->firm_name,
            ];
        }

        return $this->memo[$key] === false ? null : $this->memo[$key];
    }

    public function isDelegate(string $userId): bool
    {
        return $this->delegate($userId) !== null;
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
