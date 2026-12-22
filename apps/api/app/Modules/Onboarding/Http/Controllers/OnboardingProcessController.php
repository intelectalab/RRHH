<?php

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Onboarding\Application\FollowUpService;
use App\Modules\Onboarding\Application\PreboardingService;
use App\Modules\Onboarding\Application\ProcessService;
use App\Modules\Onboarding\Domain\OnboardingProcessStateMachine;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingDocument;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * ONB-1 · ONB-2 · ONB-4 · Procesos de pre-ingreso y onboarding (esquema OnboardingProcess, ME-08).
 *
 * - Crear es registrar el pre-ingreso de un futuro colaborador (envía su enlace personal). El alta directa crea el
 *   proceso sola al registrarse el ingreso.
 * - RRHH revisa lo recibido (sección por sección y documento por documento) y confirma el alta.
 * - Pausar, reanudar, cerrar y cancelar son acciones (regla 3). Cada responsable completa sus tareas; omitir una
 *   tarea es de RRHH y lleva motivo.
 * - Alcance por empresa (regla 6): se aplica en la consulta.
 */
final class OnboardingProcessController
{
    private const STATUSES = ['preboarding', 'in_progress', 'paused', 'completed', 'cancelled'];

    public function __construct(
        private readonly ProcessService $processes,
        private readonly PreboardingService $preboarding,
        private readonly OnboardingProcessStateMachine $machine,
        private readonly DataScope $scope,
        private readonly FileService $files,
        private readonly FollowUpService $followUp,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:80'],
            'filter.legal_entity_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('onboarding.processes.invalid_filter'));
        }
        $query = $this->scoped($request, 'onboarding.processes.view')->where('kind', 'onboarding')
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when(isset($input['filter']['legal_entity_id']), fn ($q) => $q->where('legal_entity_id', $input['filter']['legal_entity_id']))
            // La búsqueda por nombre llega a las personas ya dadas de alta (los datos del pre-ingreso van cifrados).
            ->when(trim((string) ($input['q'] ?? '')) !== '', fn ($q) => $q->whereIn('person_id', DB::table('people')
                ->whereRaw("concat_ws(' ', first_names, paternal_surname, maternal_surname) ilike ?", ['%'.trim((string) $input['q']).'%'])->select('id')));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderByRaw("CASE status WHEN 'preboarding' THEN 0 WHEN 'in_progress' THEN 1 WHEN 'paused' THEN 2 ELSE 3 END")
            ->orderBy('reference_date')->forPage($page, $perPage)->get();

