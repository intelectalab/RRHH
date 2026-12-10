<?php

namespace App\Modules\Helpdesk\Http\Controllers;

use App\Modules\Helpdesk\Application\HelpdeskKnowledge;
use App\Modules\Helpdesk\Application\HelpdeskReports;
use App\Modules\Helpdesk\Application\HelpdeskSettings;
use App\Modules\Helpdesk\Application\TicketService;
use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicy;
use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use App\Modules\Helpdesk\Infrastructure\Models\TicketResponseTemplate;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * HSD-3 a HSD-7 · Mesa de ayuda de RRHH (módulo helpdesk): colas, SLA, respuestas predefinidas, movimiento entre
 * colas, base de conocimiento para el solicitante y el agente, valoración y reportes.
 */
final class HelpdeskController
{
    public function __construct(
        private readonly HelpdeskSettings $settings,
        private readonly TicketService $tickets,
        private readonly HelpdeskKnowledge $knowledge,
        private readonly HelpdeskReports $reports,
    ) {}

    // ── Colas (HSD-4) ───────────────────────────────────────────────────────

    public function queues(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $archived = in_array((string) $request->query('include_archived', 'false'), ['true', '1'], true) && $this->permissions($request)->has('helpdesk.settings.update');
        $rows = $this->settings->queues($archived);
        if (($q = $request->query('q')) !== null) {
            $rows = array_values(array_filter($rows, fn (TicketQueue $x): bool => str_contains(mb_strtolower($x->name), mb_strtolower((string) $q))));
        }

        return response()->json(['data' => array_map(fn (TicketQueue $x) => $this->settings->presentQueue($x), $rows)]);
    }

    public function storeQueue(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $data = $request->validate(['name' => ['required', 'string', 'max:120']] + $this->queueRules());

        return response()->json(['data' => $this->settings->presentQueue($this->settings->saveQueue(null, $data))], 201);
    }

    public function updateQueue(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $queue = $this->settings->queue($id);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:120'], 'status' => ['sometimes', Rule::in(['active', 'archived'])]] + $this->queueRules());

        return response()->json(['data' => $this->settings->presentQueue($this->settings->saveQueue($queue, $data))]);
    }

    // ── Políticas de SLA (HSD-3) ────────────────────────────────────────────

    public function policies(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $rows = $this->settings->policies(in_array((string) $request->query('include_archived', 'false'), ['true', '1'], true));
        if (($q = $request->query('q')) !== null) {
            $rows = array_values(array_filter($rows, fn (SlaPolicy $x): bool => str_contains(mb_strtolower($x->name), mb_strtolower((string) $q))));
        }

        return response()->json(['data' => array_map(fn (SlaPolicy $p) => $this->settings->presentPolicy($p), $rows)]);
    }

    public function storePolicy(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $data = $request->validate(['name' => ['required', 'string', 'max:120']] + $this->policyRules());

        return response()->json(['data' => $this->settings->presentPolicy($this->settings->savePolicy(null, $data))], 201);
    }

    public function updatePolicy(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $policy = $this->settings->policy($id);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:120'], 'status' => ['sometimes', Rule::in(['active', 'archived'])]] + $this->policyRules());

        return response()->json(['data' => $this->settings->presentPolicy($this->settings->savePolicy($policy, $data))]);
    }

    // ── Respuestas predefinidas (HSD-4) ─────────────────────────────────────

    public function templates(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $permissions = $this->permissions($request);
        $all = $permissions->has('helpdesk.settings.update');
        $rows = $this->settings->templates($all ? null : $this->settings->queuesOf($this->userId($request)), $all && in_array((string) $request->query('include_archived', 'false'), ['true', '1'], true));
        if (($q = $request->query('q')) !== null) {
            $rows = array_values(array_filter($rows, fn (TicketResponseTemplate $x): bool => str_contains(mb_strtolower($x->name), mb_strtolower((string) $q))));
        }

        return response()->json(['data' => array_map(fn (TicketResponseTemplate $t) => $this->settings->presentTemplate($t), $rows)]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'body' => ['required', 'string', 'max:5000']] + $this->templateRules());

