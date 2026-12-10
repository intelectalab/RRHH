<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Surveys\Application\SurveyResults;
use App\Modules\Surveys\Application\Surveys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ENC-1 · ENC-2 · ENC-3 · Constructor, plantillas, ciclo de vida y distribución de encuestas; ENC-4 · ENC-5 · ENC-6
 * resultados con umbral, eNPS y mapa de calor.
 */
final class SurveyController extends SurveysBaseController
{
    public function __construct(private readonly Surveys $surveys, private readonly SurveyResults $results) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->surveys->list($this->filters($request)));
    }

    public function show(string $id): JsonResponse
    {
        return $this->one($this->surveys->show($id));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->surveys->create($this->body($request), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->update($id, $this->body($request)));
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->preview($id, $this->str($request, 'language')));
    }

    public function newVersion(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->newVersion($id, $this->userId($request)), 201);
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->schedule($id, $this->body($request)));
    }

    public function launch(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->launch($id, $this->userId($request)));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->close($id, $this->userId($request)));
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return $this->one($this->surveys->publish($id, $this->body($request)));
    }

    public function archive(string $id): JsonResponse
    {
        return $this->one($this->surveys->archive($id));
    }

    public function participation(string $id): JsonResponse
    {
        return $this->one($this->surveys->participation($id));
    }

    public function remind(string $id): JsonResponse
    {
        return $this->one($this->surveys->remind($id));
    }

    public function accessCodes(string $id): JsonResponse
    {
        return $this->many($this->surveys->accessCodes($id));
    }

    public function templates(): JsonResponse
    {
        return $this->many($this->surveys->templates());
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        return $this->one($this->surveys->saveTemplate($this->body($request), $this->userId($request)), 201);
    }

    public function results(Request $request, string $id): JsonResponse
    {
        return $this->one($this->results->results($id, $this->userId($request), $this->filters($request)));
    }

    public function heatmap(Request $request, string $id): JsonResponse
    {
        return $this->one($this->results->heatmap($id, $this->userId($request), $this->filters($request)));
    }

    public function comments(Request $request, string $id): JsonResponse
    {
        return $this->one($this->results->comments($id, $this->userId($request), $this->filters($request)));
    }

    public function enps(Request $request, string $id): JsonResponse
    {
        return $this->one($this->results->enps($id, $this->userId($request), $this->filters($request)));
    }

    public function trend(Request $request): JsonResponse
    {
        return $this->one($this->results->trend($this->userId($request), $this->str($request, 'kind')));
    }
}
