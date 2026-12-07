<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Domain\UserAccountStateMachine;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Audit\AuditLogger;
use App\Shared\Identity\FormerEmployeeAccess;
use App\Shared\Permissions\PermissionResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * OFF-4 · RN-OFF-02 · Paso a ex colaborador al hacerse efectivo el cese (ME-02 pasar_a_ex_colaborador).
 *
 * Los roles no se borran: su asignación se cierra con vigencia el día anterior (regla 2), así la historia de quién
 * tuvo qué rol queda. Sesiones, dispositivos y tokens personales se revocan. Una cuenta invitada que nunca se usó se
 * desactiva. Todo queda en la auditoría.
 */
final class FormerEmployeeAccessService implements FormerEmployeeAccess
{
    public function __construct(
        private readonly UserAccountStateMachine $machine,
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
        private readonly PermissionResolver $permissions,
    ) {}

    public function revoke(string $personId, string $accessUntil, ?string $reason): array
    {
        $user = User::query()->where('person_id', $personId)->first();
        if ($user === null) {
            return ['user_id' => null, 'outcome' => 'no_user'];
        }
        $others = DB::table('employments')->where('person_id', $personId)->whereNull('deleted_at')
            ->whereIn('status', ['pending', 'active', 'suspended', 'terminating'])->exists();
        if ($others) {
            return ['user_id' => (string) $user->id, 'outcome' => 'kept_other_employment'];
        }
        if (in_array($user->status, [User::STATUS_ALUMNI, User::STATUS_DISABLED], true)) {
            return ['user_id' => (string) $user->id, 'outcome' => 'already_revoked'];
        }

        DB::transaction(function () use ($user, $accessUntil, $reason): void {
            $before = ['status' => $user->status, 'alumni_access_until' => null, 'roles' => $this->roleCodes((string) $user->id)];
            $action = $user->status === 'invited' ? UserAccountStateMachine::DEACTIVATE : UserAccountStateMachine::TO_ALUMNI;
            $next = $this->machine->getNextState((string) $user->status, $action);
            $user->forceFill(['status' => $next, 'alumni_access_until' => $next === User::STATUS_ALUMNI ? $accessUntil : null])->save();
            $yesterday = CarbonImmutable::now()->subDay()->toDateString();
            $open = DB::table('user_roles')->where('user_id', $user->id)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $yesterday));
            (clone $open)->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $yesterday))->update(['valid_to' => $yesterday]);
            // Una asignación que aún no había empezado nunca rigió: se quita.
            (clone $open)->where('valid_from', '>', $yesterday)->delete();
            $this->sessions->revokeAllFor($user);
            DB::table('push_devices')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('api_tokens')->where('owner_user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->audit->record('user.to_alumni', 'user', (string) $user->id, $before,
                ['status' => $next, 'alumni_access_until' => $next === User::STATUS_ALUMNI ? $accessUntil : null, 'roles' => []], $reason);
        });
        $this->permissions->forget();

        return ['user_id' => (string) $user->id, 'outcome' => 'revoked'];
    }

    public function accessUntil(string $userId): ?string
    {
        $row = DB::table('users')->where('id', $userId)->first(['status', 'alumni_access_until']);
        if ($row === null || $row->status !== User::STATUS_ALUMNI || $row->alumni_access_until === null) {
            return null;
        }

        return substr((string) $row->alumni_access_until, 0, 10);
    }

    /**
     * @return list<string>
     */
    private function roleCodes(string $userId): array
    {
        return array_values(DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $userId)
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', now()->toDateString()))
            ->orderBy('r.code')->pluck('r.code')->map(fn ($c): string => (string) $c)->all());
    }
}
