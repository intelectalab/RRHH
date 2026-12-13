<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Application\Sso\SsoConnections;
use App\Modules\Identity\Infrastructure\Models\SsoConnection;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** INT-5 · Conexiones SSO de la organización. */
final class SsoConnectionController
{
    public function __construct(private readonly SsoConnections $connections) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->connections->list($this->perms($request));

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($request, $this->connections->create($request->all()), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->find($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $version = trim((string) $request->header('If-Match', ''), ' "W/');

        return $this->one($request, $this->connections->update($this->connections->find($id), $request->all(), $version === '' ? null : (int) $version));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->transition($this->connections->find($id), 'activate'));
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->transition($this->connections->find($id), 'deactivate'));
    }

    public function syncDirectory(Request $request, string $id): JsonResponse
    {
        $r = $this->connections->syncDirectory($this->connections->find($id));

        return response()->json(['data' => $this->connections->present($r['connection'], $this->perms($request)), 'meta' => ['checked' => $r['checked'], 'deactivated' => $r['deactivated']]]);
    }

    private function one(Request $request, SsoConnection $c, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->connections->present($c, $this->perms($request))], $status)->header('ETag', '"'.(int) $c->lock_version.'"');
    }

    private function perms(Request $request): ?EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : null;
    }
}
