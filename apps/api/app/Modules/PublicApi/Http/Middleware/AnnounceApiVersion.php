<?php

namespace App\Modules\PublicApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API-3 · RN-API-06 · Toda respuesta de la API declara su versión (X-Api-Version). Si la versión está anunciada para
 * retiro, agrega Deprecation y Sunset (RFC 8594) con el enlace al registro de cambios del portal.
 */
final class AnnounceApiVersion
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (preg_match('#^api/(v\d+)/#', $request->path().'/', $m) !== 1) {
            return $response;
        }
        $version = $m[1];
        $response->headers->set('X-Api-Version', $version);
        $def = config("public_api.versions.{$version}");
        if (is_array($def) && ($def['deprecated_on'] ?? null) !== null) {
            $response->headers->set('Deprecation', '@'.strtotime((string) $def['deprecated_on'].' 00:00:00 UTC'));
            if (($def['sunset_on'] ?? null) !== null) {
                $response->headers->set('Sunset', gmdate('D, d M Y H:i:s', (int) strtotime((string) $def['sunset_on'].' 00:00:00 UTC')).' GMT');
            }
            $response->headers->set('Link', '</api/v1/public/developer/changelog>; rel="deprecation"', false);
        }

        return $response;
    }
}
