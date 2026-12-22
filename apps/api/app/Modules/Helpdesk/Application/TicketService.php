<?php

namespace App\Modules\Helpdesk\Application;

use App\Modules\Helpdesk\Domain\TicketStateMachine;
use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Modules\Helpdesk\Infrastructure\Models\TicketCategory;
use App\Modules\Helpdesk\Infrastructure\Models\TicketMessage;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Help\OrgKnowledge;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ESS-5 · Solicitudes a RRHH desde el portal (ME-31).
 *
 * - Alcance en la consulta (regla 6): «own» = las que pidió; «assigned» = las que pidió, las que tiene
 *   asignadas y las sin asignar de un tipo que atiende uno de sus roles; los demás alcances, por la relación
 *   laboral; «organization» = todas. Las de un tipo confidencial solo las ven el solicitante, el asignado y
 *   quien tiene helpdesk.tickets.confidential.view.
 * - Cada cambio de estado y cada mensaje queda en el historial (ticket_messages) y en la auditoría.
 * - Avisos: a RRHH al crearse y cuando el solicitante responde; al solicitante cuando su solicitud cambia.
 */
final class TicketService
{
    private const CONFIDENTIAL = 'helpdesk.tickets.confidential.view';

    /** Acción de la máquina => [permiso, hito del historial, nombre en la API]. */
    private const ACTIONS = [
        'assign' => ['helpdesk.tickets.assign', 'assigned', 'assign'],
        'request_info' => ['helpdesk.tickets.request_info', 'info_requested', 'request-info'],
        'resolve' => ['helpdesk.tickets.resolve', 'resolved', 'resolve'],
        'close' => ['helpdesk.tickets.close', 'closed', 'close'],
        'reopen' => ['helpdesk.tickets.reopen', 'reopened', 'reopen'],
    ];

    public function __construct(
        private readonly TicketStateMachine $machine,
        private readonly TicketCategoryService $categories,
        private readonly DataScope $scope,
        private readonly FileService $files,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly HelpdeskSettings $settings,
        private readonly TicketSla $sla,
        private readonly OutboxService $outbox,
        private readonly OrgKnowledge $knowledge,
    ) {}

    /**
     * @return Builder<Ticket>
     *
     * HSD-4 · Con colas: un agente de alcance «assigned» ve lo que pidió, lo que tiene asignado y lo de las colas a
     * las que pertenece (además de lo sin cola de un tipo que atiende uno de sus roles, como en ESS-5).
     * RN-HSD-05 · Lo confidencial (tipo o cola) solo lo ven el solicitante, el asignado y, con
     * helpdesk.tickets.confidential.view, los agentes de su cola (o todos, si no tiene cola).
     */
    public function scoped(Request $request, string $permission, string $userId, EffectivePermissions $permissions): Builder
    {
        $query = Ticket::query()->select('tickets.*');
        $scope = $permissions->scopeFor($permission);
        $roles = $this->roleIds($userId);
        $queues = $this->settings->queuesOf($userId);
        $none = ['00000000-0000-0000-0000-000000000000'];
        $mine = function (Builder $w) use ($userId, $roles, $scope, $queues, $none): void {
            $w->where('tickets.requester_user_id', $userId);
            if ($scope !== 'own') {
                $w->orWhere('tickets.assignee_user_id', $userId)
                    ->orWhereIn('tickets.ticket_queue_id', $queues === [] ? $none : $queues)
                    ->orWhere(function (Builder $u) use ($roles, $none): void {
                        $u->whereNull('tickets.assignee_user_id')->whereNull('tickets.ticket_queue_id')->whereIn('tickets.ticket_category_id', TicketCategory::query()->withTrashed()
                            ->whereIn('default_assignee_role_id', $roles === [] ? $none : $roles)->select('id'));
                    });
            }
        };
        if ($scope === 'own' || $scope === 'assigned') {
            $query->where($mine);
        } elseif ($scope !== 'organization') {
            $query->where(function (Builder $w) use ($mine, $request, $permission): void {
                $w->where($mine)->orWhere(function (Builder $e) use ($request, $permission): void {
                    $e->whereNotNull('tickets.employment_id');
                    $this->scope->applyEmployment($e, $request, $permission, 'tickets.employment_id');
                });
            });
        }
        $confidentialQueues = TicketQueue::query()->withTrashed()->where('is_confidential', true)->select('id');
        $confidentialCategories = TicketCategory::query()->withTrashed()->where('is_confidential', true)->select('id');
        $query->where(function (Builder $w) use ($userId, $permissions, $queues, $none, $confidentialQueues, $confidentialCategories): void {
            // Lo no confidencial (ni por tipo ni por cola), o lo propio, o lo asignado.
            $w->where(fn (Builder $n) => $n->whereNotIn('tickets.ticket_category_id', $confidentialCategories)
                ->where(fn (Builder $q) => $q->whereNull('tickets.ticket_queue_id')->orWhereNotIn('tickets.ticket_queue_id', $confidentialQueues)))
                ->orWhere('tickets.requester_user_id', $userId)->orWhere('tickets.assignee_user_id', $userId);
            if ($permissions->has(self::CONFIDENTIAL)) {
                $w->orWhere(fn (Builder $c) => $c->whereNull('tickets.ticket_queue_id')->orWhereIn('tickets.ticket_queue_id', $queues === [] ? $none : $queues)
                    ->orWhereNotIn('tickets.ticket_queue_id', $confidentialQueues));
            }
        });

        return $query;
    }

