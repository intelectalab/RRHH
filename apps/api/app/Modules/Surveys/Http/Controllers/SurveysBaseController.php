<?php

namespace App\Modules\Surveys\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Base de los controladores de clima y encuestas: sobre de respuesta, usuario y filtros de consulta.
 */
abstract class SurveysBaseController
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<int|string, mixed>  $rows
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

    /**
     * Parámetros de consulta de texto: los directos (legal_entity_id, site_id, org_unit_id, by, kind…), filter[...] y q.
     *
     * @return array<string, string>
     */
    protected function filters(Request $request): array
    {
        $out = [];
        foreach ($request->query() as $k => $v) {
            if (is_string($v) && $v !== '') {
                $out[(string) $k] = $v;
            }
        }
        $f = $request->query('filter');
        if (is_array($f)) {
            foreach ($f as $k => $v) {
                if (is_string($v) && $v !== '') {
                    $out[(string) $k] = $v;
                }
            }
        }

        return $out;
    }

    protected function str(Request $request, string $key): ?string
    {
        $v = $request->input($key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        /** @var array<string, mixed> $all */
        $all = $request->all();

        return $all;
    }
}
