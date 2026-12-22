<?php

namespace App\Modules\Onboarding\Application;

use App\Shared\Labor\NewHires;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * RN-ONB-03 · El responsable de una tarea de plantilla es un rol o una relación (el propio colaborador, su jefe,
 * RRHH, TI, el compañero guía o una persona fija) y se resuelve a una persona al crear la tarea. Si nadie lo cubre
 * todavía (el colaborador aún no tiene cuenta), la tarea queda sin usuario y se ve por la relación.
 */
final class AssigneeResolver
{
    public const KINDS = ['new_hire', 'manager', 'hr', 'it', 'buddy', 'role', 'user'];

    public function __construct(private readonly NewHires $hires) {}

    /**
     * @param  array<string, mixed>|null  $config
     * @param  array{employment_id?: string|null, manager_employment_id?: string|null, buddy_employment_id?: string|null}  $context
     */
    public function resolve(string $kind, ?string $roleId, ?array $config, array $context): ?string
    {
        return match ($kind) {
            'new_hire' => $this->ofEmployment($context['employment_id'] ?? null),
            'manager' => $this->ofEmployment($context['manager_employment_id'] ?? null),
            'buddy' => $this->ofEmployment($context['buddy_employment_id'] ?? null),
            'hr' => $this->firstWithSystemRole(['rrhh', 'admin_empresa']),
            'it', 'role' => $roleId === null ? null : $this->firstWithRole($roleId),
            'user' => $this->activeUser(is_string($config['user_id'] ?? null) ? $config['user_id'] : null),
            default => null,
        };
    }

    private function ofEmployment(?string $employmentId): ?string
    {
        return $employmentId === null ? null : $this->hires->userOfEmployment($employmentId);
    }

    /** @param list<string> $codes en orden de preferencia */
    private function firstWithSystemRole(array $codes): ?string
    {
        foreach ($codes as $code) {
            $roleIds = DB::table('roles')->where('system_role_code', $code)->whereNull('deleted_at')->pluck('id')->all();
            foreach ($roleIds as $roleId) {
                $user = $this->firstWithRole((string) $roleId);
                if ($user !== null) {
                    return $user;
                }
            }
        }

        return null;
    }

    private function firstWithRole(string $roleId): ?string
    {
        $today = LocalDate::string();
        $id = DB::table('user_roles as ur')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('ur.role_id', $roleId)->where('u.status', 'active')->whereNull('u.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->orderBy('u.created_at')->value('u.id');

        return is_string($id) ? $id : null;
    }

    private function activeUser(?string $userId): ?string
    {
        if ($userId === null || preg_match('/^[0-9a-f-]{36}$/i', $userId) !== 1) {
            return null;
        }

        return DB::table('users')->where('id', $userId)->where('status', 'active')->whereNull('deleted_at')->exists() ? $userId : null;
    }
}
