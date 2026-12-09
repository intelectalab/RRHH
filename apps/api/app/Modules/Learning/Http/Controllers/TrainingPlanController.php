<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Application\LearningAccess;
use App\Modules\Learning\Application\TrainingPlans;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * LMS-7 · LMS-8 · Plan anual (esquema TrainingPlan) con sus partidas, sugerencias y comparativo; sesiones
 * presenciales o externas (esquema TrainingSession) con lista de asistencia y sustento.
 */
final class TrainingPlanController
{
    public function __construct(
        private readonly TrainingPlans $plans,
        private readonly LearningAccess $access,
        private readonly FileService $files,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:60'], 'filter.fiscal_year' => ['sometimes', 'integer']]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, ['draft', 'approved', 'in_progress', 'closed']) !== []) {
            throw new AyniException('invalid_filter', 400);
        }
        $rows = DB::table('training_plans')->whereNull('deleted_at')->when($statuses !== [], fn ($w) => $w->whereIn('status', $statuses))
            ->when(isset($input['filter']['fiscal_year']), fn ($w) => $w->where('fiscal_year', $input['filter']['fiscal_year']))
            ->orderByDesc('fiscal_year')->orderBy('name')->pluck('id')->map(fn ($id): array => $this->plans->view((string) $id))->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $id = $this->plans->create($this->planInput($request, true));

        return response()->json(['data' => $this->plans->view($id, true)], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->plans->view($id, true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->plans->row($id);
        $this->plans->update($id, $this->planInput($request, false));

        return response()->json(['data' => $this->plans->view($id, true)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $this->plans->approve($id, $this->access->userId($request));

        return response()->json(['data' => $this->plans->view($id, true)]);
    }

    public function close(string $id): JsonResponse
    {
        $this->plans->close($id);

        return response()->json(['data' => $this->plans->view($id, true)]);
    }

    public function addItem(Request $request, string $id): JsonResponse
    {
        $this->plans->row($id);
        $item = $this->plans->addItem($id, $this->itemInput($request, true));

        return response()->json(['data' => $this->plans->itemView($item)], 201);
    }

    public function updateItem(Request $request, string $id, string $itemId): JsonResponse
    {
        $this->plans->row($id);
        $this->plans->updateItem($id, $itemId, $this->itemInput($request, false));

        return response()->json(['data' => $this->plans->itemView($itemId)]);
    }

    public function cancelItem(Request $request, string $id, string $itemId): JsonResponse
    {
        $this->plans->row($id);
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->plans->cancelItem($id, $itemId, $input['reason'] ?? null);

        return response()->json(['data' => $this->plans->itemView($itemId)]);
    }

    public function suggestions(string $id): JsonResponse
    {
        return response()->json(['data' => $this->plans->suggestions($id)]);
    }

    public function comparison(string $id): JsonResponse
    {
        return response()->json(['data' => $this->plans->comparison($id)]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'in:scheduled,held,cancelled'], 'filter.course_id' => ['sometimes', 'uuid']]);
        $rows = DB::table('training_sessions')->whereNull('deleted_at')
            ->when(isset($input['filter']['status']), fn ($w) => $w->where('status', $input['filter']['status']))
            ->when(isset($input['filter']['course_id']), fn ($w) => $w->where('course_id', $input['filter']['course_id']))
            ->orderByDesc('starts_at')->limit(500)->pluck('id')->map(fn ($id): array => $this->plans->sessionView((string) $id))->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows)]]);
    }

    public function storeSession(Request $request): JsonResponse
    {
        $input = $request->validate([
            'course_id' => ['required', 'uuid'], 'training_plan_item_id' => ['sometimes', 'nullable', 'uuid'], 'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date'], 'site_id' => ['sometimes', 'nullable', 'uuid'], 'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'location_text' => ['sometimes', 'nullable', 'string', 'max:300'], 'meeting_url' => ['sometimes', 'nullable', 'url', 'max:2000'],
            'instructor_name' => ['sometimes', 'nullable', 'string', 'max:200'], 'training_provider_id' => ['sometimes', 'nullable', 'uuid'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'], 'cost' => ['sometimes', 'nullable', 'array'],
            'cost.amount' => ['required_with:cost', 'numeric', 'min:0'], 'cost.currency' => ['sometimes', 'string', 'size:3'], 'evidence_file_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $id = $this->plans->createSession($input);

        return response()->json(['data' => $this->plans->sessionView($id, true)], 201);
    }

    public function showSession(string $id): JsonResponse
    {
        return response()->json(['data' => $this->plans->sessionView($id, true)]);
    }

    public function attendance(Request $request, string $id): JsonResponse
    {
        $this->plans->session($id);
        $input = $request->validate([
            'attendees' => ['required', 'array', 'min:1', 'max:2000'], 'attendees.*.employment_id' => ['required', 'uuid'],
            'attendees.*.attended' => ['required', 'boolean'], 'attendees.*.hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000'],
            'evidence_file_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        /** @var list<array{employment_id: string, attended: bool, hours?: string|int|float|null}> $attendees */
        $attendees = array_values($input['attendees']);
        $this->plans->attendance($id, $attendees, $input['evidence_file_id'] ?? null);

        return response()->json(['data' => $this->plans->sessionView($id, true)]);
    }

    /**
     * LMS-8 · Sustento de la sesión (lista firmada, fotos o acta) en multipart, campo file; solo mientras está programada.
     */
    public function evidence(Request $request, string $id): JsonResponse
    {
        $session = $this->plans->session($id);
        $request->validate(['file' => ['required', 'file']]);
        if ($session->status !== 'scheduled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.sessions.not_scheduled'));
        }
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $stored = $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), TenancyScope::requireTenant(), $this->access->userId($request));
        $this->plans->setEvidence($id, (string) $stored->getKey());

        return response()->json(['data' => $this->plans->sessionView($id, true)]);
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        $this->plans->hold($id, $this->access->userId($request));

        return response()->json(['data' => $this->plans->sessionView($id, true)]);
    }

    public function cancelSession(Request $request, string $id): JsonResponse
    {
        $this->plans->session($id);
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->plans->cancelSession($id, $input['reason'] ?? null);

        return response()->json(['data' => $this->plans->sessionView($id, true)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function planInput(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$req, 'string', 'max:200'], 'fiscal_year' => [$req, 'integer', 'min:2000', 'max:2100'], 'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
            'budget_amount' => ['sometimes', 'nullable', 'array'], 'budget_amount.amount' => ['required_with:budget_amount', 'numeric', 'min:0'],
            'budget_amount.currency' => ['sometimes', 'string', 'size:3'], 'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemInput(Request $request, bool $creating): array
    {
        $input = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'], 'course_id' => ['sometimes', 'nullable', 'uuid'], 'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'planned_participants' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'], 'planned_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'planned_cost' => ['sometimes', 'nullable', 'array'], 'planned_cost.amount' => ['required_with:planned_cost', 'numeric', 'min:0'],
            'planned_cost.currency' => ['sometimes', 'string', 'size:3'], 'training_provider_id' => ['sometimes', 'nullable', 'uuid'],
            'planned_month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'], 'result_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if ($creating && empty($input['title']) && empty($input['course_id'])) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.plans.item_title_required'));
        }

        return $input;
    }
}
