<?php

namespace App\Shared\Permissions;

use App\Shared\Identity\ApiScopes;
use App\Shared\Identity\ApiTokenContext;
use App\Shared\Security\SupportContext;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Calcula los permisos efectivos de un usuario (SEG-8). Se consulta en cada
 * petición (memoizado solo dentro de ella), de modo que un cambio en un rol se
 * aplica de inmediato.
 */
final class PermissionResolver
{
    /** @var array<string, EffectivePermissions> */
    private array $memo = [];

    public function for(string $userId): EffectivePermissions
    {
        // SAS-8 · RN-SAS-08: en una sesión de soporte sin autorización «full» los permisos sensibles no surten efecto.
        $support = app(SupportContext::class);
        $withoutSensitive = ! $support->allowsSensitive();
        // API-1 · RN-API-01 · RN-API-02: con un token de API, los permisos del dueño se recortan a los alcances del token.
        $token = app(ApiTokenContext::class)->current();
        $scopes = $token !== null && $token['owner_user_id'] === $userId ? $token['scopes'] : null;
        $key = TenancyScope::requireTenant().'|'.$userId.($withoutSensitive ? '|support' : '').($scopes !== null ? '|token:'.$token['id'] : '');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $today = LocalDate::string();

        $rows = DB::table('user_roles as ur')
            ->join('roles as r', function ($join): void {
                $join->on('r.id', '=', 'ur.role_id')->on('r.tenant_id', '=', 'ur.tenant_id');
            })
            ->join('role_permissions as rp', function ($join): void {
                $join->on('rp.role_id', '=', 'r.id')->on('rp.tenant_id', '=', 'r.tenant_id');
            })
            ->join('permissions as p', 'p.code', '=', 'rp.permission_code')
            ->where('ur.user_id', $userId)
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->when($withoutSensitive, fn ($q) => $q->where('p.is_sensitive', false))
            ->get(['rp.permission_code', 'p.kind', DB::raw('COALESCE(ur.scope_override, rp.scope) as scope')]);

        $actions = [];
        $fields = [];
        foreach ($rows as $row) {
            $code = (string) $row->permission_code;
            $scope = (string) $row->scope;
            if ($row->kind === 'field') {
                $fields[$code] = isset($fields[$code]) ? EffectivePermissions::widest($fields[$code], $scope) : $scope;
            } else {
                $actions[$code] = isset($actions[$code]) ? EffectivePermissions::widest($actions[$code], $scope) : $scope;
            }
        }

        $systemRoles = DB::table('user_roles as ur')
            ->join('roles as r', function ($join): void {
                $join->on('r.id', '=', 'ur.role_id')->on('r.tenant_id', '=', 'ur.tenant_id');
            })
            ->where('ur.user_id', $userId)
            ->whereNull('r.deleted_at')
            ->whereNotNull('r.system_role_code')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->pluck('r.system_role_code')
            ->map(fn ($c) => (string) $c)
            ->unique()->values()->all();

        if ($scopes !== null) {
            $actions = array_filter($actions, fn (string $code): bool => ApiScopes::allows($scopes, $code), ARRAY_FILTER_USE_KEY);
            $fields = array_filter($fields, fn (string $code): bool => ApiScopes::allows($scopes, $code), ARRAY_FILTER_USE_KEY);
            // Un token no hereda los atajos de los roles de sistema (administrador de la organización): solo sus alcances.
            $systemRoles = [];
        }

        ksort($actions);
        ksort($fields);

        return $this->memo[$key] = new EffectivePermissions($actions, $fields, $systemRoles);
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
