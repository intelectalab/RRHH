<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base de los controladores de denuncias y disciplina: sobre de respuesta, usuario, permisos y archivos.
 */
abstract class GrievancesBaseController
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

    /**
     * @param  array{name: string, mime: string, contents: string}  $file
     */
    protected function file(array $file): Response
    {
        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.addslashes($file['name']).'"',
            'Cache-Control' => 'no-store']);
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

    /**
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        /** @var array<string, mixed> $all */
        $all = $request->except(['file', 'files']);

        return $all;
    }

    protected function upload(Request $request, string $key = 'file'): ?UploadedFile
    {
        $f = $request->file($key);

        return $f instanceof UploadedFile ? $f : null;
    }

    /**
     * @return list<UploadedFile>
     */
    protected function uploads(Request $request): array
    {
        $f = $request->file('files');
        if ($f instanceof UploadedFile) {
            return [$f];
        }

        return is_array($f) ? array_values($f) : [];
    }
}
