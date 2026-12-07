<?php

namespace App\Modules\Offboarding\Http\Controllers;

use App\Modules\Offboarding\Application\ExitInterviews;
use App\Modules\Offboarding\Application\OffboardingPresenter;
use App\Modules\Offboarding\Application\OffboardingProcesses;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingTask;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * OFF-1 a OFF-5 · Procesos de salida (esquema OffboardingProcess). Planificar, cerrar y cancelar son acciones
 * (regla 3); el alcance (regla 6) se aplica en la consulta por la relación que sale.
 */
final class OffboardingProcessController
{
    private const STATUSES = ['not_started', 'in_progress', 'pending_settlement', 'completed', 'cancelled'];

    public function __construct(
        private readonly OffboardingProcesses $processes,
        private readonly OffboardingPresenter $presenter,
        private readonly ExitInterviews $interviews,
        private readonly DataScope $scope,
        private readonly SensitiveFields $sensitive,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('offboarding.process.invalid_filter'));
        }
        $term = trim((string) ($input['q'] ?? ''));
        $query = $this->scoped($request, 'onboarding.offboardings.view')
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when($term !== '', fn ($q) => $q->whereIn('employment_id', DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
                ->where(fn ($w) => $w->where('e.employee_code', 'ilike', '%'.$term.'%')->orWhereRaw("concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname) ilike ?", ['%'.$term.'%']))
                ->select('e.id')));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderBy('reference_date')->orderBy('id')->forPage($page, $perPage)->get();
        $data = $rows->map(fn (OffboardingProcess $p): array => $this->presenter->present($p))->values()->all();
        $data = $this->sensitive->presentMany('OffboardingProcess', $data, $this->permissions($request), 'api',
            $rows->map(fn (OffboardingProcess $p): ?string => $p->person_id)->values()->all());

        return response()->json(['data' => $data, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->find($request, $id, 'onboarding.offboardings.view'));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.offboardings.update');
        $input = $request->validate([
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'successor_employment_id' => ['sometimes', 'nullable', 'uuid'],
            'letter_document_id' => ['sometimes', 'nullable', 'uuid'],
            'charge_letter_document_id' => ['sometimes', 'nullable', 'uuid'],
            'disciplinary_case_id' => ['sometimes', 'nullable', 'uuid'],
            'dismissal_justification' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'is_rehire_eligible' => ['sometimes', 'nullable', 'boolean'],
        ]);
        // RN-OFF-05 · La justificación y la marca de recontratable son del permiso sensible.
        if ((array_key_exists('dismissal_justification', $input) || array_key_exists('is_rehire_eligible', $input))
            && ! $this->permissions($request)->has('onboarding.offboardings.exit_reason.view')) {
            throw new AyniException('forbidden', 403, (string) trans('offboarding.process.sensitive_forbidden'));
        }

        return $this->respond($request, $this->processes->update($process, $input));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->processes->start($this->find($request, $id, 'onboarding.offboardings.start'), $this->userId($request)));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->processes->complete($this->find($request, $id, 'onboarding.offboardings.complete'), $this->userId($request)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return $this->respond($request, $this->processes->cancel($this->find($request, $id, 'onboarding.offboardings.cancel'), $input['reason'] ?? null));
    }

    public function completeTask(Request $request, string $id, string $taskId): JsonResponse
    {
        $input = $request->validate(['notes' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $user = $this->userId($request);
        $canManage = $this->permissions($request)->has('onboarding.offboardings.update');
        [$process, $task] = $this->findTask($request, $id, $taskId, $canManage);

        return $this->respond($request, $this->processes->completeTask($process, $task, $user, $canManage && $this->inScope($request, $process, 'onboarding.offboardings.update'), $input['notes'] ?? null));
    }

    public function skipTask(Request $request, string $id, string $taskId): JsonResponse
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $process = $this->find($request, $id, 'onboarding.offboardings.update');
        $task = $this->taskOf($process, $taskId);

        return $this->respond($request, $this->processes->skipTask($process, $task, $input['reason'] ?? null));
    }

    public function showInterview(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.offboardings.exit_reason.view');

        return response()->json(['data' => $this->interviews->show($process, $this->userId($request))]);
    }

    public function saveInterview(Request $request, string $id): JsonResponse
    {
        $process = $this->find($request, $id, 'onboarding.offboardings.exit_reason.view');
        if (! $this->permissions($request)->has('onboarding.offboardings.update')) {
            throw new AyniException('forbidden', 403, (string) trans('offboarding.process.sensitive_forbidden'));
        }
        $input = $request->validate([
            'interviewer_user_id' => ['sometimes', 'nullable', 'uuid'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'conducted_at' => ['sometimes', 'nullable', 'date'],
            'main_reason_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            'would_recommend' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10'],
            'answers' => ['sometimes', 'array', 'max:40'],
            'answers.*.question' => ['required_with:answers', 'string', 'max:300'],
            'answers.*.answer' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ]);

        return response()->json(['data' => $this->interviews->save($process, $input, $this->userId($request))]);
    }

    /**
     * OFF-3 · Motivos de salida en cantidades para la analítica de rotación.
     */
    public function turnoverReasons(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $to = (string) ($input['to'] ?? CarbonImmutable::now()->toDateString());
        $from = (string) ($input['from'] ?? CarbonImmutable::parse($to)->startOfYear()->toDateString());
        if ($from > $to) {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.turnover.invalid_range'), [['field' => 'from', 'rule' => 'before_or_equal', 'message' => (string) trans('offboarding.turnover.invalid_range')]]);
        }
        $base = DB::table('terminations as t')->join('termination_reasons as r', 'r.id', '=', 't.termination_reason_id')
            ->join('employments as e', 'e.id', '=', 't.employment_id')
            ->whereNull('t.deleted_at')->where('t.status', '<>', 'cancelled')->whereBetween('t.termination_date', [$from, $to])
            ->when(isset($input['legal_entity_id']), fn ($q) => $q->where('e.legal_entity_id', $input['legal_entity_id']));
        $this->scope->applyEmployment($base, $request, 'onboarding.offboardings.view', 't.employment_id');
        $byCategory = (clone $base)->groupBy('r.category')->orderBy('r.category')->get(['r.category', DB::raw('count(*) as total')])
            ->map(fn ($r): array => ['category' => (string) $r->category, 'count' => (int) $r->total])->values()->all();
        $voluntary = (clone $base)->where(fn ($q) => $q->where('r.is_voluntary', true)->orWhere('r.category', 'resignation'))->count();
        $total = (clone $base)->count();
        $data = ['from' => $from, 'to' => $to, 'total' => $total, 'voluntary' => $voluntary, 'involuntary' => $total - $voluntary, 'by_category' => $byCategory];
        // Por motivo del catálogo y por motivo declarado en la entrevista, solo con el permiso sensible (RN-OFF-05).
        if ($this->permissions($request)->has('onboarding.offboardings.exit_reason.view')) {
            $data['by_reason'] = (clone $base)->groupBy('r.code', 'r.name', 'r.category')->orderByDesc(DB::raw('count(*)'))->get(['r.code', 'r.name', 'r.category', DB::raw('count(*) as total')])
                ->map(fn ($r): array => ['reason_code' => (string) $r->code, 'reason_name' => (string) $r->name, 'category' => (string) $r->category, 'count' => (int) $r->total])->values()->all();
            $data['by_interview_reason'] = (clone $base)->join('exit_interviews as x', 'x.termination_id', '=', 't.id')->whereNotNull('x.main_reason_code')
                ->groupBy('x.main_reason_code')->orderByDesc(DB::raw('count(*)'))->get(['x.main_reason_code', DB::raw('count(*) as total')])
                ->map(fn ($r): array => ['main_reason_code' => (string) $r->main_reason_code, 'count' => (int) $r->total])->values()->all();
        }

        return response()->json(['data' => $data]);
    }

    /** OFF-2 · Las tareas de salida abiertas que le tocan a quien consulta. */
    public function myTasks(Request $request): JsonResponse
    {
        $user = $this->userId($request);
        $roles = DB::table('user_roles')->where('user_id', $user)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', CarbonImmutable::now()->toDateString()))->pluck('role_id')->all();
        $tasks = OffboardingTask::query()->join('onboarding_processes as p', 'p.id', '=', 'onboarding_tasks.onboarding_process_id')
            ->where('p.kind', 'offboarding')->whereIn('p.status', ['in_progress', 'pending_settlement'])
            ->whereIn('onboarding_tasks.status', ['pending', 'in_progress', 'blocked'])
            ->where(fn ($q) => $q->where('onboarding_tasks.assignee_user_id', $user)->orWhere(fn ($w) => $w->whereNull('onboarding_tasks.assignee_user_id')->whereIn('onboarding_tasks.assignee_role_id', $roles)))
            ->orderBy('onboarding_tasks.due_on')->get(['onboarding_tasks.*', 'p.employment_id as process_employment_id']);
        $data = $tasks->map(function (OffboardingTask $t) use ($user): array {
            $process = OffboardingProcess::query()->find($t->onboarding_process_id);
            $view = $this->presenter->task($t, $user);
            $view['process_id'] = (string) $t->onboarding_process_id;
            $view['employee_name'] = $process === null ? null : $this->presenter->present($process)['employee_name'];

            return $view;
        })->values()->all();

        return response()->json(['data' => $data]);
    }

    private function respond(Request $request, OffboardingProcess $process): JsonResponse
    {
        $row = $this->presenter->present($process->refresh(), true, $this->userId($request));

        return response()->json(['data' => $this->sensitive->present('OffboardingProcess', $row, $this->permissions($request), 'api', $process->person_id)]);
    }

    /**
     * @return Builder<OffboardingProcess>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = OffboardingProcess::query();
        $this->scope->applyEmployment($query, $request, $permission, 'onboarding_processes.employment_id');

        return $query;
    }

    private function find(Request $request, string $id, string $permission): OffboardingProcess
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $process = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($process instanceof OffboardingProcess, 404);

        return $process;
    }

    private function inScope(Request $request, OffboardingProcess $process, string $permission): bool
    {
        return $this->scoped($request, $permission)->whereKey($process->id)->exists();
    }

    /**
     * El responsable de la tarea la ve aunque la relación que sale no esté en su alcance (alcance «asignado»).
     *
     * @return array{0: OffboardingProcess, 1: OffboardingTask}
     */
    private function findTask(Request $request, string $id, string $taskId, bool $canManage): array
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && preg_match('/^[0-9a-f-]{36}$/i', $taskId) === 1, 404);
        $process = OffboardingProcess::query()->whereKey($id)->first();
        abort_unless($process instanceof OffboardingProcess, 404);
        $task = $this->taskOf($process, $taskId);
        $visible = ($canManage && $this->inScope($request, $process, 'onboarding.offboardings.update')) || $this->processes->isAssignee($task, $this->userId($request));
        abort_unless($visible, 404);

        return [$process, $task];
    }

    private function taskOf(OffboardingProcess $process, string $taskId): OffboardingTask
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $taskId) === 1, 404);
        $task = OffboardingTask::query()->whereKey($taskId)->where('onboarding_process_id', $process->id)->first();
        abort_unless($task instanceof OffboardingTask, 404);

        return $task;
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $permissions = $request->attributes->get('effective_permissions');

        return $permissions instanceof EffectivePermissions ? $permissions : new EffectivePermissions([], [], []);
    }

    private function userId(Request $request): string
    {
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }

        return (string) $user->getAuthIdentifier();
    }
}
