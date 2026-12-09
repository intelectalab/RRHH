<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Base de los controladores de desempeño: respuesta con sobre, usuario y alcance por empresa de las campañas (una
 * campaña sin empresa es de toda la organización).
 */
abstract class PerformanceController
{
    public function __construct(protected readonly DataScope $scope) {}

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
     * Campaña dentro del alcance por empresa del permiso (404 fuera de él).
     */
    protected function cycleInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $c = DB::table('performance_cycles')->where('id', $id)->whereNull('deleted_at')->first(['legal_entity_id']);
        abort_if($c === null, 404);
        if ($c->legal_entity_id !== null) {
            $allowed = $this->scope->legalEntityIds($this->userId($request), $permission);
            abort_unless($allowed === null || in_array((string) $c->legal_entity_id, $allowed, true), 404);
        }
    }

    protected function str(Request $request, string $key): ?string
    {
        $v = $request->query($key);

        return is_string($v) && $v !== '' ? $v : null;
    }
}
