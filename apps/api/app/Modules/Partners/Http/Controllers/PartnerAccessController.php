<?php

namespace App\Modules\Partners\Http\Controllers;

use App\Modules\Partners\Application\ClientPortal;
use App\Modules\Partners\Application\PartnerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * EST-2 · EST-5 · Lado de la organización cliente: acceso del estudio y portal de aprobación de la planilla.
 */
final class PartnerAccessController extends Controller
{
    public function __construct(
        private readonly PartnerAccess $access,
        private readonly ClientPortal $portal,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->access->list()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'firm_tax_id' => ['required', 'string', 'max:20'],
            'role_id' => ['required', 'uuid'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        /** @var array{firm_tax_id: string, role_id: string, legal_entity_id?: string|null} $data */
        return response()->json(['data' => $this->access->grant($data, (string) $request->user()?->getAuthIdentifier())], 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return response()->json(['data' => $this->access->revoke($id, (string) $request->user()?->getAuthIdentifier())]);
    }

    public function periods(): JsonResponse
    {
        return response()->json(['data' => $this->portal->periods(), 'meta' => ['has_active_firm' => $this->portal->hasActiveFirm()]]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && $this->portal->exists($id), 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->portal->decide($id, (string) $data['decision'], isset($data['comment']) ? (string) $data['comment'] : null,
            (string) $request->user()?->getAuthIdentifier())], 201);
    }
}
