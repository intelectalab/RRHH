<?php

namespace App\Modules\Identity\Application\Partners;

use App\Modules\Identity\Application\SessionManager;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Identity\DelegatedAccounts;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * EST-1/EST-2 · Cuentas de las personas de un estudio contable dentro de la organización cliente: sin clave ni
 * identificadores de ingreso (solo entran con el enlace de un solo uso), con el rol delegado y, si corresponde, solo
 * sobre la empresa delegada. Revocar las desactiva y cierra sus sesiones (RN-EST-02).
 */
final class DelegatedAccountsService implements DelegatedAccounts
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly PermissionResolver $permissions,
    ) {}

    public function ensure(?string $userId, string $displayName, ?string $email, string $roleId, ?string $legalEntityId): string
    {
        $user = $userId === null ? null : User::query()->withTrashed()->find($userId);
        if ($user === null) {
            $user = User::query()->create([
                'display_name' => mb_substr($displayName, 0, 200), 'email' => $email === null ? null : mb_strtolower($email),
                'status' => User::STATUS_ACTIVE, 'locale' => null,
            ]);
        } else {
            if ($user->trashed()) {
                $user->restore();
            }
            $user->forceFill(['display_name' => mb_substr($displayName, 0, 200), 'status' => User::STATUS_ACTIVE])->save();
        }
        // El rol y el alcance son exactamente los de la delegación: se reemplazan los anteriores.
        $user->roleAssignments()->where('role_id', '!=', $roleId)->get()->each(function ($ur): void {
            DB::table('user_role_scopes')->where('user_role_id', $ur->id)->delete();
            $ur->delete();
        });
        $assignment = $user->roleAssignments()->firstOrCreate(['role_id' => $roleId], ['valid_from' => LocalDate::string()]);
        DB::table('user_role_scopes')->where('user_role_id', $assignment->id)->delete();
        $assignment->forceFill(['scope_override' => $legalEntityId === null ? null : 'legal_entity'])->save();
        if ($legalEntityId !== null) {
            DB::table('user_role_scopes')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_role_id' => $assignment->id, 'legal_entity_id' => $legalEntityId]);
        }
        $this->permissions->forget();

        return (string) $user->id;
    }

    public function disable(string $userId): void
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return;
        }
        $user->forceFill(['status' => User::STATUS_DISABLED])->save();
        $this->sessions->revokeAllFor($user);
        $this->permissions->forget();
    }

    public function canSignIn(string $userId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $user->canSignIn();
    }

    public function ensureRole(string $code, string $name, string $description, array $permissionCodes): string
    {
        $role = Role::query()->withTrashed()->where('code', $code)->first();
        if ($role !== null) {
            if ($role->trashed()) {
                $role->restore();
            }

            return (string) $role->id;
        }
        $role = Role::query()->create(['code' => $code, 'name' => $name, 'description' => $description, 'is_system' => false]);
        $valid = DB::table('permissions')->whereIn('code', $permissionCodes)->pluck('code')->all();
        foreach ($valid as $permission) {
            DB::table('role_permissions')->insert(['tenant_id' => TenancyScope::requireTenant(), 'role_id' => $role->id,
                'permission_code' => $permission, 'scope' => 'organization']);
        }
        $this->permissions->forget();

        return (string) $role->id;
    }
}
