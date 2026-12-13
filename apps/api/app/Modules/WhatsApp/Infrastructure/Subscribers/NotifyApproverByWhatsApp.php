<?php

namespace App\Modules\WhatsApp\Infrastructure\Subscribers;

use App\Modules\WhatsApp\Application\ConversationEngine;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Shared\Messaging\MessageSender;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WHA-4 · Cuando una solicitud de vacaciones entra a aprobación, cada aprobador del paso con WhatsApp vinculado
 * recibe un aviso con el código para responder «SI <código>» o «NO <código> motivo» (el mismo flujo de aprobación que
 * el portal). El aviso sale por la capa de mensajería con plantilla (el aprobador puede no tener una conversación
 * abierta); sin plantilla aprobada sale por SMS (NOT-5). Idempotente por solicitud y aprobador.
 */
final class NotifyApproverByWhatsApp implements DomainEventSubscriber
{
    public const TEMPLATE = 'whatsapp.approval_requested';

    public function __construct(
        private readonly ApprovalRequests $approvals,
        private readonly MessageSender $messages,
        private readonly PermissionResolver $permissions,
        private readonly ModuleGate $modules,
    ) {}

    public function consumerName(): string
    {
        return 'whatsapp.notify_approver';
    }

    public function handles(): array
    {
        return [DomainEventTypes::LEAVE_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $approval = (string) ($event->payload['approval_request_id'] ?? '');
        if ($approval === '' || ($event->payload['leave_type'] ?? 'vacation') !== 'vacation') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $approval): void {
            if (! $this->modules->isEnabled('whatsapp') || DB::table('message_channels')->where('channel', 'whatsapp')->where('status', 'active')->doesntExist()) {
                return;
            }
            $requester = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', (string) ($event->payload['employment_id'] ?? ''))
                ->first(['p.first_names', 'p.paternal_surname']);
            foreach ($this->approvals->pendingApprovers($approval) as $userId) {
                $contact = WhatsAppContact::query()->where('user_id', $userId)->where('status', WhatsAppContact::LINKED)->first();
                if ($contact === null || ! $this->permissions->for($userId)->has('integrations.whatsapp.use')) {
                    continue;
                }
                $locale = (string) (DB::table('users')->where('id', $userId)->value('locale') ?? 'es');
                DB::transaction(fn () => $this->messages->send('whatsapp', FieldCipher::decrypt($contact->phone_enc), self::TEMPLATE, [
                    'requester' => $requester === null ? '' : trim($requester->first_names.' '.$requester->paternal_surname),
                    'from' => CarbonImmutable::parse((string) $event->payload['start_date'])->format('d/m/Y'),
                    'to' => CarbonImmutable::parse((string) $event->payload['end_date'])->format('d/m/Y'),
                    'days' => (string) ($event->payload['days'] ?? ''),
                    'code' => ConversationEngine::approvalCode($approval),
                ], $locale, 'approval', 'whatsapp_approval:'.$approval.':'.$userId));
            }
        });
    }
}
