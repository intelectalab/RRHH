<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Modules\Grievances\Application\ComplaintCases;
use App\Modules\Grievances\Application\GrievanceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DEN-1 · Canales de denuncia y RN-DEN-12 · registro por un tercero.
 */
final class ComplaintChannelController extends GrievancesBaseController
{
    public function __construct(private readonly GrievanceSettings $settings, private readonly ComplaintCases $cases) {}

    public function index(): JsonResponse
    {
        return $this->many($this->settings->channels());
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->settings->createChannel($this->body($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->settings->updateChannel($id, $this->body($request)));
    }

    public function thirdParty(Request $request, string $id): JsonResponse
    {
        return $this->one($this->cases->registerByThirdParty($id, $this->body($request), $this->uploads($request), $this->userId($request)), 201);
    }
}
