<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Domain\Web\WebLeadStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * WEB-13 · Seguimiento comercial de los leads desde la consola: responsable, estado por acción (contactado,
 * calificado, convertido, descartado y retomado) y notas. Cada cambio deja una fila en el historial del lead
 * (web_lead_events, solo inserción) y en la auditoría de la consola.
 */
final class LeadPipeline
{
    public function __construct(
        private readonly WebLeadStateMachine $machine,
        private readonly SiteLeads $leads,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function assign(string $id, ?string $assigneeId, ?string $note, PlatformUser $actor): array
    {
        $lead = $this->find($id);
        if ($assigneeId !== null) {
            $ok = Str::isUuid($assigneeId) && DB::table('platform_users')->where('id', $assigneeId)->where('status', 'active')->whereNull('deleted_at')->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['platform_user_id' => [(string) trans('platform.web.lead_assignee_invalid')]]);
            }
        }
        DB::transaction(function () use ($lead, $assigneeId, $note, $actor): void {
            DB::table('web_leads')->where('id', $lead->id)->update(['assigned_platform_user_id' => $assigneeId]);
            $this->event((string) $lead->id, 'assign', null, null, $assigneeId, $note, $actor);
            $this->audit->record('web_lead.assigned', $actor, 'web_lead', (string) $lead->id,
                ['assigned_platform_user_id' => $lead->assigned_platform_user_id], ['assigned_platform_user_id' => $assigneeId]);
        });

        return $this->show((string) $lead->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $note, PlatformUser $actor): array
    {
        $lead = $this->find($id);
        $next = $this->machine->getNextState((string) $lead->status, $action);
        DB::transaction(function () use ($lead, $next, $action, $note, $actor): void {
            DB::table('web_leads')->where('id', $lead->id)->update(['status' => $next]);
            $this->event((string) $lead->id, $action, (string) $lead->status, $next, null, $note, $actor);
            $this->audit->record('web_lead.'.$action, $actor, 'web_lead', (string) $lead->id, ['status' => $lead->status], ['status' => $next]);
        });

        return $this->show((string) $lead->id);
    }

    /**
     * Solo las notas internas: el estado cambia por acción (regla 3) y el resto lo escribió la persona.
     *
     * @return array<string, mixed>
     */
    public function updateNotes(string $id, ?string $notes, PlatformUser $actor): array
    {
        $lead = $this->find($id);
        DB::transaction(function () use ($lead, $notes, $actor): void {
            DB::table('web_leads')->where('id', $lead->id)->update(['notes' => $notes]);
            $this->event((string) $lead->id, 'note', null, null, null, $notes, $actor);
            $this->audit->record('web_lead.updated', $actor, 'web_lead', (string) $lead->id, ['notes' => $lead->notes], ['notes' => $notes]);
        });

        return $this->show((string) $lead->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $lead = $this->leads->show($id);
        $row = $this->find($id);
        $lead['assigned_platform_user_id'] = $row->assigned_platform_user_id;
        $lead['assigned_name'] = $row->assigned_platform_user_id === null ? null
            : DB::table('platform_users')->where('id', $row->assigned_platform_user_id)->value('full_name');
        $lead['notes'] = $row->notes;
        $lead['allowed_actions'] = $this->machine->allowedActions((string) $row->status);

        return $lead;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(string $id): array
    {
        $lead = $this->find($id);
        $rows = DB::table('web_lead_events AS e')
            ->leftJoin('platform_users AS u', 'u.id', '=', 'e.platform_user_id')
            ->leftJoin('platform_users AS a', 'a.id', '=', 'e.assigned_platform_user_id')
            ->where('e.web_lead_id', $lead->id)->orderByDesc('e.occurred_at')->orderByDesc('e.id')
            ->get(['e.id', 'e.action', 'e.from_status', 'e.to_status', 'e.assigned_platform_user_id', 'a.full_name AS assigned_name', 'u.full_name AS actor_name', 'e.note', 'e.occurred_at']);

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id,
            'action' => (string) $r->action,
            'from_status' => $r->from_status,
            'to_status' => $r->to_status,
            'assigned_platform_user_id' => $r->assigned_platform_user_id,
            'assigned_name' => $r->assigned_name,
            'actor_name' => $r->actor_name,
            'note' => $r->note,
            'occurred_at' => (string) $r->occurred_at,
        ])->all());
    }

    private function event(string $leadId, string $action, ?string $from, ?string $to, ?string $assignee, ?string $note, PlatformUser $actor): void
    {
        DB::table('web_lead_events')->insert([
            'web_lead_id' => $leadId, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'assigned_platform_user_id' => $assignee, 'platform_user_id' => $actor->id, 'note' => $note,
            'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('web_leads')->where('id', $id)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }
}
