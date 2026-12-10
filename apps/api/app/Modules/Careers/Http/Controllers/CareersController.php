<?php

namespace App\Modules\Careers\Http\Controllers;

use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Base de los controladores de carrera y sucesión: sobre de respuesta, usuario, filtros y campos sensibles (regla 6).
 */
abstract class CareersController
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    protected function many(array $rows): JsonResponse
    {
        return response()->json(['data' => array_values($rows), 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    protected function userId(Request $request): string
    {
        $u = $request->user();
        abort_if($u === null, 401);

        return (string) $u->getAuthIdentifier();
    }

    protected function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }

    /**
     * filter[...] y q de la consulta (solo textos).
     *
     * @return array<string, string>
     */
    protected function filters(Request $request): array
    {
        $out = [];
        $f = $request->query('filter');
        if (is_array($f)) {
            foreach ($f as $k => $v) {
                if (is_string($v) && $v !== '') {
                    $out[(string) $k] = $v;
                }
            }
        }
        $q = $request->query('q');
        if (is_string($q) && $q !== '') {
            $out['q'] = $q;
        }

        return $out;
    }

    protected function str(Request $request, string $key): ?string
    {
        $v = $request->input($key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function sensitive(string $schema, array $row, Request $request): array
    {
        return app(SensitiveFields::class)->present($schema, $row, $this->permissions($request));
    }
}
