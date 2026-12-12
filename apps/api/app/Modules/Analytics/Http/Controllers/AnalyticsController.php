<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Application\AnalyticsService;
use App\Modules\Analytics\Application\DashboardService;
use App\Modules\Analytics\Application\MetricCatalog;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ANA-1 a ANA-6 · Catálogo de indicadores, tablero ejecutivo, consulta por segmento, desglose, filtros y vistas,
 * cargas de la capa analítica y tableros personalizables.
 */
final class AnalyticsController
{
    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly DashboardService $dashboards,
        private readonly MetricCatalog $catalog,
    ) {}

    public function metrics(Request $request): JsonResponse
    {
        return $this->many($this->catalog->available($this->permissions($request)));
    }

    public function executive(Request $request): JsonResponse
    {
        return $this->one($this->analytics->executive($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function query(Request $request): JsonResponse
    {
        return $this->one($this->analytics->query($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function drillDown(Request $request): JsonResponse
    {
        return $this->one($this->analytics->drillDown($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function filters(Request $request): JsonResponse
    {
        return $this->one($this->analytics->filterOptions($this->userId($request)));
    }

    public function views(Request $request): JsonResponse
    {
        return $this->many($this->analytics->views($this->userId($request)));
    }

    public function storeView(Request $request): JsonResponse
    {
        return $this->one($this->analytics->saveView($this->userId($request), $this->input($request)), 201);
    }

    public function deleteView(Request $request, string $id): JsonResponse
    {
        $this->analytics->deleteView($this->userId($request), $id);

        return $this->one(['id' => $id, 'deleted' => true]);
    }

    public function refresh(): JsonResponse
    {
        return $this->one($this->analytics->refresh());
    }

    public function loadRuns(): JsonResponse
    {
        return $this->many($this->analytics->loadRuns());
    }

    // ---- ANA-5 · Tableros ----

    public function dashboards(Request $request): JsonResponse
    {
        return $this->many($this->dashboards->list($this->userId($request)));
    }

    public function storeDashboard(Request $request): JsonResponse
    {
        return $this->one($this->dashboards->create($this->userId($request), $this->permissions($request), $this->input($request)), 201);
    }

    public function showDashboard(Request $request, string $id): JsonResponse
    {
        return $this->one($this->dashboards->show($this->userId($request), $id));
    }

    public function updateDashboard(Request $request, string $id): JsonResponse
    {
        return $this->one($this->dashboards->update($this->userId($request), $this->permissions($request), $id, $this->input($request)));
    }

    public function deleteDashboard(Request $request, string $id): Response
    {
        $this->dashboards->delete($this->userId($request), $id);

        return response()->noContent();
    }

    public function renderDashboard(Request $request, string $id): JsonResponse
    {
        return $this->one($this->dashboards->render($this->userId($request), $this->permissions($request), $id, $this->input($request)));
    }

    public function defaultDashboard(Request $request): JsonResponse
    {
        return $this->one($this->dashboards->default($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function templates(Request $request): JsonResponse
    {
        return $this->many($this->dashboards->templates($this->permissions($request)));
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        /** @var array<string, mixed> */
        return $request->isMethod('get') ? $request->query() : $request->all();
    }

    private function userId(Request $request): string
    {
        $u = $request->user();
        if ($u === null) {
            throw new AyniException('unauthenticated', 401);
        }

        return (string) $u->getAuthIdentifier();
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');
        if (! $p instanceof EffectivePermissions) {
            throw new AyniException('forbidden', 403);
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private function many(array $rows): JsonResponse
    {
        return response()->json(['data' => array_values($rows), 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }
}
