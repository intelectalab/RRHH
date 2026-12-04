<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Application\Web\DemoScheduling;
use App\Modules\Platform\Application\Web\LeadPipeline;
use App\Modules\Platform\Application\Web\SiteLeads;
use App\Modules\Platform\Domain\Web\WebLeadStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WEB-5 a WEB-7 · Consola → Sitio web: leads (con el paso en que quedó un registro a medias), demos agendadas y
 * cuántas empresas esperan cada módulo. WEB-13: responsable, estado por acción, notas e historial de cada lead.
 */
final class WebLeadController
{
    public function __construct(
        private readonly SiteLeads $leads,
        private readonly DemoScheduling $demos,
        private readonly LeadPipeline $pipeline,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.kind' => ['sometimes', 'nullable', Rule::in(['demo', 'contact', 'partner', 'newsletter', 'calculator', 'waitlist', 'signup'])],
            'filter.status' => ['sometimes', 'nullable', Rule::in(['new', 'contacted', 'qualified', 'converted', 'discarded'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->leads->list(
            $data['filter']['kind'] ?? null, $data['filter']['status'] ?? null, $data['q'] ?? null,
            (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25),
        ));
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->pipeline->show($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['notes' => ['present', 'nullable', 'string', 'max:5000']]);

        return response()->json(['data' => $this->pipeline->updateNotes($id, $data['notes'], $this->actor($request))]);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'platform_user_id' => ['present', 'nullable', 'string', 'max:64'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->pipeline->assign($id, $data['platform_user_id'], $data['note'] ?? null, $this->actor($request))]);
    }

    public function contact(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, WebLeadStateMachine::CONTACT);
    }

    public function qualify(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, WebLeadStateMachine::QUALIFY);
    }

    public function convert(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, WebLeadStateMachine::CONVERT);
    }

    public function discard(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, WebLeadStateMachine::DISCARD);
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, WebLeadStateMachine::REOPEN);
    }

    public function events(string $id): JsonResponse
    {
        return response()->json(['data' => $this->pipeline->events($id)]);
    }

    public function waitlist(): JsonResponse
    {
        return response()->json(['data' => $this->leads->waitlist()]);
    }

    public function demos(Request $request): JsonResponse
    {
        $data = $request->validate(['filter.status' => ['sometimes', 'nullable', Rule::in(['scheduled', 'rescheduled', 'cancelled', 'done', 'no_show'])]]);

        return response()->json($this->demos->list($data['filter']['status'] ?? null));
    }

    private function transition(Request $request, string $id, string $action): JsonResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->pipeline->transition($id, $action, $data['note'] ?? null, $this->actor($request))]);
    }

    private function actor(Request $request): PlatformUser
    {
        $user = $request->user('platform');
        abort_unless($user instanceof PlatformUser, 401);

        return $user;
    }
}
