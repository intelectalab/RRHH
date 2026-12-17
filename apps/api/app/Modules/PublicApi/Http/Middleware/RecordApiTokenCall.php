<?php

namespace App\Modules\PublicApi\Http\Middleware;

use App\Shared\Identity\ApiTokenContext;
use App\Shared\Tenancy\TenancyScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * API-3 · Registro de llamadas de los tokens de API (api_request_logs): método, ruta de Laravel (sin ids), estado,
 * latencia e IP. Es la medición por token y la pantalla «Registro de llamadas»; no es el log técnico ni guarda
 * cuerpos. Una falla al registrar nunca rompe la respuesta.
 */
final class RecordApiTokenCall
{
    public function __construct(private readonly ApiTokenContext $tokens) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        // Va primero en el grupo «api»: ningún token de una petición anterior sobrevive (el guard lo vuelve a fijar).
        $this->tokens->clear();
        $response = $next($request);

        $token = $this->tokens->id();
        if ($token !== null && TenancyScope::current() !== null) {
            try {
                $route = $request->route();
                $requestId = (string) $request->header('X-Request-Id', '');
                DB::table('api_request_logs')->insert([
                    'tenant_id' => TenancyScope::current(),
                    'api_token_id' => $token,
                    'method' => $request->getMethod(),
                    'path' => '/'.ltrim(is_object($route) ? $route->uri() : $request->path(), '/'),
                    'status_code' => $response->getStatusCode(),
                    'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
                    'ip' => $request->ip(),
                    'occurred_at' => now(),
                    'request_id' => preg_match('/^[0-9a-f-]{36}$/i', $requestId) === 1 ? $requestId : null,
                ]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }
}
