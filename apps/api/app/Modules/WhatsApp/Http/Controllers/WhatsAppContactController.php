<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\Contacts;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WHA-1 · Números vinculados al autoservicio (integrations.whatsapp.view) y revocación por RRHH ante pérdida, robo o
 * cambio de número (integrations.whatsapp.update). Revocar un número que no está vinculado: 409.
 */
final class WhatsAppContactController
{
    public function __construct(private readonly Contacts $contacts) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', Rule::in([WhatsAppContact::PENDING, WhatsAppContact::LINKED, WhatsAppContact::REVOKED])],
            'filter.person_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = WhatsAppContact::query()->whereNotNull('person_id')
            ->when(isset($input['filter']['status']), fn ($q) => $q->where('status', $input['filter']['status']))
            ->when(isset($input['filter']['person_id']), fn ($q) => $q->where('person_id', $input['filter']['person_id']));
        $total = (clone $query)->count();
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? 25);
        $rows = $query->orderByDesc('updated_at')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $rows->map(fn (WhatsAppContact $c): array => $this->contacts->present($c))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if (! WhatsAppContact::query()->whereKey($id)->exists()) {
            throw new AyniException('not_found', 404);
        }

        return response()->json(['data' => $this->contacts->present($this->contacts->revoke($id, $input['reason'] ?? null, (string) $request->user()?->getAuthIdentifier()))]);
    }
}