        return response()->json(['data' => $rows->map(fn (OnboardingProcess $p): array => $this->present($p, $request, false))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    /** ONB-1 · Registrar el pre-ingreso y enviar el enlace personal al correo del futuro colaborador. */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'person' => ['required', 'array'],
            'person.first_names' => ['required', 'string', 'min:1', 'max:100'],
            'person.paternal_surname' => ['required', 'string', 'min:1', 'max:100'],
            'person.maternal_surname' => ['sometimes', 'nullable', 'string', 'max:100'],
            'person.document_type' => ['required', 'string', 'max:20'],
            'person.document_number' => ['required', 'string', 'min:4', 'max:30'],
            'person.personal_email' => ['required', 'email:rfc', 'max:150'],
            'person.mobile_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'hire' => ['required', 'array'],
            'hire.legal_entity_id' => ['required', 'uuid', Rule::exists('legal_entities', 'id')],
            'hire.hire_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'hire.contract_type_id' => ['required', 'uuid', Rule::exists('contract_types', 'id')],
            'hire.job_profile_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('job_profiles', 'id')],
            'hire.position_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('positions', 'id')],
            'hire.org_unit_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('org_units', 'id')],
            'hire.site_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('sites', 'id')],
            'hire.manager_employment_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employments', 'id')],
            'hire.work_modality' => ['sometimes', Rule::in(['onsite', 'remote', 'hybrid'])],
            'hire.kind' => ['sometimes', Rule::in(['employee', 'intern', 'apprentice'])],
            'hire.worker_category' => ['sometimes', Rule::in(['executive', 'employee', 'worker'])],
            'hire.labor_regime_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'hire.probation_ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:hire.hire_date'],
            'hire.contract_end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:hire.hire_date'],
            'documents' => ['sometimes', 'array', 'max:30'],
            'documents.*.code' => ['required_with:documents', 'string', 'regex:/^[a-z0-9_]{2,40}$/', 'distinct'],
            'documents.*.title' => ['required_with:documents', 'string', 'min:2', 'max:150'],
        ]);
        $this->assertEntity($request, (string) $input['hire']['legal_entity_id'], 'onboarding.processes.create');
        $documents = $input['documents'] ?? [['code' => 'documento_identidad', 'title' => (string) trans('onboarding.preboarding.default_document')]];
        $result = $this->preboarding->invite($input['person'], $input['hire'], array_values($documents), $this->userId($request), $this->origin($request));

        return response()->json(['data' => $this->present($result['process'], $request, true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->find($request, $id, 'onboarding.processes.view'), $request, true)]);
    }

    public function pause(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.create');
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->present($this->processes->pause($process, (string) $input['reason']), $request, true)]);
    }

    public function resume(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->processes->resume($this->find($request, $id, 'onboarding.processes.create')), $request, true)]);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->processes->complete($this->find($request, $id, 'onboarding.processes.complete')), $request, true)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.cancel');
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->present($this->processes->cancel($process, (string) $input['reason']), $request, true)]);
    }

    /** El responsable completa su tarea (o RRHH con onboarding.processes.complete). */
    public function completeTask(Request $request, string $id, string $taskId): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.complete_task', true);
        $task = $this->task($process, $taskId);
        if (! $this->isAssignee($request, $process, $task) && ! $this->permissions($request)->has('onboarding.processes.complete')) {
            throw new AyniException('forbidden', 403, (string) trans('onboarding.processes.not_assignee'));
        }
        $input = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $this->processes->completeTask($process, $task, (string) $this->userId($request), $input['note'] ?? null);

        return response()->json(['data' => $this->present($process->refresh(), $request, true)]);
    }

    public function skipTask(Request $request, string $id, string $taskId): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.complete');
        $task = $this->task($process, $taskId);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->processes->skipTask($process, $task, (string) $input['reason']);

        return response()->json(['data' => $this->present($process->refresh(), $request, true)]);
    }

    public function resendInvitation(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.create');
        $this->preboarding->resend($process, $this->origin($request));

        return response()->json(['data' => $this->present($process->refresh(), $request, true)]);
    }

    /** ONB-2 · Lo que entregó el futuro colaborador, para revisarlo (datos sensibles: la lectura se registra). */
    public function preboarding(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.review_preboarding');

        return response()->json(['data' => $this->preboarding->presentForReview($process, (string) $this->userId($request))]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.review_preboarding');
        $input = $this->decision($request, ['section' => ['required', Rule::in(PreboardingService::SECTIONS)]]);
        $this->preboarding->reviewSection($process, (string) $input['section'], (string) $input['decision'], $input['reason'] ?? null, (string) $this->userId($request));

        return response()->json(['data' => $this->preboarding->presentForReview($process, (string) $this->userId($request))]);
    }

    public function reviewDocument(Request $request, string $id, string $documentId): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.review_preboarding');
        $doc = $this->document($process, $documentId);
        $input = $this->decision($request, []);
        $this->preboarding->reviewDocument($process, $doc, (string) $input['decision'], $input['reason'] ?? null, (string) $this->userId($request));

        return response()->json(['data' => $this->preboarding->presentForReview($process, (string) $this->userId($request))]);
    }

    public function documentFile(Request $request, string $id, string $documentId): Response
    {
        $process = $this->find($request, $id, 'onboarding.processes.review_preboarding');
        $doc = $this->document($process, $documentId);
        abort_if($doc->stored_file_id === null, 404);
        $file = $this->files->contentsForDownload((string) $doc->stored_file_id, null, $this->userId($request));

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.addslashes($file['name']).'"']);
    }

    /**
     * ONB-5 · Tablero de procesos: cuántos hay por estado, el avance de los que están en curso y los atrasados con
     * su causa (tareas obligatorias vencidas o hitos sin registrar). Alcance por empresa.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.legal_entity_id' => ['sometimes', 'uuid']]);
        $base = $this->scoped($request, 'onboarding.processes.view')->where('kind', 'onboarding')
            ->when(isset($input['filter']['legal_entity_id']), fn ($q) => $q->where('legal_entity_id', $input['filter']['legal_entity_id']));
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ((clone $base)->selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = (int) $n;
        }
        $running = (clone $base)->where('status', 'in_progress')->orderBy('reference_date')->limit(500)->get();
        $rows = $running->map(fn (OnboardingProcess $p): array => $this->present($p, $request, false))->values();
        $delayed = $rows->filter(fn (array $r): bool => $r['delayed'])->values();

        return response()->json(['data' => [
            'counts' => $counts, 'in_progress' => $rows->all(), 'delayed' => $delayed->all(),
            'average_progress' => $rows->isEmpty() ? null : (int) round($rows->avg('progress') ?? 0),
        ]]);
    }

    /** ONB-5 · El jefe vigente del nuevo colaborador o RRHH registra el seguimiento de un hito (30, 60 o 90 días). */
    public function holdCheckpoint(Request $request, string $id, string $checkpointId): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && preg_match('/^[0-9a-f-]{36}$/i', $checkpointId) === 1, 404);
        $userId = (string) $this->userId($request);
        $process = OnboardingProcess::query()->whereKey($id)->where('kind', 'onboarding')->first();
        abort_unless($process instanceof OnboardingProcess, 404);
        $allowed = $this->scope->legalEntityIds($userId, 'onboarding.processes.complete');
        $hr = $this->permissions($request)->has('onboarding.processes.complete') && ($allowed === null || in_array($process->legal_entity_id, $allowed, true));
        if (! $hr && ! $this->followUp->isManager($process, $userId)) {
            throw new AyniException('forbidden', 403, (string) trans('onboarding.checkpoints.only_manager'));
        }
        $input = $request->validate(['notes' => ['required', 'string', 'min:3', 'max:4000']]);

        return response()->json(['data' => $this->followUp->hold($process, $checkpointId, $userId, (string) $input['notes'])]);
    }

    /**
     * ONB-5 · El nuevo colaborador ve su propio avance en el portal: su proceso, sus tareas y los hitos de seguimiento.
     */
    public function mine(Request $request): JsonResponse
    {
        $person = DB::table('users')->where('id', $this->userId($request))->value('person_id');
        $process = $person === null ? null : OnboardingProcess::query()->where('kind', 'onboarding')->where('person_id', $person)
            ->whereIn('status', ['in_progress', 'paused', 'completed'])->orderByDesc('reference_date')->first();
        if (! $process instanceof OnboardingProcess) {
            return response()->json(['data' => null]);
        }
        $tasks = OnboardingTask::query()->where('onboarding_process_id', $process->id)->where('status', '!=', 'skipped')->orderBy('due_on')->orderBy('sort_order')->get();
        $mine = $tasks->filter(fn (OnboardingTask $t): bool => $this->isAssignee($request, $process, $t));

        return response()->json(['data' => [
            'id' => $process->id, 'status' => $process->status, 'reference_date' => $process->reference_date?->toDateString(),
            'progress' => (int) $process->progress_pct, 'tasks_total' => $tasks->where('is_required', true)->count(),
            'tasks_done' => $tasks->where('is_required', true)->where('status', 'done')->count(),
            'my_tasks' => $mine->map(fn (OnboardingTask $t): array => ['id' => $t->id, 'title' => $t->title, 'description' => $t->description,
                'due_on' => $t->due_on?->toDateString(), 'status' => $t->status, 'is_required' => (bool) $t->is_required,
                'overdue' => in_array($t->status, ['pending', 'in_progress'], true) && $t->due_on !== null && $t->due_on->lt(LocalDate::today())])->values()->all(),
            'checkpoints' => array_map(fn (array $c): array => ['day_offset' => $c['day_offset'], 'due_on' => $c['due_on'], 'status' => $c['status'], 'held_at' => $c['held_at']],
                $this->followUp->checkpoints($process)),
            'completed_at' => $process->completed_at?->toIso8601String(),
        ]]);
    }

    /** ONB-2 · Confirma el alta con todo aprobado: relación laboral, ficha y legajo; emite employee.hired. */
    public function confirmHire(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.processes.start');
        $input = $request->validate([
            'employee_code' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'base_salary' => ['sometimes', 'nullable', 'array:amount,currency'],
            'base_salary.amount' => ['required_with:base_salary', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'base_salary.currency' => ['required_with:base_salary', 'string', 'size:3', Rule::exists('currencies', 'code')],
            'pay_frequency' => ['sometimes', Rule::in(['monthly', 'biweekly', 'weekly', 'daily', 'hourly'])],
        ]);
        $result = $this->preboarding->confirmHire($process, $input, (string) $this->userId($request), $this->permissions($request)->has('people.employments.salary.edit'));

        return response()->json(['data' => $this->present($process->refresh(), $request, true) + ['applied' => $result['applied']]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OnboardingProcess $p, Request $request, bool $detail): array
    {
        $tasks = OnboardingTask::query()->where('onboarding_process_id', $p->id)->orderBy('due_on')->orderBy('sort_order')->get();
        $open = $tasks->whereIn('status', ['pending', 'in_progress']);
        $person = $p->person_id === null ? null : DB::table('people')->where('id', $p->person_id)->first(['first_names', 'paternal_surname', 'maternal_surname']);
        $summary = $this->preboarding->summary($p);
        $name = $person !== null ? trim($person->first_names.' '.$person->paternal_surname.' '.($person->maternal_surname ?? '')) : ($summary['full_name'] ?? null);
        $data = [
            'id' => $p->id, 'kind' => $p->kind, 'status' => $p->status, 'status_reason' => $p->status_reason,
            'reference_date' => $p->reference_date?->toDateString(), 'person_id' => $p->person_id, 'person_name' => $name,
            'employment_id' => $p->employment_id, 'legal_entity_id' => $p->legal_entity_id,
            'legal_entity_name' => $p->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $p->legal_entity_id)->value('legal_name'),
            'template_id' => $p->onboarding_template_id,
            'template_name' => $p->onboarding_template_id === null ? null : DB::table('onboarding_templates')->where('id', $p->onboarding_template_id)->value('name'),
            'progress' => (int) $p->progress_pct, 'tasks_total' => $tasks->where('status', '!=', 'skipped')->count(),
            'tasks_done' => $tasks->where('status', 'done')->count(),
            'overdue_tasks' => $open->filter(fn (OnboardingTask $t): bool => $t->due_on !== null && $t->due_on->lt(LocalDate::today()))->count(),
            'required_total' => $tasks->where('status', '!=', 'skipped')->where('is_required', true)->count(),
            'required_done' => $tasks->where('is_required', true)->where('status', 'done')->count(),
            'delayed' => ($causes = $this->followUp->delayCauses($p, $tasks)) !== [], 'delay_causes' => $causes,
            'preboarding' => $summary, 'started_at' => $p->started_at?->toIso8601String(), 'completed_at' => $p->completed_at?->toIso8601String(),
            'allowed_actions' => $this->actions($p),
            'created_at' => $p->created_at?->toIso8601String(), 'updated_at' => $p->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $data['checkpoints'] = $this->followUp->checkpoints($p);
            $data['tasks'] = $tasks->map(fn (OnboardingTask $t): array => [
                'id' => $t->id, 'title' => $t->title, 'description' => $t->description, 'task_kind' => $t->task_kind,
                'assignee_kind' => $t->assignee_kind, 'assignee_user_id' => $t->assignee_user_id,
                'assignee_name' => $t->assignee_user_id === null ? null : DB::table('users')->where('id', $t->assignee_user_id)->value('display_name'),
                'due_on' => $t->due_on?->toDateString(), 'status' => $t->status, 'is_required' => (bool) $t->is_required,
                'is_compliance' => (bool) $t->is_compliance, 'weight' => (int) $t->weight,
                'overdue' => in_array($t->status, ['pending', 'in_progress'], true) && $t->due_on !== null && $t->due_on->lt(LocalDate::today()),
                'completed_at' => $t->completed_at?->toIso8601String(), 'skip_reason' => $t->skip_reason, 'completion_note' => $t->completion_note,
                'mine' => $this->isAssignee($request, $p, $t),
            ])->values()->all();
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function actions(OnboardingProcess $p): array
    {
        $actions = $this->machine->allowedActions((string) $p->status);
        $actions = array_values(array_diff($actions, ['start']));
        if ($p->status === 'preboarding') {
            $actions[] = 'resend_invitation';
            $actions[] = 'confirm_hire';
        }

        return $actions;
    }

    private function isAssignee(Request $request, OnboardingProcess $process, OnboardingTask $task): bool
    {
        $userId = $this->userId($request);
        if ($userId === null) {
            return false;
        }
        if ($task->assignee_user_id === $userId) {
            return true;
        }
        if ($task->assignee_user_id === null && $task->assignee_kind === 'new_hire' && $process->person_id !== null) {
            return DB::table('users')->where('id', $userId)->value('person_id') === $process->person_id;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function decision(Request $request, array $extra): array
    {
        return $request->validate($extra + [
            'decision' => ['required', Rule::in(['approve', 'observe'])],
            'reason' => ['required_if:decision,observe', 'nullable', 'string', 'min:3', 'max:500'],
        ]);
    }

    private function task(OnboardingProcess $process, string $taskId): OnboardingTask
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $taskId) === 1, 404);
        $task = OnboardingTask::query()->whereKey($taskId)->where('onboarding_process_id', $process->id)->first();
        abort_unless($task instanceof OnboardingTask, 404);

        return $task;
    }

    private function document(OnboardingProcess $process, string $documentId): PreboardingDocument
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $documentId) === 1, 404);
        $submission = $this->preboarding->submissionOf($process);
        $doc = PreboardingDocument::query()->whereKey($documentId)->where('preboarding_submission_id', $submission->id)->first();
        abort_unless($doc instanceof PreboardingDocument, 404);

        return $doc;
    }

    /**
     * Alcance por empresa; para completar tareas, el responsable también ve el proceso de su tarea.
     *
     * @return Builder<OnboardingProcess>
     */
    private function scoped(Request $request, string $permission, bool $orAssigned = false): Builder
    {
        $query = OnboardingProcess::query();
        $userId = (string) $this->userId($request);
        $allowed = $this->scope->legalEntityIds($userId, $permission);
        if ($allowed !== null) {
            $person = DB::table('users')->where('id', $userId)->value('person_id');
            $query->where(function ($w) use ($allowed, $orAssigned, $userId, $person): void {
                $w->whereIn('legal_entity_id', $allowed);
                if ($orAssigned) {
                    $w->orWhereIn('id', OnboardingTask::query()->where('assignee_user_id', $userId)->select('onboarding_process_id'));
                    if (is_string($person)) {
                        $w->orWhere('person_id', $person);
                    }
                }
            });
        }

        return $query;
    }

    private function find(Request $request, string $id, string $permission, bool $orAssigned = false): OnboardingProcess
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $process = $this->scoped($request, $permission, $orAssigned)->whereKey($id)->first();
        abort_unless($process instanceof OnboardingProcess, 404);

        return $process;
    }

    private function assertEntity(Request $request, string $legalEntityId, string $permission): void
    {
        $allowed = $this->scope->legalEntityIds((string) $this->userId($request), $permission);
        if ($allowed !== null && ! in_array($legalEntityId, $allowed, true)) {
            abort(404);
        }
    }

    private function origin(Request $request): string
    {
        // Igual que la invitación de usuarios: el host de la organización que atiende la petición.
        return $request->getSchemeAndHttpHost();
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
