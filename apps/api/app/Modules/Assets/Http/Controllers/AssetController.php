<?php

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\Assets;
use App\Modules\Assets\Application\AssetsAccess;
use App\Modules\Assets\Domain\AssetStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ACT-1 · Inventario y categorías · ACT-2 · Asignar, devolver y firmar el acta · ACT-3 · Historial y pestaña Activos.
 * Los cambios de estado son acciones (regla 3); el valor de compra viaja solo con su permiso (reglas 6 y 7).
 */
final class AssetController extends AssetsBaseController
{
    public function __construct(private readonly Assets $assets, private readonly AssetsAccess $access) {}

    public function categories(): JsonResponse
    {
        return $this->many($this->assets->categories());
    }

    public function storeCategory(Request $request): JsonResponse
    {
        return $this->one($this->assets->saveCategory(null, $request->all()), 201);
    }

    public function showCategory(string $id): JsonResponse
    {
        return $this->one($this->assets->category($id));
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assets->saveCategory($id, $request->all()));
    }

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->sensitiveMany('Asset', $this->assets->list($this->filters($request)), $request));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->sensitive('Asset', $this->assets->create($request->all(), $this->userId($request)), $request), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('Asset', $this->assets->show($id), $request));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('Asset', $this->assets->update($id, $request->all(), $this->userId($request)), $request));
    }

    public function history(string $id): JsonResponse
    {
        return $this->one($this->assets->history($id));
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::ASSIGN);
    }

    public function giveBack(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::RETURN);
    }

    public function sendToMaintenance(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::SEND_TO_MAINTENANCE);
    }

    public function release(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::RELEASE);
    }

    public function reportLost(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::REPORT_LOST);
    }

    public function recover(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::RECOVER);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::RETIRE);
    }

    public function ofEmployment(Request $request, string $employmentId): JsonResponse
    {
        if (! $this->access->reaches($this->userId($request), 'assets.assets.view', $employmentId, true)) {
            throw AssetsAccess::notFound();
        }

        return $this->many($this->assets->ofEmployment($employmentId));
    }

    public function mine(Request $request): JsonResponse
    {
        $rows = [];
        foreach ($this->access->ownEmployments($this->userId($request)) as $e) {
            array_push($rows, ...$this->assets->ofEmployment($e));
        }

        return $this->many($rows);
    }

    public function sign(Request $request, string $id): JsonResponse
    {
        $userId = $this->userId($request);

        return $this->one($this->assets->sign($id, (string) $request->input('kind', 'delivery'), (string) $request->input('full_name', ''),
            $this->access->ownEmployments($userId), $request->ip(), $request->userAgent()));
    }

    private function act(Request $request, string $id, string $action): JsonResponse
    {
        return $this->one($this->sensitive('Asset', $this->assets->transition($id, $action, $request->all(), $this->userId($request)), $request));
    }
}
