<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Modules\Grievances\Application\HarassmentCommittees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DEN-7 · Comité de intervención o delegado, lo que corresponde según la dotación y la capacitación de prevención.
 */
final class HarassmentCommitteeController extends GrievancesBaseController
{
    public function __construct(private readonly HarassmentCommittees $committees) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->committees->list($this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->committees->create($this->body($request)), 201);
    }

    public function show(string $id): JsonResponse
    {
        return $this->one($this->committees->show($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->committees->update($id, $this->body($request)));
    }

    public function requirement(Request $request): JsonResponse
    {
        $e = $request->query('legal_entity_id');

        return $this->one(['legal_entities' => $this->committees->requirement(is_string($e) && $e !== '' ? $e : null)]);
    }

    public function training(Request $request): JsonResponse
    {
        $e = $request->query('legal_entity_id');

        return $this->one($this->committees->training(is_string($e) && $e !== '' ? $e : null));
    }
}
