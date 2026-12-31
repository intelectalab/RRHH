<?php

namespace App\Modules\Partners\Http\Controllers;

use App\Modules\Partners\Application\PartnerBatch;
use App\Modules\Partners\Application\PartnerConsole;
use App\Modules\Partners\Application\PartnerObligations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * EST-1 a EST-4 · Consola del estudio contable (en la organización del estudio).
 */
final class PartnerConsoleController extends Controller
{
    public function __construct(
        private readonly PartnerConsole $console,
        private readonly PartnerBatch $batch,
        private readonly PartnerObligations $obligations,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->console->clients()]);
    }

    public function show(string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return response()->json(['data' => $this->console->show($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/'],
            'name' => ['required', 'string', 'max:200'],
            'legal_name' => ['required', 'string', 'max:200'],
            'tax_id' => ['required', 'string', 'max:20'],
            'admin_name' => ['required', 'string', 'max:200'],
            'admin_email' => ['required', 'email', 'max:200'],
            'payroll_regime' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        /** @var array{slug: string, name: string, legal_name: string, tax_id: string, admin_name: string, admin_email: string, payroll_regime?: string|null} $data */
        return response()->json(['data' => $this->console->create($data, (string) $request->user()?->getAuthIdentifier())], 201);
    }

    public function enter(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return response()->json(['data' => $this->console->enter($id, $this->firmUser($request))]);
    }

    public function payrollOverview(): JsonResponse
    {
        return response()->json(['data' => $this->batch->overview()]);
    }

    public function batchRuns(): JsonResponse
    {
        return response()->json(['data' => $this->batch->history()]);
    }

    public function runBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(PartnerBatch::ACTIONS)],
            'month' => ['required', 'date_format:Y-m'],
            'tenant_ids' => ['required', 'array', 'min:1', 'max:200'],
            'tenant_ids.*' => ['uuid'],
        ]);

        return response()->json(['data' => $this->batch->run((string) $data['action'], array_values(array_map('strval', $data['tenant_ids'])),
            (string) $data['month'], $this->firmUser($request))], 201);
    }

    public function obligations(Request $request): JsonResponse
    {
        $data = $request->validate(['tenant_id' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => $this->obligations->board(isset($data['tenant_id']) ? (string) $data['tenant_id'] : null)]);
    }

    /**
     * @return array{id: string, name: string, email: string|null}
     */
    private function firmUser(Request $request): array
    {
        $user = $request->user();
        $email = $user instanceof Model ? $user->getAttribute('email') : null;

        return ['id' => (string) $user?->getAuthIdentifier(), 'name' => $user instanceof Model ? (string) $user->getAttribute('display_name') : '',
            'email' => is_string($email) ? $email : null];
    }
}
