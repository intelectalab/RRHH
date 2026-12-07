<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Application\Mfa\MfaService;
use App\Modules\Identity\Application\RoleScopes;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\UserSession;
use App\Shared\Features\FeatureFlags;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\SupportContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /me · Usuario actual, organización, roles, permisos efectivos, alcance y módulos.
 * El cliente construye menús y botones con esto; el servidor valida igual cada acción.
 */
final class MeController
{
    /**
     * @return array{agent_name: string, expires_at: string, allow_sensitive: bool}|null
     */
    private function supportSession(): ?array
    {
        $current = app(SupportContext::class)->current();

        return $current === null ? null : ['agent_name' => $current['agent_name'], 'expires_at' => $current['expires_at'], 'allow_sensitive' => $current['allow_sensitive']];
    }

    public function __invoke(Request $request, PermissionResolver $resolver, ModuleGate $modules, MfaService $mfa, FeatureFlags $features): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $session = $request->attributes->get('gestia_session');
        $mfaStep = $mfa->sessionStatus($user, $session instanceof UserSession ? $session : null);
        $tenant = DB::table('current_tenant')->first(['id', 'slug', 'name', 'default_locale', 'timezone', 'default_currency']);
        // SEG-3: con el segundo paso pendiente no se entregan roles, permisos ni módulos.
        $pending = $mfaStep !== 'ok';
        $effective = $resolver->for($user->id);

        $roles = $pending ? collect() : Role::query()
            ->whereIn('id', $user->roleAssignments()->pluck('role_id'))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_system']);

        return response()->json(['data' => [
            'user' => [
                'id' => $user->id,
                'display_name' => $user->display_name,
                'locale' => $user->locale ?? $tenant?->default_locale,
                // CFG-6: preferencia propia (null = sigue el idioma de la organización).
                'locale_preference' => $user->locale,
                'tenant_locale' => $tenant?->default_locale,
                'timezone' => $user->timezone ?? $tenant?->timezone,
                'must_change_password' => $user->must_change_password,
                'mfa_step' => $mfaStep,
                // OFF-4 · Ex colaborador: solo su portal de boletas y documentos de cese hasta esta fecha.
                'former_employee_until' => $user->status === User::STATUS_ALUMNI ? $user->alumni_access_until?->toDateString() : null,
            ],
            'tenant' => $tenant === null ? null : [
                'id' => $tenant->id,
                'slug' => $tenant->slug,
                'name' => $tenant->name,
                'currency' => $tenant->default_currency,
            ],
            'roles' => $roles->map(fn (Role $r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'system' => $r->is_system])->all(),
            'permissions' => $pending ? [] : array_keys($effective->actions),
            'field_permissions' => $pending ? [] : array_keys($effective->fields),
            'scopes' => $pending ? [] : array_map(fn (string $s) => RoleScopes::toApi($s), $effective->actions + $effective->fields),
            'modules' => $pending ? [] : $modules->activeModules(),
            // SAS-5 · RN-SAS-06: módulos retirados que siguen visibles en solo lectura durante la transición.
            'modules_read_only' => $pending ? [] : $modules->readOnlyModules(),
            // SAS-7: banderas activas para la organización, con la misma evaluación que la API.
            'features' => $pending ? [] : $features->enabledCodes(),
            // SAS-8 · Sesión abierta por el soporte de GestiaHR: la interfaz muestra la cabecera «sesión de soporte».
            'support_session' => $this->supportSession(),
        ]]);
    }
}
