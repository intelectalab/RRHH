<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\InterviewScope;
use App\Modules\Recruiting\Application\ScorecardTemplates;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ENT-2 · Guías y formularios de entrevista (catálogo de la organización) y el formulario que usa cada vacante por
 * etapa.
 */
final class ScorecardTemplateController extends InterviewBaseController
{
    public function __construct(DataScope $scope, InterviewScope $assigned, private readonly ScorecardTemplates $templates)
    {
        parent::__construct($scope, $assigned);
    }

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('scorecard_templates')->whereNull('deleted_at');
        if (is_string($v = $request->query('status')) && $v !== '') {
            $q->where('status', $v);
        }
        if (is_string($v = $request->query('job_profile_id')) && $v !== '') {
            $q->where('job_profile_id', $v);
        }
        if (is_string($term = $request->query('q')) && $term !== '') {
            $q->where('name', 'ilike', '%'.$term.'%');
        }

        return $this->page($q->orderBy('name')->orderByDesc('version')->limit(500)->get()->map(fn ($t) => $this->templates->present($t))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->templates->create($request->all(), $this->userId($request))], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->show($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->update($id, $request->except(['status', 'version']))]);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->act($id, 'publish', $this->userId($request))]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->act($id, 'retire', $this->userId($request))]);
    }

    public function newVersion(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->act($id, 'new_version', $this->userId($request))], 201);
    }

    public function requisitionStages(Request $request, string $id): JsonResponse
    {
        $this->assertRequisitionInScope($request, $id, 'recruiting.requisitions.view');

        return response()->json(['data' => ['requisition_id' => $id, 'stages' => (object) $this->templates->requisitionStages($id)]]);
    }

    public function setRequisitionStages(Request $request, string $id): JsonResponse
    {
        $this->assertRequisitionInScope($request, $id, 'recruiting.requisitions.update');
        $stages = $request->input('stages');
        if (! is_array($stages) || array_is_list($stages) && $stages !== []) {
            throw ValidationException::withMessages(['stages' => [(string) trans('validation.array', ['attribute' => 'stages'])]]);
        }

        return response()->json(['data' => ['requisition_id' => $id, 'stages' => (object) $this->templates->setForRequisition($id, $stages)]]);
    }
}
