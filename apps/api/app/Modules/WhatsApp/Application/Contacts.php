<?php

namespace App\Modules\WhatsApp\Application;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Security\BlindIndex;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WHA-1 · Vinculación del número con la persona.
 *  - El número se guarda cifrado con índice ciego; nunca se muestra completo (solo los últimos cuatro dígitos).
 *  - Vincular exige documento y código verificados (lo decide la conversación); una persona tiene un solo número
 *    vinculado: vincular otro revoca el anterior (cambio de número, RN-WHA-06).
 *  - Desvincular desde el portal, la revocación de RRHH (pérdida o robo) y el cese dejan el número revocado y
 *    cierran sus conversaciones; volver a usarlo exige verificar de nuevo. Revocar uno ya revocado: 409.
 */
final class Contacts
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    /** Número normalizado E.164 (+ y dígitos) o null si no lo parece. */
    public static function normalize(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        return strlen($digits) >= 7 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public static function hash(string $phone): string
    {
        return BlindIndex::for('phone', $phone);
    }

    public function findOrCreate(string $phone): WhatsAppContact
    {
        $hash = self::hash($phone);
        /** @var WhatsAppContact|null $contact */
        $contact = WhatsAppContact::query()->where('phone_hash', $hash)->lockForUpdate()->first();

        return $contact ?? WhatsAppContact::create(['phone_hash' => $hash, 'phone_enc' => FieldCipher::encrypt($phone), 'status' => WhatsAppContact::PENDING]);
    }

    public function link(WhatsAppContact $contact, string $personId, string $userId, WhatsAppConversation $conversation): void
    {
        $previous = WhatsAppContact::query()->where('person_id', $personId)->where('status', WhatsAppContact::LINKED)->where('id', '!=', $contact->id)->get();
        foreach ($previous as $old) {
            $this->revokeRow($old, 'number_changed', null);
        }
        $before = ['status' => $contact->status, 'person_id' => $contact->person_id];
        $contact->forceFill(['person_id' => $personId, 'user_id' => $userId, 'status' => WhatsAppContact::LINKED, 'verified_at' => now(),
            'opted_in_at' => now(), 'opted_out_at' => null, 'revoked_at' => null, 'revoke_reason' => null, 'revoked_by_user_id' => null])->save();
        $conversation->forceFill(['step_up_at' => now()])->save();
        $this->audit->record('whatsapp.linked', 'whatsapp_contact', $contact->id, $before, ['status' => WhatsAppContact::LINKED, 'person_id' => $personId, 'user_id' => $userId]);
        $this->outbox->record(DomainEventTypes::WHATSAPP_LINKED, 'whatsapp_contact', $contact->id, ['contact_id' => $contact->id, 'person_id' => $personId]);
    }

    /** El colaborador desvincula su número desde el portal. */
    public function unlinkOwn(string $userId): WhatsAppContact
    {
        return DB::transaction(function () use ($userId): WhatsAppContact {
            $contact = WhatsAppContact::query()->where('user_id', $userId)->where('status', WhatsAppContact::LINKED)->lockForUpdate()->first();
            if (! $contact instanceof WhatsAppContact) {
                throw new AyniException('invalid_transition', 409, (string) trans('whatsapp.contacts.not_linked'));
            }

            return $this->revokeRow($contact, 'unlinked_by_owner', $userId);
        });
    }

    /** RRHH revoca un número vinculado (pérdida o robo del teléfono). */
    public function revoke(string $id, ?string $reason, string $userId): WhatsAppContact
    {
        return DB::transaction(function () use ($id, $reason, $userId): WhatsAppContact {
            $contact = WhatsAppContact::query()->whereKey($id)->lockForUpdate()->first();
            if (! $contact instanceof WhatsAppContact) {
                throw new AyniException('not_found', 404);
            }
            if ($contact->status !== WhatsAppContact::LINKED) {
                throw new AyniException('invalid_transition', 409, (string) trans('whatsapp.contacts.not_linked'));
            }

            return $this->revokeRow($contact, $reason !== null && trim($reason) !== '' ? trim($reason) : 'revoked_by_hr', $userId);
        });
    }

    /** RN-WHA-06 · Cese: se revocan los números de la persona (idempotente). */
    public function revokeForPerson(string $personId, string $reason): int
    {
        $n = 0;
        foreach (WhatsAppContact::query()->where('person_id', $personId)->where('status', WhatsAppContact::LINKED)->lockForUpdate()->get() as $contact) {
            $this->revokeRow($contact, $reason, null);
            $n++;
        }

        return $n;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(WhatsAppContact $c): array
    {
        $person = $c->person_id === null ? null : DB::table('people')->where('id', $c->person_id)->first(['first_names', 'paternal_surname', 'maternal_surname']);

        return [
            'id' => $c->id,
            'person_id' => $c->person_id,
            'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname.' '.($person->maternal_surname ?? '')),
            'user_id' => $c->user_id,
            'phone_last4' => substr(FieldCipher::decrypt($c->phone_enc), -4),
            'status' => $c->status,
            'verified_at' => $c->verified_at?->toIso8601String(),
            'revoked_at' => $c->revoked_at?->toIso8601String(),
            'revoke_reason' => $c->revoke_reason,
            'last_message_at' => $this->lastMessageAt($c->id),
            'allowed_actions' => $c->status === WhatsAppContact::LINKED ? ['revoke'] : [],
        ];
    }

    private function revokeRow(WhatsAppContact $contact, string $reason, ?string $userId): WhatsAppContact
    {
        $before = ['status' => $contact->status];
        $contact->forceFill(['status' => WhatsAppContact::REVOKED, 'revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 300),
            'revoked_by_user_id' => $userId, 'opted_out_at' => now()])->save();
        WhatsAppConversation::query()->where('whatsapp_contact_id', $contact->id)->where('status', 'open')
            ->update(['status' => 'closed', 'intent' => null, 'context' => null, 'step_up_at' => null, 'updated_at' => now()]);
        $this->audit->record('whatsapp.unlinked', 'whatsapp_contact', $contact->id, $before, ['status' => WhatsAppContact::REVOKED, 'reason' => $reason]);
        $this->outbox->record(DomainEventTypes::WHATSAPP_UNLINKED, 'whatsapp_contact', $contact->id, ['contact_id' => $contact->id, 'reason' => $reason]);

        return $contact;
    }

    private function lastMessageAt(string $contactId): ?string
    {
        $at = DB::table('whatsapp_conversations')->where('whatsapp_contact_id', $contactId)->max('last_message_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at)->toIso8601String();
    }
}
