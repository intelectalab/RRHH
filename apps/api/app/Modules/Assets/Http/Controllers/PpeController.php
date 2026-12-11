<?php

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\AssetsAccess;
use App\Modules\Assets\Application\Ppe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ACT-4 · Catálogo de EPP y uniformes y kit por puesto · ACT-5 · Entregas firmadas y vencimientos · ACT-6 · Tallas y
 * pedido de uniformes.
 */
final class PpeController extends AssetsBaseController
{
    public function __construct(private readonly Ppe $ppe, private readonly AssetsAccess $access) {}

    public function items(Request $request): JsonResponse
    {
        $kind = $request->query('kind');

        return $this->many($this->ppe->items(is_string($kind) && $kind !== '' ? $kind : null));
    }

    public function storeItem(Request $request): JsonResponse
    {
        return $this->one($this->ppe->saveItem(null, $request->all()), 201);
    }

    public function showItem(string $id): JsonResponse
    {
        return $this->one($this->ppe->item($id));
    }

    public function updateItem(Request $request, string $id): JsonResponse
    {
        return $this->one($this->ppe->saveItem($id, $request->all()));
    }

    public function requirements(Request $request): JsonResponse
    {
        return $this->many($this->ppe->requirements($this->filters($request)));
    }

    public function storeRequirement(Request $request): JsonResponse
    {
        return $this->one($this->ppe->saveRequirement(null, $request->all()), 201);
    }

    public function updateRequirement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->ppe->saveRequirement($id, $request->all()));
    }

    public function deleteRequirement(string $id): JsonResponse
    {
        $this->ppe->deleteRequirement($id);

        return $this->one(['id' => $id, 'deleted' => true]);
    }

    public function deliveries(Request $request): JsonResponse
    {
        return $this->many($this->ppe->deliveries($this->filters($request), $this->userId($request)));
    }

    public function deliver(Request $request): JsonResponse
    {
        return $this->one($this->ppe->deliver($request->all(), $this->userId($request)), 201);
    }

    public function delivery(Request $request, string $id): JsonResponse
    {
        return $this->one($this->ppe->delivery($id, $this->userId($request)));
    }

    public function sign(Request $request, string $id): JsonResponse
    {
        $doc = $request->input('document_number');

        return $this->one($this->ppe->sign($id, $this->userId($request), (string) $request->input('channel', 'web'), (string) $request->input('full_name', ''),
            is_string($doc) ? $doc : null, $request->ip(), $request->userAgent()));
    }

    public function expiring(Request $request): JsonResponse
    {
        return $this->many($this->ppe->expiring($this->filters($request) + $this->query($request, ['within_days', 'site_id', 'employment_id']), $this->userId($request)));
    }

    public function uniformOrder(Request $request): JsonResponse
    {
        return $this->one($this->ppe->uniformOrder($this->filters($request) + $this->query($request, ['as_of', 'due_by', 'site_id', 'legal_entity_id']), $this->userId($request)));
    }

    public function sizesOf(Request $request, string $employmentId): JsonResponse
    {
        if (! $this->access->reaches($this->userId($request), 'assets.ppe_deliveries.view', $employmentId, true)) {
            throw AssetsAccess::notFound();
        }

        return $this->many($this->ppe->sizes($employmentId));
    }

    public function mySizes(Request $request): JsonResponse
    {
        $own = $this->access->ownEmployments($this->userId($request));

        return $this->many($own === [] ? [] : $this->ppe->sizes($own[0]));
    }

    public function saveMySizes(Request $request): JsonResponse
    {
        $own = $this->access->ownEmployments($this->userId($request));
        if ($own === []) {
            throw AssetsAccess::invalid('employment_id', (string) trans('assets.sizes.no_employment'));
        }
        $rows = [];
        foreach ($own as $e) {
            $rows = $this->ppe->saveSizes($e, $request->input('sizes'));
        }

        return $this->many($rows);
    }

    public function myDeliveries(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $rows = [];
        foreach ($this->access->ownEmployments($userId) as $e) {
            array_push($rows, ...$this->ppe->deliveries(['employment_id' => $e], $userId));
        }

        return $this->many($rows);
    }

    /**
     * Parámetros sueltos de la consulta (además de filter[...]).
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function query(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $request->query($k);
            if (is_string($v) && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
