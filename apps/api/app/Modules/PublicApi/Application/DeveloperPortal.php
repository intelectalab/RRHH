<?php

namespace App\Modules\PublicApi\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Identity\ApiTokenContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Parser;

/**
 * API-2 · Portal de desarrolladores, público y sin cuenta.
 *
 *  - La referencia se genera desde el contrato (kit/api/openapi.yaml): el archivo se publica tal cual y además se
 *    ofrece un índice navegable por grupo (sin la consola SaaS, que no es parte de la API pública).
 *  - Registro de cambios y política de versiones (API-3, RN-API-06) desde config/public_api.php.
 *  - Entorno de pruebas: una organización de demostración (is_demo) con datos ficticios; un token creado allí solo
 *    ve datos de demostración, nunca datos reales.
 */
final class DeveloperPortal
{
    /** Rutas donde puede estar el contrato (contenedor, repositorio). */
    private const SPEC_PATHS = ['/kit/api/openapi.yaml', '/var/www/kit/api/openapi.yaml'];

    public function specPath(): string
    {
        foreach ([...self::SPEC_PATHS, base_path('../../kit/api/openapi.yaml'), base_path('../kit/api/openapi.yaml'), base_path('kit/api/openapi.yaml')] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    /**
     * Índice de la referencia: operaciones por grupo con su resumen y su permiso (en caché mientras no cambie el contrato).
     *
     * @return array<string, mixed>
     */
    public function reference(): array
    {
        $path = $this->specPath();
        // Se guarda como archivo junto a la caché del framework (es del producto, no de una organización): se rehace
        // cuando cambia el contrato.
        $file = storage_path('framework/cache/data/public_api_reference_'.md5($path.'|'.filemtime($path).'|'.filesize($path)).'.json');
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $reference = (function () use ($path): array {
            /** @var array<string, mixed> $spec */
            $spec = (new Parser(500, 50_000))->parse((string) file_get_contents($path));
            $groups = [];
            $count = 0;
            foreach ((array) ($spec['paths'] ?? []) as $route => $item) {
                if (! is_string($route) || str_starts_with($route, '/platform/') || ! is_array($item)) {
                    continue;
                }
                foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                    $op = $item[$method] ?? null;
                    if (! is_array($op)) {
                        continue;
                    }
                    $tag = (string) (($op['tags'] ?? ['API'])[0] ?? 'API');
                    $groups[$tag][] = ['method' => strtoupper($method), 'path' => $route, 'summary' => (string) ($op['summary'] ?? ''),
                        'permission' => (string) ($op['x-permission'] ?? ''), 'operation_id' => (string) ($op['operationId'] ?? '')];
                    $count++;
                }
            }
            ksort($groups);
            $out = [];
            foreach ($groups as $tag => $ops) {
                $out[] = ['tag' => $tag, 'operations' => $ops];
            }

            return ['title' => (string) ($spec['info']['title'] ?? 'GestiaHR API'), 'version' => (string) ($spec['info']['version'] ?? ''),
                'base_path' => '/api/v1', 'operations' => $count, 'groups' => $out,
                'authentication' => ['scheme' => 'bearer', 'header' => 'Authorization: Bearer ghr_…', 'token_prefix' => ApiTokenContext::TOKEN_PREFIX]];
        })();
        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @file_put_contents($file, json_encode($reference, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

        return $reference;
    }

    /**
     * @return array<string, mixed>
     */
    public function changelog(): array
    {
        $versions = [];
        foreach ((array) config('public_api.versions', []) as $version => $v) {
            $versions[] = ['version' => (string) $version, 'status' => (string) $v['status'], 'released_on' => $v['released_on'], 'deprecated_on' => $v['deprecated_on'], 'sunset_on' => $v['sunset_on']];
        }
        $entries = array_map(fn (array $e): array => ['date' => $e['date'], 'version' => $e['version'], 'kind' => $e['kind'],
            'title' => (string) trans("public_api.changelog.{$e['key']}.title"), 'description' => (string) trans("public_api.changelog.{$e['key']}.description")],
            (array) config('public_api.changelog', []));

        return ['versions' => $versions, 'entries' => array_values($entries),
            'policy' => ['deprecation_notice_days' => (int) config('public_api.deprecation_notice_days', 180), 'text' => (string) trans('public_api.versioning_policy',
                ['days' => (int) config('public_api.deprecation_notice_days', 180)])]];
    }

    /**
     * @return array<string, mixed>
     */
    public function sandbox(): array
    {
        // current_tenant: la organización del host (vacía sin organización).
        $isDemo = (bool) DB::table('current_tenant')->value('is_demo');

        return ['sandbox_url' => config('public_api.sandbox_url'), 'current_host_is_sandbox' => $isDemo,
            'description' => (string) trans('public_api.sandbox_description')];
    }
}
