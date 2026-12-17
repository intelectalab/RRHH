<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Modules\Integrations\Application\Catalog;
use App\Modules\Integrations\Application\Connections;
use App\Modules\Integrations\Application\Synchronizer;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Shared\Permissions\EffectivePermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * INT-1 · INT-4 · Catálogo de conectores, integraciones instaladas, sus acciones, ejecuciones, salud y relojes.
 */
final class IntegrationController
{
    public function __construct(private readonly Connections $connections, private readonly Catalog $catalog, private readonly Synchronizer $sync) {}

    public function catalog(Request $request): JsonResponse
    {
        $rows = $this->catalog->list(is_string($request->query('category')) ? $request->query('category') : null);

        return $this->many($rows);
    }

    public function index(Request $request): JsonResponse
    {
        $filter = $request->query('filter');
        $category = is_array($filter) && is_string($filter['category'] ?? null) ? $filter['category'] : null;

        return $this->many($this->connections->list($this->perms($request), $category, is_string($request->query('q')) ? $request->query('q') : null));
    }

    public function store(Request $request): JsonResponse
    {
        $i = $this->connections->create($request->all(), $this->userId($request));

        return $this->one($request, $i, 201);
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

    public function test(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->test($this->connections->find($id)));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->activate($this->connections->find($id)));
    }

    public function pause(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->pause($this->connections->find($id), $this->reason($request)));
    }

    public function disconnect(Request $request, string $id): JsonResponse
    {
        return $this->one($request, $this->connections->disconnect($this->connections->find($id), $this->reason($request)));
    }

    public function sync(Request $request, string $id): JsonResponse
    {
        $i = $this->connections->find($id);
        $resource = $request->input('resource');
        $this->sync->request($i, is_string($resource) && $resource !== '' ? $resource : null, $this->userId($request));

        return $this->one($request, $i->refresh());
    }

    public function runs(string $id): JsonResponse
    {
        return $this->many($this->sync->runs($this->connections->find($id)));
    }

    public function devices(string $id): JsonResponse
    {
        $i = $this->connections->find($id);
        $rows = array_values(DB::table('attendance_devices')->where('integration_id', $i->id)->whereNull('deleted_at')->orderBy('name')->get()
            ->map(fn (\stdClass $d): array => [
                'id' => (string) $d->id, 'code' => (string) $d->code, 'name' => (string) $d->name, 'serial_number' => $d->serial_number, 'status' => (string) $d->status,
                'last_sync_at' => $d->last_sync_at === null ? null : CarbonImmutable::parse($d->last_sync_at)->toIso8601String(),
                'enrolled_workers' => DB::table('attendance_device_user_maps')->where('attendance_device_id', $d->id)->count(),
                'pending_unmatched' => DB::table('attendance_unmatched_punches')->where('attendance_device_id', $d->id)->where('status', 'pending')->count(),
                'connection' => $i->status !== 'active' ? 'down' : ($d->last_sync_at === null ? 'never_synced' : 'ok'),
            ])->all());

        return $this->many($rows);
    }

    public function health(): JsonResponse
    {
        return response()->json(['data' => $this->connections->health()]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function many(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    private function one(Request $request, Integration $i, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->connections->present($i, $this->perms($request))], $status)->header('ETag', '"'.(int) $i->lock_version.'"');
    }

    private function perms(Request $request): ?EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : null;
    }

    private function userId(Request $request): ?string
    {
        $u = $request->user();

        return $u === null ? null : (string) $u->getAuthIdentifier();
    }

    private function reason(Request $request): ?string
    {
        $r = $request->input('reason');

        return is_string($r) ? $r : null;
    }
}
