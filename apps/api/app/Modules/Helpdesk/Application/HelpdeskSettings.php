<?php

namespace App\Modules\Helpdesk\Application;

use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicy;
use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicyTarget;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueueMember;
use App\Modules\Helpdesk\Infrastructure\Models\TicketResponseTemplate;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\ModuleNotEnabledException;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HSD-3 · HSD-4 · Configuración de la mesa de ayuda (módulo comercial helpdesk; helpdesk.settings.update):
 *  - colas con sus agentes, modo de asignación (manual o turno rotativo), supervisor y confidencialidad;
 *  - políticas de SLA con plazos de primera respuesta y de resolución por prioridad, en horario hábil o corrido;
 *  - respuestas predefinidas, para todas las colas o para una.
 * Nada se borra: se archiva (status archived) y lo ya asignado conserva su referencia. Cada cambio queda auditado.
 */
final class HelpdeskSettings
{
    public const MODULE = 'helpdesk';

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public function __construct(
        private readonly ModuleGate $modules,
        private readonly AuditLogger $audit,
    ) {}

    /** Regla 10 · Las funciones de la mesa de ayuda exigen el módulo contratado (las solicitudes básicas de ESS-5 son core). */
    public function requireModule(): void
    {
        if ($this->modules->accessTo(self::MODULE) === ModuleGate::NONE) {
            throw new ModuleNotEnabledException(self::MODULE);
        }
    }

    public function moduleEnabled(): bool
    {
        return $this->modules->accessTo(self::MODULE) !== ModuleGate::NONE;
    }

    // ── Colas ───────────────────────────────────────────────────────────────

    /** @return list<TicketQueue> */
    public function queues(bool $includeArchived): array
    {
        /** @var list<TicketQueue> */
        return TicketQueue::query()->when(! $includeArchived, fn ($q) => $q->where('status', 'active'))->orderBy('name')->get()->all();
    }

    public function queue(string $id): TicketQueue
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = TicketQueue::query()->find($id);
        abort_unless($q instanceof TicketQueue, 404);

