<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Modules\Imports\Application\CountryPackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * PAI-1 · Paquetes de país: catálogo con el contrato validado y activación por empresa.
 */
final class CountryPackController extends Controller
{
    public function __construct(private readonly CountryPackService $packs) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->packs->catalog()]);
    }

    public function show(string $code): JsonResponse
    {
        abort_unless(preg_match('/^[a-z]{2}-[a-z0-9-]+$/', $code) === 1, 404);

        return response()->json(['data' => $this->packs->contract($code)]);
    }

    public function activate(Request $request, string $code): JsonResponse
    {
        abort_unless(preg_match('/^[a-z]{2}-[a-z0-9-]+$/', $code) === 1, 404);
        $data = $request->validate(['legal_entity_id' => ['required', 'uuid']]);

        return response()->json(['data' => $this->packs->activate($code, (string) $data['legal_entity_id'], (string) $request->user()?->getAuthIdentifier())]);
    }
}
