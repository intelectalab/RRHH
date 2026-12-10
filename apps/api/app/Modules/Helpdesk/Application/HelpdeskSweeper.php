<?php

namespace App\Modules\Helpdesk\Application;

use App\Modules\Helpdesk\Domain\TicketStateMachine;
use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Modules\Helpdesk\Infrastructure\Models\TicketMessage;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use Illuminate\Support\Facades\DB;

/**
 * Tarea periódica de la mesa de ayuda (una organización a la vez):
 *  - HSD-3 · RN-HSD-04: avisa una vez al responsable y al supervisor de la cola cuando un plazo está por vencer y,
 *    al vencer, marca el incumplimiento, escala (historial, evento ticket.sla_breached) y avisa al supervisor.
 *  - HSD-2 · RN-HSD-03: cierra lo que lleva en «esperando información» más días hábiles que el parámetro.
 *  - HSD-2 · RN-HSD-06: cierra lo resuelto que no se reabrió dentro del plazo.
 * Es idempotente: cada aviso y escalamiento se marca en la solicitud y no se repite.
 */
final class HelpdeskSweeper
{
    public function __construct(
        private readonly TicketSla $sla,
        private readonly BusinessClock $clock,
        private readonly TicketService $tickets,
        private readonly ParameterResolver $parameters,
        private readonly Notifier $notifier,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{warned: int, breached: int, closed: int} */
    public function run(): array
    {
        $out = ['warned' => 0, 'breached' => 0, 'closed' => 0];
        $open = Ticket::query()->whereIn('status', [TicketStateMachine::NEW, TicketStateMachine::IN_PROGRESS])->whereNull('sla_paused_at')
            ->where(fn ($q) => $q->whereNotNull('first_response_due_at')->orWhereNotNull('resolution_due_at'))->get();
        foreach ($open as $t) {
            /** @var Ticket $t */
            $out['breached'] += $this->breach($t);
            if (! $t->resolution_breached && ! $t->first_response_breached && $t->sla_warned_at === null && $this->sla->atRisk($t)) {
                $this->warn($t);
                $out['warned']++;
            }
        }
        $out['closed'] += $this->autoClose(TicketStateMachine::WAITING_INFO, 'mesa_ayuda.cierre_sin_respuesta_dias', 'no_reply');
        $out['closed'] += $this->autoClose(TicketStateMachine::RESOLVED, 'mesa_ayuda.cierre_resuelto_dias', 'resolved');

        return $out;
    }

    private function breach(Ticket $t): int
    {
        $kinds = [];
        if (! $t->first_response_breached && $t->first_responded_at === null && $t->first_response_due_at !== null && $t->first_response_due_at->isPast()) {
            $kinds[] = 'first_response';
        }
        if (! $t->resolution_breached && $t->resolution_due_at !== null && $t->resolution_due_at->isPast()) {
            $kinds[] = 'resolution';
        }
        if ($kinds === []) {
            return 0;
        }
        DB::transaction(function () use ($t, $kinds): void {
            foreach ($kinds as $kind) {
                $kind === 'first_response' ? $t->first_response_breached = true : $t->resolution_breached = true;
                $this->outbox->record(DomainEventTypes::TICKET_SLA_BREACHED, 'ticket', $t->id, ['ticket_id' => $t->id, 'kind' => $kind, 'queue_id' => $t->ticket_queue_id]);
            }
            $t->escalated_at ??= now();
            $t->save();
            TicketMessage::create([
                'ticket_id' => $t->id, 'author_user_id' => null, 'is_internal_note' => true, 'via' => 'system', 'event' => 'escalated',
                'body' => (string) trans('helpdesk.escalated_note', ['kinds' => implode(', ', array_map(fn (string $k): string => (string) trans('helpdesk.sla_kinds.'.$k), $kinds))]),
            ]);
            $this->audit->record('ticket.sla_breached', 'ticket', $t->id, null, ['kinds' => $kinds]);
        });
        $this->notify($t, 'tickets.sla_breached', $kinds === ['first_response'] ? $t->first_response_due_at : $t->resolution_due_at);

        return 1;
    }

    private function warn(Ticket $t): void
    {
        $t->sla_warned_at = now();
        $t->save();
        $this->notify($t, 'tickets.sla_warning', $this->sla->nextDue($t));
    }

    /** Aviso al responsable (o, sin responsable, a los agentes de la cola) y al supervisor de la cola. */
    private function notify(Ticket $t, string $category, ?\DateTimeInterface $due): void
    {
        $queue = $t->ticket_queue_id === null ? null : TicketQueue::query()->withTrashed()->find($t->ticket_queue_id);
        $recipients = [];
        if ($t->assignee_user_id !== null) {
            $recipients[] = $t->assignee_user_id;
        } elseif ($queue instanceof TicketQueue) {
            $recipients = DB::table('ticket_queue_members')->where('ticket_queue_id', $queue->id)->where('is_active', true)->pluck('user_id')->map(fn ($id): string => (string) $id)->all();
        }
        if ($queue instanceof TicketQueue && $queue->supervisor_user_id !== null) {
            $recipients[] = $queue->supervisor_user_id;
        }
        $recipients = array_values(array_unique(array_diff($recipients, [$t->requester_user_id])));
        if ($recipients === []) {
            return;
        }
        $this->notifier->notify($category, $recipients, [
            'number' => $t->number, 'subject' => $t->subject,
            'due_at' => $due === null ? '' : $due->format('Y-m-d H:i'),
            'queue' => $queue instanceof TicketQueue ? $queue->name : (string) trans('helpdesk.no_queue'),
        ], 'ticket', $t->id);
    }

    private function autoClose(string $status, string $parameter, string $reason): int
    {
        $days = (int) ($this->parameters->value($parameter) ?? 0);
        if ($days <= 0) {
            return 0;
        }
        $n = 0;
        foreach (Ticket::query()->where('status', $status)->get() as $t) {
            /** @var Ticket $t */
            $since = $status === TicketStateMachine::RESOLVED ? $t->resolved_at : ($t->sla_paused_at ?? $t->updated_at);
            if ($since === null || $this->clock->workingDaysSince($since, $this->sla->legalEntity($t)) < $days) {
                continue;
            }
            $this->tickets->systemClose($t, $reason);
            $n++;
        }

        return $n;
    }
}