        return response()->json(['data' => $this->settings->presentTemplate($this->settings->saveTemplate(null, $data))], 201);
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $template = $this->settings->template($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'], 'body' => ['sometimes', 'string', 'max:5000'], 'status' => ['sometimes', Rule::in(['active', 'archived'])],
        ] + $this->templateRules());

        return response()->json(['data' => $this->settings->presentTemplate($this->settings->saveTemplate($template, $data))]);
    }

    // ── Acciones sobre una solicitud ────────────────────────────────────────

    /** HSD-4 · Mover a otra cola (queda en el historial). */
    public function move(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $t = $this->find($request, $id);
        $data = $request->validate(['ticket_queue_id' => ['required', 'uuid'], 'reason' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $userId = $this->userId($request);

        return response()->json(['data' => $this->tickets->present($this->tickets->moveQueue($t, $data['ticket_queue_id'], $userId, $data['reason'] ?? null), $userId, $this->permissions($request), true)]);
    }

    /** HSD-7 · Valoración del solicitante. */
    public function rate(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $t = $this->find($request, $id);
        $data = $request->validate(['rating' => ['required', 'integer', 'min:1', 'max:5'], 'comment' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $userId = $this->userId($request);

        return response()->json(['data' => $this->tickets->present($this->tickets->rate($t, $userId, (int) $data['rating'], $data['comment'] ?? null), $userId, $this->permissions($request), true)]);
    }

    /** HSD-6 · Enlazar artículos usados para resolver (visibles para el solicitante). */
    public function linkArticles(Request $request, string $id): JsonResponse
    {
        $this->settings->requireModule();
        $t = $this->find($request, $id);
        $data = $request->validate(['kb_article_ids' => ['required', 'array', 'min:1', 'max:10'], 'kb_article_ids.*' => ['uuid']]);
        $userId = $this->userId($request);
        if ($t->requester_user_id === $userId) {
            throw new AyniException('forbidden', 403, (string) trans('helpdesk.own_request'));
        }
        $this->knowledge->link($t, array_values(array_map('strval', $data['kb_article_ids'])), 'used_in_resolution', $userId);

        return response()->json(['data' => $this->tickets->present($t, $userId, $this->permissions($request), true)], 201);
    }

    // ── Base de conocimiento (HSD-6) ────────────────────────────────────────

    public function knowledgeSearch(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:200'], 'category_id' => ['sometimes', 'nullable', 'uuid'], 'for_ticket_id' => ['sometimes', 'nullable', 'uuid']]);
        $userId = $this->userId($request);
        // Un agente que va a responder busca entre lo que el solicitante puede ver.
        $audience = $userId;
        if (($data['for_ticket_id'] ?? null) !== null) {
            $audience = $this->find($request, (string) $data['for_ticket_id'])->requester_user_id;
        }

        return response()->json(['data' => $this->knowledge->search($audience, (string) ($data['q'] ?? ''), $data['category_id'] ?? null, 30)]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $data = $request->validate(['subject' => ['required', 'string', 'max:200']]);

        return response()->json(['data' => $this->knowledge->suggest($this->userId($request), $data['subject'])]);
    }

    // ── Reportes (HSD-7) y carga por agente (HSD-4) ─────────────────────────

    public function report(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        if ($this->permissions($request)->scopeFor('helpdesk.tickets.view') !== 'organization') {
            throw new AyniException('forbidden', 403, (string) trans('helpdesk.report_scope'));
        }
        $data = $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'queue_id' => ['sometimes', 'nullable', 'uuid'], 'category_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return response()->json(['data' => $this->reports->summary($data)]);
    }

    public function workload(Request $request): JsonResponse
    {
        $this->settings->requireModule();
        $permissions = $this->permissions($request);
        $queues = $permissions->scopeFor('helpdesk.tickets.assign') === 'organization' ? null : $this->settings->queuesOf($this->userId($request));

        return response()->json(['data' => $this->reports->workload($queues)]);
    }

    // ── Apoyo ───────────────────────────────────────────────────────────────

    /** @return array<string, list<mixed>> */
    private function queueRules(): array
    {
        return [
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'assignment_mode' => ['sometimes', Rule::in(['manual', 'round_robin'])],
            'supervisor_user_id' => ['sometimes', 'nullable', 'uuid'],
            'is_confidential' => ['sometimes', 'boolean'],
            'member_user_ids' => ['sometimes', 'array', 'max:200'],
            'member_user_ids.*' => ['uuid'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function policyRules(): array
    {
        return [
            'first_response_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2000'],
            'resolution_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'business_hours_only' => ['sometimes', 'boolean'],
            'warn_before_pct' => ['sometimes', 'integer', 'min:10', 'max:99'],
            'targets' => ['sometimes', 'array', 'max:4'],
            'targets.*.priority' => ['required_with:targets', 'string'],
            'targets.*.first_response_hours' => ['required_with:targets', 'integer', 'min:1', 'max:2000'],
            'targets.*.resolution_hours' => ['required_with:targets', 'integer', 'min:1', 'max:5000'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function templateRules(): array
    {
        return ['ticket_queue_id' => ['sometimes', 'nullable', 'uuid'], 'kb_article_id' => ['sometimes', 'nullable', 'uuid']];
    }

    private function find(Request $request, string $id): Ticket
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $t = $this->tickets->scoped($request, 'helpdesk.tickets.view', $this->userId($request), $this->permissions($request))->where('tickets.id', $id)->first();
        abort_unless($t instanceof Ticket, 404);

        return $t;
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }

    private function userId(Request $request): string
    {
        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 401);

        return (string) $user->getAuthIdentifier();
    }
}
