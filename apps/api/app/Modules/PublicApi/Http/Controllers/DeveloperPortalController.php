<?php

namespace App\Modules\PublicApi\Http\Controllers;

use App\Modules\PublicApi\Application\DeveloperPortal;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * API-2 · Portal de desarrolladores: contrato OpenAPI, índice de la referencia, registro de cambios y entorno de
 * pruebas. Público, sin sesión.
 */
final class DeveloperPortalController
{
    public function __construct(private readonly DeveloperPortal $portal) {}

    public function openapi(): BinaryFileResponse
    {
        return response()->file($this->portal->specPath(), ['Content-Type' => 'application/yaml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function reference(): JsonResponse
    {
        return response()->json(['data' => $this->portal->reference()]);
    }

    public function changelog(): JsonResponse
    {
        return response()->json(['data' => $this->portal->changelog()]);
    }

    public function sandbox(): JsonResponse
    {
        return response()->json(['data' => $this->portal->sandbox()]);
    }
}
