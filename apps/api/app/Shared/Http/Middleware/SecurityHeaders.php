<?php

namespace App\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA-12 · Cabeceras de seguridad en toda respuesta de la API, sin depender del proxy de delante:
 *  - la API solo entrega JSON y archivos: el JSON no se incrusta ni ejecuta (CSP restrictiva, sin marcos) y los archivos
 *    solo se muestran en marcos de la misma aplicación;
 *  - las respuestas con sesión no se guardan en cachés intermedias ni del navegador (datos personales);
 *  - HSTS solo cuando la petición llegó por HTTPS (en local no se fuerza).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        // JSON: nada que mostrar en un marco ni que ejecutar. Archivos (PDF, imágenes): solo se muestran dentro de la
        // propia aplicación (visor de documentos y cursos), nunca incrustados en otro sitio.
        $json = str_contains((string) $headers->get('Content-Type'), 'json');
        $headers->set('X-Frame-Options', $json ? 'DENY' : 'SAMEORIGIN');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-site');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $json
                ? "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"
                : "frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        }
        $headers->remove('X-Powered-By');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age='.(int) config('security.hsts_max_age').'; includeSubDomains');
        }

        // Respuestas con sesión o con datos de una persona: nunca en caché compartida.
        if ($request->user() !== null || $request->cookies->count() > 0) {
            if (! $headers->hasCacheControlDirective('public')) {
                $headers->set('Cache-Control', 'no-store, private');
                $headers->set('Pragma', 'no-cache');
            }
        }

        return $response;
    }
}
