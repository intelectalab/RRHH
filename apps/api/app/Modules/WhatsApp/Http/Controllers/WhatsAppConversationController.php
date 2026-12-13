<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppMessage;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Security\FieldCipher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * WHA-2 · RN-WHA-07 · Conversaciones derivadas a RRHH (integrations.whatsapp.view_conversations) con su contexto: quién
 * es, por qué se derivó y los últimos mensajes. Solo se listan las derivadas; el resto del autoservicio no lo ve nadie.
 * Cerrar una conversación ya cerrada: 409.
 */
final class WhatsAppConversationController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:open,closed'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = WhatsAppConversation::query()->whereNotNull('handoff_requested_at')
            ->when(isset($input['filter']['status']), fn ($q) => $q->where('status', $input['filter']['status']));
        $total = (clone $query)->count();
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? 25);
        $rows = $query->orderByDesc('handoff_requested_at')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $rows->map(fn (WhatsAppConversation $c): array => $this->present($c))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function close(string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return DB::transaction(function () use ($id): JsonResponse {
            $c = WhatsAppConversation::query()->whereKey($id)->whereNotNull('handoff_requested_at')->lockForUpdate()->first();
            if (! $c instanceof WhatsAppConversation) {
                throw new AyniException('not_found', 404);
            }
            if ($c->status !== 'open') {
                throw new AyniException('invalid_transition', 409, (string) trans('whatsapp.conversations.already_closed'));
            }
            $c->forceFill(['status' => 'closed', 'intent' => null, 'context' => null])->save();
            $this->audit->record('whatsapp.conversation_closed', 'whatsapp_conversation', $c->id, ['status' => 'open'], ['status' => 'closed']);

            return response()->json(['data' => $this->present($c)]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WhatsAppConversation $c): array
    {
        $contact = WhatsAppContact::query()->find($c->whatsapp_contact_id);
        $person = $contact?->person_id === null ? null : DB::table('people')->where('id', $contact->person_id)->first(['first_names', 'paternal_surname']);
        $messages = WhatsAppMessage::query()->where('whatsapp_conversation_id', $c->id)->orderByDesc('occurred_at')->orderByDesc('created_at')->limit(10)->get()
            ->reverse()->map(fn (WhatsAppMessage $m): array => [
                'direction' => $m->direction, 'kind' => $m->kind, 'occurred_at' => $m->occurred_at->toIso8601String(),
                'text' => $m->kind === 'location' || $m->body_enc === null ? null : FieldCipher::decrypt($m->body_enc),
            ])->values()->all();

        return [
            'id' => $c->id,
            'status' => $c->status,
            'person_id' => $contact?->person_id,
            'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname),
            'phone_last4' => $contact === null ? null : substr(FieldCipher::decrypt($contact->phone_enc), -4),
            'handoff_reason' => is_array($c->context) ? ($c->context['reason'] ?? null) : null,
            'handoff_requested_at' => $c->handoff_requested_at?->toIso8601String(),
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'messages' => $messages,
            'allowed_actions' => $c->status === 'open' ? ['close'] : [],
        ];
    }
}
