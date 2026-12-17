<?php

namespace App\Modules\PublicApi\Http\Controllers;

use App\Modules\PublicApi\Application\ApiCallLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API-3 · Registro de llamadas de los tokens de API con el resumen del periodo.
 */
final class ApiCallLogController
{
    public function __construct(private readonly ApiCallLog $calls) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->calls->list([
            'page' => (int) $request->query('page', '1'), 'per_page' => (int) $request->query('per_page', '50'),
            'api_token_id' => $this->filter($request, 'api_token_id'), 'status' => $this->filter($request, 'status'),
            'from' => $this->filter($request, 'from'), 'to' => $this->filter($request, 'to'),
        ]));
    }

    private function filter(Request $request, string $key): ?string
    {
        $filter = $request->query('filter');
        $value = is_array($filter) && array_key_exists($key, $filter) ? $filter[$key] : $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
