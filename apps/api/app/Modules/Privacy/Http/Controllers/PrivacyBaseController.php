<?php

namespace App\Modules\Privacy\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Respuestas y filtros comunes del módulo de privacidad.
 */
abstract class PrivacyBaseController
{
    /** @param  array<string, mixed>  $data */
    protected function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** @param  array<int, mixed>  $rows */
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

    /** @return array<string, string> */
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
        foreach ($request->query() as $k => $v) {
            if (is_string($v) && $v !== '' && ! isset($out[(string) $k]) && ! in_array($k, ['page', 'per_page', 'cursor', 'sort', 'q', 'fields'], true)) {
                $out[(string) $k] = $v;
            }
        }

        return $out;
    }

    protected function reason(Request $request): ?string
    {
        $r = $request->input('reason');

        return is_string($r) && trim($r) !== '' ? trim($r) : null;
    }
}
