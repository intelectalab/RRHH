<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Surveys\Application\SurveyResponses;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ENC-3 · Enlace y kiosko para personal sin correo ni usuario: la organización sale del host y la persona se identifica
 * solo con su código de acceso de un solo uso. Sin organización o sin el módulo, la encuesta no existe (404).
 */
final class PublicSurveyController extends SurveysBaseController
{
    public function __construct(private readonly SurveyResponses $responses, private readonly ModuleGate $modules) {}

    public function show(Request $request, string $code): JsonResponse
    {
        $this->guard();

        return $this->one($this->responses->formByCode($code, $this->str($request, 'language')));
    }

    public function respond(Request $request, string $code): JsonResponse
    {
        $this->guard();

        return $this->one($this->responses->respondByCode($code, $this->body($request)), 201);
    }

    private function guard(): void
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('engagement'), 404);
    }
}
