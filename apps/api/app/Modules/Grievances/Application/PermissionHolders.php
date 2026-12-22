<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Usuarios activos de la organización que tienen un permiso por alguno de sus roles vigentes.
 */
final class PermissionHolders
{
    /**
     * @return list<string>
     */
    public static function of(string $permission): array
    {
        /** @var list<string> */
        return array_values(DB::table('users as u')
            ->join('user_roles as ur', 'ur.user_id', '=', 'u.id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->where('rp.permission_code', $permission)
            ->whereNull('u.deleted_at')->whereIn('u.status', ['active', 'invited'])
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', LocalDate::string()))
            ->distinct()->pluck('u.id')->map(fn ($id) => (string) $id)->all());
    }

    public static function has(string $userId, string $permission): bool
    {
        return in_array($userId, self::of($permission), true);
    }
}
