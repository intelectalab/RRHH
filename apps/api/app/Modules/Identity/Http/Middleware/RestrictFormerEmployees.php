<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Http\Responses\ProblemDetailsResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * OFF-4 · RN-OFF-02 · El ex colaborador (usuario alumni) no opera como colaborador activo: con su sesión solo
 * responden su perfil, el cierre de sesión y su portal de ex colaborador (boletas y documentos de cese). El resto
 * devuelve 403 former_employee, aunque la ruta no exija un permiso.
 */
final class RestrictFormerEmployees
{
    private const ALLOWED = [
        'GET api/v1/me',
        'POST api/v1/auth/logout',
        'GET api/v1/me/former-employee-documents',
        'GET api/v1/me/former-employee-documents/{id}/file',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $protected = is_object($route) && in_array('auth:ayni', $route->gatherMiddleware(), true);
        if (! $protected) {
            return $next($request);
        }
        $user = $request->user();
        if (! $user instanceof User || $user->status !== User::STATUS_ALUMNI) {
            return $next($request);
        }
        $key = $request->getMethod().' '.$route->uri();
        if (in_array($key, self::ALLOWED, true)) {
            return $next($request);
        }

        return ProblemDetailsResponse::make(403, 'former_employee', (string) trans('identity.former_employee_only'));
    }
}