    /**
     * HSD-1 · La solicitud toma de su tipo la cola, la prioridad por defecto y el formulario (los datos pedidos se
     * validan aquí); HSD-3 fija sus plazos; HSD-4 la asigna por turno rotativo si la cola lo usa. RN-HSD-06 · Una
     * solicitud cerrada no se reabre: se crea una nueva enlazada (parent_ticket_id), del mismo solicitante.
     *
     * @param  array{category_id: string, subject: string, description?: string|null, priority?: string|null, form_data?: array<string, mixed>|null, parent_ticket_id?: string|null}  $data
     */
    public function create(array $data, string $userId, ?string $employmentId, ?UploadedFile $file): Ticket
    {
        $category = $this->categories->find($data['category_id']);
        if ($category->status !== 'active') {
            throw ValidationException::withMessages(['category_id' => [(string) trans('helpdesk.category_archived')]]);
        }
        if ($category->requires_attachment && $file === null) {
            throw ValidationException::withMessages(['file' => [(string) trans('helpdesk.attachment_required')]]);
        }
        $form = $this->validateForm($category, (array) ($data['form_data'] ?? []));
        $parent = null;
        if (($data['parent_ticket_id'] ?? null) !== null) {
            $parent = Ticket::query()->where('id', $data['parent_ticket_id'])->where('requester_user_id', $userId)->first();
            if (! $parent instanceof Ticket || $parent->status !== TicketStateMachine::CLOSED) {
                throw ValidationException::withMessages(['parent_ticket_id' => [(string) trans('helpdesk.parent_not_closed')]]);
            }
        }
        $withModule = $this->settings->moduleEnabled();
        $ticket = DB::transaction(function () use ($data, $userId, $employmentId, $file, $category, $form, $parent, $withModule): Ticket {
            $tenant = TenancyScope::requireTenant();
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['tickets:'.$tenant]);
            $n = Ticket::query()->withTrashed()->count() + 1;
            $queue = $withModule && $category->ticket_queue_id !== null
                ? TicketQueue::query()->where('id', $category->ticket_queue_id)->where('status', 'active')->first() : null;
            $t = new Ticket([
                'number' => 'SOL-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), 'ticket_category_id' => $category->id,
                'requester_user_id' => $userId, 'employment_id' => $employmentId, 'subject' => $data['subject'],
                'description' => $data['description'] ?? null, 'priority' => $data['priority'] ?? $category->default_priority, 'channel' => 'portal',
                'ticket_queue_id' => $queue?->id, 'form_data' => $form === [] ? null : $form, 'parent_ticket_id' => $parent?->id,
            ]);
            $t->created_at = now();
            $this->sla->schedule($t, $category);
            $t->save();
            $this->history($t, $userId, 'created', (string) ($data['description'] ?? ''), false, $file);
            $this->audit->record('ticket.created', 'ticket', $t->id, null, ['number' => $t->number, 'category_id' => $category->id, 'subject' => $t->subject, 'queue_id' => $t->ticket_queue_id, 'parent_ticket_id' => $t->parent_ticket_id]);
            if ($queue instanceof TicketQueue && $queue->assignment_mode === 'round_robin') {
                $this->roundRobin($t, $queue);
            }

            return $t;
        });
        $ticket->refresh();
        $this->notifyStaff($ticket, 'tickets.created');