        return $q;
    }

    /**
     * @param  array<string, mixed>  $data  name, description, assignment_mode, supervisor_user_id, is_confidential, member_user_ids
     */
    public function saveQueue(?TicketQueue $queue, array $data): TicketQueue
    {
        $members = array_key_exists('member_user_ids', $data) ? array_values(array_unique(array_map('strval', (array) $data['member_user_ids']))) : null;
        unset($data['member_user_ids']);
        $this->validateUsers(array_values(array_filter([...($members ?? []), $data['supervisor_user_id'] ?? null], 'is_string')), $members === null ? 'supervisor_user_id' : 'member_user_ids');
        $exclude = $queue?->id;
        if (isset($data['name']) && TicketQueue::query()->where('name', $data['name'])->when($exclude !== null, fn ($q) => $q->where('id', '!=', $exclude))->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('helpdesk.queue_name_taken'));
        }

        return DB::transaction(function () use ($queue, $data, $members): TicketQueue {
            $before = $queue?->only(array_keys($data));
            $q = $queue ?? new TicketQueue;
            $q->fill($data);
            $q->save();
            $beforeMembers = $this->memberIds($q->id);
            if ($members !== null) {
                TicketQueueMember::query()->where('ticket_queue_id', $q->id)->whereNotIn('user_id', $members === [] ? ['00000000-0000-0000-0000-000000000000'] : $members)->update(['is_active' => false]);
                foreach ($members as $userId) {
                    $m = TicketQueueMember::query()->firstOrNew(['ticket_queue_id' => $q->id, 'user_id' => $userId]);
                    $m->is_active = true;
                    $m->save();
                }
            }
            $this->audit->record($queue === null ? 'ticket_queue.created' : 'ticket_queue.updated', 'ticket_queue', $q->id,
                $before === null ? null : $before + ['member_user_ids' => $beforeMembers],
                $q->only(array_keys($data)) + ['member_user_ids' => $this->memberIds($q->id)]);

            return $q;
        });
    }

    /** @return list<string> */
    public function memberIds(string $queueId): array
    {
        return array_values(TicketQueueMember::query()->where('ticket_queue_id', $queueId)->where('is_active', true)
            ->orderBy('created_at')->orderBy('id')->pluck('user_id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Colas activas a las que pertenece el usuario como agente.
     *
     * @return list<string>
     */
    public function queuesOf(string $userId): array
    {
        return array_values(TicketQueueMember::query()->where('user_id', $userId)->where('is_active', true)
            ->pluck('ticket_queue_id')->map(fn ($id): string => (string) $id)->all());
    }

    /** @return array<string, mixed> */
    public function presentQueue(TicketQueue $q): array
    {
        $members = $this->memberIds($q->id);
        $names = DB::table('users')->whereIn('id', array_filter([...$members, $q->supervisor_user_id]))->pluck('display_name', 'id');

        return [
            'id' => $q->id, 'name' => $q->name, 'description' => $q->description, 'assignment_mode' => $q->assignment_mode,
            'supervisor_user_id' => $q->supervisor_user_id, 'supervisor_name' => $q->supervisor_user_id === null ? null : ($names[$q->supervisor_user_id] ?? null),
            'is_confidential' => $q->is_confidential, 'status' => $q->status,
            'members' => array_map(fn (string $id): array => ['user_id' => $id, 'name' => $names[$id] ?? null], $members),
            'open_tickets' => DB::table('tickets')->where('ticket_queue_id', $q->id)->whereNull('deleted_at')->whereIn('status', ['new', 'in_progress', 'waiting_info'])->count(),
            'version' => $q->lock_version,
        ];
    }

    // ── Políticas de SLA ────────────────────────────────────────────────────

    /** @return list<SlaPolicy> */
    public function policies(bool $includeArchived): array
    {
        /** @var list<SlaPolicy> */
        return SlaPolicy::query()->when(! $includeArchived, fn ($q) => $q->where('status', 'active'))->orderBy('name')->get()->all();
    }

    public function policy(string $id): SlaPolicy
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $p = SlaPolicy::query()->find($id);
        abort_unless($p instanceof SlaPolicy, 404);

        return $p;
    }

    /**
     * @param  array<string, mixed>  $data  name, first_response_hours, resolution_hours, business_hours_only, warn_before_pct, status, targets[]
     */
    public function savePolicy(?SlaPolicy $policy, array $data): SlaPolicy
    {
        $targets = array_key_exists('targets', $data) ? (array) $data['targets'] : null;
        unset($data['targets']);
        $errors = [];
        foreach ($targets ?? [] as $i => $t) {
            $t = (array) $t;
            if (! in_array($t['priority'] ?? null, self::PRIORITIES, true)) {
                $errors["targets.$i.priority"] = [(string) trans('helpdesk.priority_invalid')];
            }
            if ((int) ($t['resolution_hours'] ?? 0) < (int) ($t['first_response_hours'] ?? 0)) {
                $errors["targets.$i.resolution_hours"] = [(string) trans('helpdesk.resolution_before_response')];
            }
        }
        if (isset($data['first_response_hours'], $data['resolution_hours']) && (int) $data['resolution_hours'] < (int) $data['first_response_hours']) {
            $errors['resolution_hours'] = [(string) trans('helpdesk.resolution_before_response')];
        }
        if ($targets !== null && count(array_unique(array_map(fn ($t) => (string) ((array) $t)['priority'], $targets))) !== count($targets)) {
            $errors['targets'] = [(string) trans('helpdesk.priority_repeated')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($policy, $data, $targets): SlaPolicy {
            $before = $policy === null ? null : $this->presentPolicy($policy);
            $p = $policy ?? new SlaPolicy;
            $p->fill($data);
            $p->save();
            if ($targets !== null) {
                SlaPolicyTarget::query()->where('sla_policy_id', $p->id)->delete();
                foreach ($targets as $t) {
                    $t = (array) $t;
                    SlaPolicyTarget::create([
                        'sla_policy_id' => $p->id, 'priority' => $t['priority'],
                        'first_response_hours' => (int) $t['first_response_hours'], 'resolution_hours' => (int) $t['resolution_hours'],
                    ]);
                }
            }
            $this->audit->record($policy === null ? 'sla_policy.created' : 'sla_policy.updated', 'sla_policy', $p->id, $before, $this->presentPolicy($p));

            return $p;
        });
    }

    /** @return array<string, mixed> */
    public function presentPolicy(SlaPolicy $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'first_response_hours' => $p->first_response_hours, 'resolution_hours' => $p->resolution_hours,
            'business_hours_only' => $p->business_hours_only, 'warn_before_pct' => $p->warn_before_pct, 'status' => $p->status,
            'targets' => SlaPolicyTarget::query()->where('sla_policy_id', $p->id)->get()
                ->sortBy(fn (SlaPolicyTarget $t) => array_search($t->priority, self::PRIORITIES, true))->values()
                ->map(fn (SlaPolicyTarget $t): array => ['priority' => $t->priority, 'first_response_hours' => $t->first_response_hours, 'resolution_hours' => $t->resolution_hours])->all(),
            'categories' => DB::table('ticket_categories')->where('sla_policy_id', $p->id)->whereNull('deleted_at')->count(),
        ];
    }

    // ── Respuestas predefinidas ─────────────────────────────────────────────

    /**
     * Respuestas activas visibles para un agente: las generales y las de sus colas (o todas, para quien configura).
     *
     * @param  list<string>|null  $queueIds
     * @return list<TicketResponseTemplate>
     */
    public function templates(?array $queueIds, bool $includeArchived): array
    {
        /** @var list<TicketResponseTemplate> */
        return TicketResponseTemplate::query()->when(! $includeArchived, fn ($q) => $q->where('status', 'active'))
            ->when($queueIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('ticket_queue_id')->orWhereIn('ticket_queue_id', $queueIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $queueIds)))
            ->orderBy('name')->get()->all();
    }

    public function template(string $id): TicketResponseTemplate
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $t = TicketResponseTemplate::query()->find($id);
        abort_unless($t instanceof TicketResponseTemplate, 404);

        return $t;
    }

    /** @param  array<string, mixed>  $data */
    public function saveTemplate(?TicketResponseTemplate $template, array $data): TicketResponseTemplate
    {
        if (isset($data['ticket_queue_id'])) {
            $this->queue((string) $data['ticket_queue_id']);
        }
        if (isset($data['kb_article_id']) && ! DB::table('kb_articles')->where('id', $data['kb_article_id'])->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['kb_article_id' => [(string) trans('helpdesk.article_unknown')]]);
        }

        return DB::transaction(function () use ($template, $data): TicketResponseTemplate {
            $before = $template?->only(array_keys($data));
            $t = $template ?? new TicketResponseTemplate;
            $t->fill($data);
            $t->save();
            $this->audit->record($template === null ? 'ticket_response_template.created' : 'ticket_response_template.updated', 'ticket_response_template', $t->id, $before, $t->only(array_keys($data)));

            return $t;
        });
    }

    /** @return array<string, mixed> */
    public function presentTemplate(TicketResponseTemplate $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'body' => $t->body, 'ticket_queue_id' => $t->ticket_queue_id,
            'ticket_queue_name' => $t->ticket_queue_id === null ? null : TicketQueue::query()->withTrashed()->where('id', $t->ticket_queue_id)->value('name'),
            'kb_article_id' => $t->kb_article_id, 'status' => $t->status,
        ];
    }

    /** @param  list<string>  $ids */
    private function validateUsers(array $ids, string $field): void
    {
        if ($ids === []) {
            return;
        }
        $valid = DB::table('users')->whereIn('id', $ids)->where('status', 'active')->whereNull('deleted_at')->count();
        if ($valid !== count(array_unique($ids))) {
            throw ValidationException::withMessages([$field => [(string) trans('helpdesk.assignee_unknown')]]);
        }
        TenancyScope::requireTenant();
    }
}
