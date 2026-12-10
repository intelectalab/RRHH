<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Surveys\Application\SurveyResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ENC-3 · ENC-4 · «Mis encuestas»: pendientes del colaborador y respuesta única (anónima si la encuesta lo es).
 */
final class MySurveyController extends SurveysBaseController
{
    public function __construct(private readonly SurveyResponses $responses) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->responses->mine($this->userId($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->responses->myForm($id, $this->userId($request), $this->str($request, 'language')));
    }

    public function respond(Request $request, string $id): JsonResponse
    {
        return $this->one($this->responses->respond($id, $this->userId($request), $this->body($request)), 201);
    }
}