        return $ticket;
    }

    /**
     * HSD-1 · Valida los datos del formulario del tipo: obligatorios, números, fechas, listas y casillas. Las claves
     * que el formulario no pide se descartan.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateForm(TicketCategory $category, array $input): array
    {
        $out = [];
        $errors = [];
        foreach ((array) ($category->form ?? []) as $field) {
            $field = (array) $field;
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $value = $input[$key] ?? null;
            $empty = $value === null || $value === '' || $value === [];
            if ($empty) {
                if ((bool) ($field['required'] ?? false)) {
                    $errors["form_data.$key"] = [(string) trans('helpdesk.form_field_required', ['field' => (string) ($field['label'] ?? $key)])];
                }

                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            $valid = match ($type) {
                'number' => is_numeric($value),
                'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false,
                'select' => is_string($value) && in_array($value, array_map('strval', (array) ($field['options'] ?? [])), true),
                'checkbox' => is_bool($value) || in_array($value, ['true', 'false', '1', '0', 1, 0], true),
                default => is_string($value) && mb_strlen($value) <= 2000,
            };
            if (! $valid) {
                $errors["form_data.$key"] = [(string) trans('helpdesk.form_field_invalid', ['field' => (string) ($field['label'] ?? $key)])];

                continue;
            }
            $out[$key] = $type === 'checkbox' ? in_array($value, [true, 'true', '1', 1], true) : ($type === 'number' ? $value + 0 : $value);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /** HSD-4 · Turno rotativo: el siguiente agente activo de la cola después del último asignado. */
    private function roundRobin(Ticket $t, TicketQueue $queue): void
    {
        $members = $this->settings->memberIds($queue->id);
        $members = array_values(array_filter($members, fn (string $id): bool => $id !== $t->requester_user_id));
        if ($members === []) {
            return;
        }
        $last = $queue->last_assigned_user_id === null ? false : array_search($queue->last_assigned_user_id, $members, true);
        $next = $members[$last === false ? 0 : ($last + 1) % count($members)];
        $t->assignee_user_id = $next;
        $t->save();
        $queue->last_assigned_user_id = $next;
        $queue->save();
        $this->history($t, null, 'assigned', (string) trans('helpdesk.round_robin_note', ['queue' => $queue->name]), false, null);
        $this->audit->record('ticket.assigned', 'ticket', $t->id, ['assignee_user_id' => null], ['assignee_user_id' => $next, 'mode' => 'round_robin']);
    }

    /**
     * Mensaje del solicitante o de RRHH. Si la solicitud espera información y responde el solicitante, vuelve a
     * «en atención» (ME-31 responder). Una cerrada no admite mensajes.
     */
    public function message(Ticket $t, string $userId, EffectivePermissions $permissions, string $body, bool $internal, ?UploadedFile $file, ?string $kbArticleId = null): TicketMessage
    {
        $isRequester = $t->requester_user_id === $userId;
        $staff = $permissions->has('helpdesk.tickets.update');
        abort_unless($isRequester || $staff || $t->assignee_user_id === $userId, 403);
        if (! $this->machine->isOpen($t->status) && $t->status !== TicketStateMachine::RESOLVED) {
            throw new InvalidTransitionException($t->status, $this->allowedActions($t, $userId, $permissions), (string) trans('helpdesk.closed_no_messages'));
        }
        if ($internal && (! $staff || $isRequester)) {
            throw ValidationException::withMessages(['is_internal_note' => [(string) trans('helpdesk.internal_not_allowed')]]);
        }
        // HSD-6 · El agente responde insertando un artículo: debe estar publicado y ser visible para el solicitante.
        $article = null;
        if ($kbArticleId !== null) {
            if ($isRequester || ! $staff) {
                throw ValidationException::withMessages(['kb_article_id' => [(string) trans('helpdesk.article_not_allowed')]]);
            }
            $article = $this->knowledgeArticle($kbArticleId, $t->requester_user_id);
            $body = rtrim($body)."\n\n".$article['title']."\n".$article['body'];
        }

        [$message, $notify] = DB::transaction(function () use ($t, $userId, $isRequester, $body, $internal, $file, $article): array {
            /** @var Ticket $locked */
            $locked = Ticket::query()->lockForUpdate()->findOrFail($t->id);
            $before = $locked->status;
            $event = 'comment';
            if ($isRequester && $locked->status === TicketStateMachine::WAITING_INFO) {
                $locked->status = $this->machine->getNextState($locked->status, 'reply');
                $event = 'replied';
                // RN-HSD-02 · Responde el solicitante: el reloj del SLA se reanuda.
                $this->sla->resume($locked);
            }
            if (! $isRequester && ! $internal && $locked->first_responded_at === null) {
                $locked->first_responded_at = now();
            }
            $locked->save();
            $m = $this->history($locked, $userId, $event, $body, $internal, $file);
            if ($article !== null) {
                $m->kb_article_id = $article['id'];
                $m->save();
                DB::table('ticket_article_links')->updateOrInsert(
                    ['tenant_id' => TenancyScope::requireTenant(), 'ticket_id' => $locked->id, 'kb_article_id' => $article['id']],
                    ['kind' => 'used_in_resolution', 'updated_at' => now(), 'created_at' => now()],
                );
            }
            $this->audit->record('ticket.message_added', 'ticket', $locked->id, ['status' => $before], ['status' => $locked->status, 'message_id' => $m->id, 'internal' => $internal]);
            $t->setRawAttributes($locked->getAttributes(), true);

            return [$m, $internal ? null : ($isRequester ? 'staff' : 'requester')];
        });
        if ($notify === 'staff') {
            $this->notifyStaff($t, 'tickets.replied');
        } elseif ($notify === 'requester') {
            $this->notifyRequester($t);
        }

        return $message;
    }

    /**
     * Transición explícita (regla 3). assign toma la solicitud para quien actúa o la asigna (o reasigna) a otro
     * usuario; con cola, el asignado debe ser agente de la cola. RN-HSD-07 · Nadie atiende su propia solicitud.
     * RN-HSD-02 · Pedir información detiene el reloj del SLA. HSD-7 · Al cerrarse se pide la valoración.
     */
    public function transition(Ticket $t, string $action, string $userId, EffectivePermissions $permissions, ?string $note, ?string $assigneeId = null): Ticket
    {
        if (! in_array($action, $this->allowedActions($t, $userId, $permissions, false), true)) {
            throw new InvalidTransitionException($t->status, $this->allowedActions($t, $userId, $permissions), (string) trans('helpdesk.invalid_transition'));
        }
        if ($action === 'request_info' && ($note === null || trim($note) === '')) {
            throw ValidationException::withMessages(['message' => [(string) trans('helpdesk.message_required')]]);
        }
        if ($assigneeId !== null && ! DB::table('users')->where('id', $assigneeId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['assignee_user_id' => [(string) trans('helpdesk.assignee_unknown')]]);
        }
        if ($action === 'assign') {
            $target = $assigneeId ?? $userId;
            if ($target === $t->requester_user_id) {
                throw ValidationException::withMessages(['assignee_user_id' => [(string) trans('helpdesk.own_request')]]);
            }
            $members = $t->ticket_queue_id === null ? [] : $this->settings->memberIds($t->ticket_queue_id);
            if ($members !== [] && ! in_array($target, $members, true)) {
                throw ValidationException::withMessages(['assignee_user_id' => [(string) trans('helpdesk.assignee_not_in_queue')]]);
            }
        }

        $closed = false;
        DB::transaction(function () use ($t, $action, $userId, $note, $assigneeId, &$closed): void {
            /** @var Ticket $locked */
            $locked = Ticket::query()->lockForUpdate()->findOrFail($t->id);
            $before = $locked->only(['status', 'assignee_user_id']);
            $locked->status = $this->machine->getNextState($locked->status, $action);
            if ($action === 'assign') {
                $locked->assignee_user_id = $assigneeId ?? $userId;
                $locked->first_responded_at ??= now();
            }
            if ($action === 'request_info') {
                $locked->first_responded_at ??= now();
                $this->sla->pause($locked);
            }
            if ($action === 'resolve') {
                $locked->resolved_at = now();
                $locked->assignee_user_id ??= $userId;
                $locked->first_responded_at ??= now();
            }
            if ($action === 'reopen') {
                $locked->resolved_at = null;
            }
            if ($action === 'close') {
                $locked->closed_at = now();
                $locked->sla_paused_at = null;
                $locked->satisfaction_requested_at = now();
                $closed = true;
            }
            $locked->save();
            $this->history($locked, $userId, self::ACTIONS[$action][1], (string) ($note ?? ''), false, null);
            $this->audit->record('ticket.'.self::ACTIONS[$action][1], 'ticket', $locked->id, $before, $locked->only(['status', 'assignee_user_id']));
            if ($closed) {
                $this->outbox->record(DomainEventTypes::TICKET_CLOSED, 'ticket', $locked->id, ['ticket_id' => $locked->id, 'reason' => $locked->requester_user_id === $userId ? 'requester' : 'staff']);
            }
            $t->setRawAttributes($locked->getAttributes(), true);
        });

        if ($closed) {
            // HSD-7 · La encuesta de satisfacción se envía al cerrar.
            $this->notifier->notify('tickets.satisfaction', [$t->requester_user_id], ['number' => $t->number, 'subject' => $t->subject], 'ticket', $t->id);
        }
        if ($t->requester_user_id !== $userId) {
            $this->notifyRequester($t);
        } elseif ($action === 'reopen') {
            $this->notifyStaff($t, 'tickets.replied');
        }

        return $t;
    }

    /**
     * HSD-2 · Cierre automático (RN-HSD-03: «esperando información» sin respuesta; RN-HSD-06: «resuelto» sin
     * reapertura dentro del plazo). Lo ejecuta el sistema: no lleva autor y avisa al solicitante.
     */
    public function systemClose(Ticket $t, string $reason): void
    {
        if (! in_array('close', $this->machine->allowedActions($t->status), true)) {
            return;
        }
        DB::transaction(function () use ($t, $reason): void {
            /** @var Ticket $locked */
            $locked = Ticket::query()->lockForUpdate()->findOrFail($t->id);
            if (! in_array('close', $this->machine->allowedActions($locked->status), true)) {
                return;
            }
            $before = $locked->only(['status']);
            $locked->status = $this->machine->getNextState($locked->status, 'close');
            $locked->closed_at = now();
            $locked->sla_paused_at = null;
            $locked->satisfaction_requested_at = now();
            $locked->save();
            $this->history($locked, null, 'closed', (string) trans('helpdesk.auto_closed_'.$reason), false, null);
            $this->audit->record('ticket.closed', 'ticket', $locked->id, $before, ['status' => $locked->status, 'reason' => $reason]);
            $this->outbox->record(DomainEventTypes::TICKET_CLOSED, 'ticket', $locked->id, ['ticket_id' => $locked->id, 'reason' => $reason]);
            $t->setRawAttributes($locked->getAttributes(), true);
        });
        if ($t->status === TicketStateMachine::CLOSED) {
            $this->notifier->notify('tickets.auto_closed', [$t->requester_user_id], ['number' => $t->number, 'subject' => $t->subject], 'ticket', $t->id);
            $this->notifier->notify('tickets.satisfaction', [$t->requester_user_id], ['number' => $t->number, 'subject' => $t->subject], 'ticket', $t->id);
        }
    }

    /**
     * HSD-4 · Mover la solicitud a otra cola (queda en el historial); la asignación se libera si el asignado no es
     * agente de la nueva cola y, con turno rotativo, se reasigna.
     */
    public function moveQueue(Ticket $t, string $queueId, string $userId, ?string $reason): Ticket
    {
        $queue = $this->settings->queue($queueId);
        if ($queue->status !== 'active') {
            throw ValidationException::withMessages(['ticket_queue_id' => [(string) trans('helpdesk.queue_archived')]]);
        }
        if (! $this->machine->isOpen($t->status)) {
            throw new InvalidTransitionException($t->status, [], (string) trans('helpdesk.invalid_transition'));
        }
        DB::transaction(function () use ($t, $queue, $userId, $reason): void {
            /** @var Ticket $locked */
            $locked = Ticket::query()->lockForUpdate()->findOrFail($t->id);
            $before = $locked->only(['ticket_queue_id', 'assignee_user_id']);
            $locked->ticket_queue_id = $queue->id;
            $members = $this->settings->memberIds($queue->id);
            if ($locked->assignee_user_id !== null && $members !== [] && ! in_array($locked->assignee_user_id, $members, true)) {
                $locked->assignee_user_id = null;
            }
            $locked->save();
            $this->history($locked, $userId, 'queue_changed', trim((string) trans('helpdesk.moved_to_queue', ['queue' => $queue->name]).' '.($reason ?? '')), true, null);
            $this->audit->record('ticket.queue_changed', 'ticket', $locked->id, $before, $locked->only(['ticket_queue_id', 'assignee_user_id']));
            if ($locked->assignee_user_id === null && $queue->assignment_mode === 'round_robin') {
                $this->roundRobin($locked, $queue);
            }
            $t->setRawAttributes($locked->getAttributes(), true);
        });

        return $t;
    }

    /** HSD-7 · El solicitante valora la atención de su solicitud cerrada o resuelta (una sola vez). */
    public function rate(Ticket $t, string $userId, int $rating, ?string $comment): Ticket
    {
        abort_unless($t->requester_user_id === $userId, 403);
        if (! in_array($t->status, [TicketStateMachine::RESOLVED, TicketStateMachine::CLOSED], true)) {
            throw new InvalidTransitionException($t->status, [], (string) trans('helpdesk.rate_not_closed'));
        }
        if ($t->satisfaction_rated_at !== null) {
            throw new InvalidTransitionException($t->status, [], (string) trans('helpdesk.already_rated'));
        }
        DB::transaction(function () use ($t, $userId, $rating, $comment): void {
            $t->satisfaction_rating = $rating;
            $t->satisfaction_comment = $comment;
            $t->satisfaction_rated_at = now();
            $t->save();
            $this->history($t, $userId, 'rated', (string) trans('helpdesk.rated_note', ['rating' => $rating]), true, null);
            $this->audit->record('ticket.rated', 'ticket', $t->id, null, ['rating' => $rating]);
            $this->outbox->record(DomainEventTypes::TICKET_RATED, 'ticket', $t->id, ['ticket_id' => $t->id, 'rating' => $rating]);
        });

        return $t;
    }

    /** HSD-3 · Recalcula los plazos al cambiar el tipo o la prioridad (desde la creación, descontando las pausas). */
    public function reschedule(Ticket $t): void
    {
        $category = TicketCategory::query()->withTrashed()->find($t->ticket_category_id);
        if ($category instanceof TicketCategory) {
            $this->sla->schedule($t, $category);
        }
    }

    /**
     * HSD-6 · Un artículo de la organización publicado y visible para el solicitante.
     *
     * @return array{id: string, title: string, body: string}
     */
    private function knowledgeArticle(string $id, string $requesterId): array
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        foreach ($this->knowledge->visibleTo($requesterId) as $a) {
            if ($a['id'] === $id) {
                return ['id' => $a['id'], 'title' => $a['title'], 'body' => $a['body']];
            }
        }
        throw ValidationException::withMessages(['kb_article_id' => [(string) trans('helpdesk.article_not_visible')]]);
    }

    /**
     * Acciones que el usuario puede ejecutar ahora (con su permiso y su alcance sobre la solicitud).
     *
     * @return list<string>
     */
    public function allowedActions(Ticket $t, string $userId, EffectivePermissions $permissions, bool $apiNames = true): array
    {
        $out = [];
        foreach ($this->machine->allowedActions($t->status) as $action) {
            if (! isset(self::ACTIONS[$action])) {
                continue;
            }
            $permission = self::ACTIONS[$action][0];
            if (! $permissions->has($permission)) {
                continue;
            }
            if ($permissions->scopeFor($permission) === 'own' && $t->requester_user_id !== $userId) {
                continue;
            }
            // El solicitante cierra o reabre lo suyo; tomar, pedir información y resolver son de RRHH.
            // RN-HSD-07 · Ni con permiso de RRHH se atiende la propia solicitud.
            if (in_array($action, ['assign', 'request_info', 'resolve'], true) && $t->requester_user_id === $userId) {
                continue;
            }
            $out[] = $apiNames ? self::ACTIONS[$action][2] : $action;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Ticket $t, string $userId, EffectivePermissions $permissions, bool $withMessages): array
    {
        $category = TicketCategory::query()->withTrashed()->find($t->ticket_category_id);
        $names = DB::table('users')->whereIn('id', array_filter([$t->requester_user_id, $t->assignee_user_id]))->pluck('display_name', 'id');
        $person = $t->employment_id === null ? null : DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('e.id', $t->employment_id)->first(['p.first_names', 'p.preferred_name', 'p.paternal_surname']);
        $open = $this->machine->isOpen($t->status);
        $out = [
            'id' => $t->id, 'number' => $t->number,
            'category_id' => $t->ticket_category_id, 'category_name' => $category instanceof TicketCategory ? $this->categories->name($category) : null,
            'employment_id' => $t->employment_id,
            'person_name' => $person === null ? null : trim(($person->preferred_name ?: $person->first_names).' '.$person->paternal_surname),
            'requester_user_id' => $t->requester_user_id, 'requester_name' => $names[$t->requester_user_id] ?? null,
            'subject' => $t->subject, 'description' => $t->description, 'status' => $t->status, 'priority' => $t->priority,
            'assignee_user_id' => $t->assignee_user_id, 'assignee_name' => $t->assignee_user_id === null ? null : ($names[$t->assignee_user_id] ?? null),
            'assignee_role_id' => $category instanceof TicketCategory ? $category->default_assignee_role_id : null,
            'first_response_due_at' => $t->first_response_due_at?->toIso8601String(), 'resolution_due_at' => $t->resolution_due_at?->toIso8601String(),
            'first_responded_at' => $t->first_responded_at?->toIso8601String(), 'resolved_at' => $t->resolved_at?->toIso8601String(),
            'closed_at' => $t->closed_at?->toIso8601String(),
            'overdue' => $open && $t->status !== TicketStateMachine::WAITING_INFO && $t->resolution_due_at !== null && $t->resolution_due_at->isPast(),
            'channel' => $t->channel,
            'allowed_actions' => $this->allowedActions($t, $userId, $permissions),
            'can_message' => ($open || $t->status === TicketStateMachine::RESOLVED)
                && ($t->requester_user_id === $userId || $t->assignee_user_id === $userId || $permissions->has('helpdesk.tickets.update')),
            'version' => $t->lock_version,
            'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String(),
            // HSD-1 · HSD-3 · HSD-4 · HSD-7
            'queue_id' => $t->ticket_queue_id,
            'queue_name' => $t->ticket_queue_id === null ? null : TicketQueue::query()->withTrashed()->where('id', $t->ticket_queue_id)->value('name'),
            'is_confidential' => $category instanceof TicketCategory && $category->is_confidential
                || ($t->ticket_queue_id !== null && (bool) TicketQueue::query()->withTrashed()->where('id', $t->ticket_queue_id)->value('is_confidential')),
            'form_data' => $this->presentForm($category, $t->form_data),
            'sla_state' => $this->sla->state($t),
            'sla_paused' => $t->sla_paused_at !== null,
            'first_response_breached' => $t->first_response_breached, 'resolution_breached' => $t->resolution_breached,
            'escalated_at' => $t->escalated_at?->toIso8601String(),
            'satisfaction_rating' => $t->satisfaction_rating, 'satisfaction_comment' => $t->satisfaction_comment,
            'satisfaction_rated_at' => $t->satisfaction_rated_at?->toIso8601String(),
            'can_rate' => $t->requester_user_id === $userId && $t->satisfaction_rated_at === null
                && in_array($t->status, [TicketStateMachine::RESOLVED, TicketStateMachine::CLOSED], true),
            'can_follow_up' => $t->requester_user_id === $userId && $t->status === TicketStateMachine::CLOSED,
            'parent_ticket_id' => $t->parent_ticket_id,
            'parent_number' => $t->parent_ticket_id === null ? null : Ticket::query()->withTrashed()->where('id', $t->parent_ticket_id)->value('number'),
        ];
        if ($withMessages) {
            $out['articles'] = DB::table('ticket_article_links as l')->join('kb_articles as a', 'a.id', '=', 'l.kb_article_id')
                ->where('l.ticket_id', $t->id)->whereNull('a.deleted_at')->orderBy('l.created_at')
                ->get(['a.id', 'a.title', 'l.kind'])->map(fn ($a): array => ['id' => (string) $a->id, 'title' => (string) $a->title, 'kind' => (string) $a->kind])->values()->all();
            $out['follow_ups'] = Ticket::query()->where('parent_ticket_id', $t->id)->orderBy('created_at')->get(['id', 'number', 'status'])
                ->map(fn (Ticket $c): array => ['id' => $c->id, 'number' => $c->number, 'status' => $c->status])->values()->all();
        }
        if ($withMessages) {
            $showInternal = $permissions->has('helpdesk.tickets.update') && $t->requester_user_id !== $userId;
            $messages = TicketMessage::query()->where('ticket_id', $t->id)->when(! $showInternal, fn ($q) => $q->where('is_internal_note', false))
                ->orderBy('created_at')->orderBy('id')->get();
            $authors = DB::table('users')->whereIn('id', $messages->pluck('author_user_id')->filter()->unique()->all())->pluck('display_name', 'id');
            $out['messages'] = $messages->map(fn (TicketMessage $m) => [
                'id' => $m->id, 'event' => $m->event, 'body' => $m->body, 'is_internal_note' => $m->is_internal_note, 'via' => $m->via,
                'author_user_id' => $m->author_user_id, 'author_name' => $m->author_user_id === null ? null : ($authors[$m->author_user_id] ?? null),
                'mine' => $m->author_user_id === $userId,
                'has_file' => $m->stored_file_id !== null, 'file_name' => $m->file_name, 'created_at' => $m->created_at?->toIso8601String(),
                'kb_article_id' => $m->kb_article_id,
            ])->values()->all();
        }

        return $out;
    }

    /**
     * Adjunto de un mensaje visible para el usuario (la descarga queda registrada).
     *
     * @return array{name: string, mime: string, contents: string}
     */
    public function attachment(Ticket $t, string $messageId, string $userId, EffectivePermissions $permissions): array
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $messageId) === 1, 404);
        $showInternal = $permissions->has('helpdesk.tickets.update') && $t->requester_user_id !== $userId;
        $m = TicketMessage::query()->where('ticket_id', $t->id)->where('id', $messageId)->whereNotNull('stored_file_id')
            ->when(! $showInternal, fn ($q) => $q->where('is_internal_note', false))->first();
        abort_unless($m instanceof TicketMessage && $m->stored_file_id !== null, 404);

        return $this->files->contentsForDownload($m->stored_file_id, null, $userId);
    }

    /**
     * Datos del formulario con la etiqueta de cada campo, en el orden del formulario del tipo.
     *
     * @param  array<string, mixed>|null  $data
     * @return list<array{key: string, label: string, value: mixed}>
     */
    private function presentForm(?TicketCategory $category, ?array $data): array
    {
        if ($data === null || $data === []) {
            return [];
        }
        $labels = [];
        foreach ((array) ($category->form ?? []) as $f) {
            $f = (array) $f;
            $labels[(string) ($f['key'] ?? '')] = (string) ($f['label'] ?? $f['key'] ?? '');
        }
        // En el orden del formulario del tipo (jsonb no conserva el orden de las claves); lo que ya no está en el formulario, al final.
        $out = [];
        foreach (array_keys($labels + $data) as $key) {
            if (array_key_exists($key, $data)) {
                $out[] = ['key' => (string) $key, 'label' => $labels[$key] ?? (string) $key, 'value' => $data[$key]];
            }
        }

        return $out;
    }

    private function history(Ticket $t, ?string $userId, string $event, string $body, bool $internal, ?UploadedFile $file): TicketMessage
    {
        $stored = $file === null ? null : $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL);

        return TicketMessage::create([
            'ticket_id' => $t->id, 'author_user_id' => $userId, 'body' => $body, 'is_internal_note' => $internal,
            'via' => $event === 'comment' || $event === 'created' || $event === 'replied' ? 'portal' : 'system', 'event' => $event,
            'stored_file_id' => $stored?->id, 'file_name' => $stored === null ? null : (string) $stored->original_name,
        ]);
    }

    /** @return list<string> */
    private function roleIds(string $userId): array
    {
        $today = LocalDate::string();

        return array_values(DB::table('user_roles')->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->pluck('role_id')->map(fn ($id) => (string) $id)->all());
    }

    /** A quien atiende: el asignado o, si no hay, los usuarios del rol del tipo de solicitud. */
    private function notifyStaff(Ticket $t, string $category): void
    {
        $recipients = [];
        if ($t->assignee_user_id !== null) {
            $recipients = [$t->assignee_user_id];
        } else {
            $role = TicketCategory::query()->withTrashed()->where('id', $t->ticket_category_id)->value('default_assignee_role_id');
            $role ??= DB::table('roles')->where('system_role_code', 'rrhh')->whereNull('deleted_at')->value('id');
            if (is_string($role)) {
                $recipients = $this->notifier->usersWithRole($role);
            }
        }
        $recipients = array_values(array_diff($recipients, [$t->requester_user_id]));
        if ($recipients === []) {
            return;
        }
        $category_ = TicketCategory::query()->withTrashed()->find($t->ticket_category_id);
        $requester = (string) (DB::table('users')->where('id', $t->requester_user_id)->value('display_name') ?? '');
        $this->notifier->notify($category, $recipients, [
            'number' => $t->number, 'subject' => $t->subject, 'employee' => $requester,
            'category' => $category_ instanceof TicketCategory ? $this->categories->name($category_) : '',
        ], 'ticket', $t->id);
    }

    private function notifyRequester(Ticket $t): void
    {
        $this->notifier->notify('tickets.updated', [$t->requester_user_id], [
            'number' => $t->number, 'subject' => $t->subject, 'status' => (string) trans('helpdesk.statuses.'.$t->status),
        ], 'ticket', $t->id);
    }
}
