<?php

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Domain\OnboardingTemplateStateMachine;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplate;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplateTask;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ONB-3 · Diseñador de plantillas de onboarding.
 *
 * - Criterios por empresa, sede, unidad y puesto; la que coincide con más criterios gana y, si ninguna aplica, la
 *   plantilla por defecto (RN-ONB-01).
 * - Tareas por hito relativo al ingreso (antes del ingreso, día 1, semana 1, 30, 60 y 90 días) con desfase en días,
 *   responsable (colaborador, jefe, RRHH, TI, compañero guía, rol o persona) y tipo de tarea (RN-ONB-02, RN-ONB-03).
 * - Versionada: una plantilla activa no se edita; se crea una versión nueva en borrador que retira a la anterior al
 *   publicarse. Se prueba con un ingreso de ejemplo (preview).
 * - RN-ONB-09 · En una empresa de Perú, la plantilla por defecto trae las tareas de cumplimiento del ingreso y no se
 *   quitan sin dejar constancia del motivo.
 */
final class TemplateService
{
    public const MILESTONES = ['pre_start', 'day_1', 'week_1', 'day_30', 'day_60', 'day_90'];

    public const TASK_KINDS = ['task', 'document_request', 'document_signature', 'course', 'form', 'asset_delivery', 'access_grant', 'meeting', 'survey', 'review'];

    /** RN-ONB-09 · Tareas de cumplimiento del ingreso en Perú (el texto vive en lang/onboarding.compliance). */
    public const PE_COMPLIANCE = [
        ['code' => 'reglamento_interno', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'document_signature'],
        ['code' => 'politica_salarial', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'document_signature'],
        ['code' => 'induccion_sst', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'course'],
        ['code' => 'capacitacion_hostigamiento', 'milestone' => 'day_30', 'assignee_kind' => 'hr', 'task_kind' => 'course'],
        ['code' => 'vida_ley', 'milestone' => 'week_1', 'assignee_kind' => 'new_hire', 'task_kind' => 'form'],
        ['code' => 't_registro', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'task'],
    ];

    public function __construct(
        private readonly OnboardingTemplateStateMachine $machine,
        private readonly AssigneeResolver $assignees,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
    ) {}

    /** Desfase por defecto de un hito; el de «antes del ingreso» es el parámetro onboarding.dias_preingreso. */
    public function defaultOffset(string $milestone, ?string $legalEntityId): int
    {
        return match ($milestone) {
            'pre_start' => -abs((int) ($this->parameters->value('onboarding.dias_preingreso', $legalEntityId) ?? 0)),
            'day_1' => 0,
            'week_1' => 6,
            'day_30' => 30,
            'day_60' => 60,
            default => 90,
        };
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, ?string $userId): OnboardingTemplate
    {
        $tasks = $this->normalizeTasks((array) ($input['tasks'] ?? []), $input['legal_entity_id'] ?? null);
        if (($input['is_default'] ?? false) === true && $this->isPeru($input['legal_entity_id'] ?? null)) {
            $tasks = $this->withCompliance($tasks, $input['legal_entity_id'] ?? null);
        }

        return DB::transaction(function () use ($input, $tasks): OnboardingTemplate {
            $template = new OnboardingTemplate;
            $template->fill([
                'name' => $input['name'], 'kind' => $input['kind'] ?? 'onboarding', 'description' => $input['description'] ?? null,
                'legal_entity_id' => $input['legal_entity_id'] ?? null, 'site_id' => $input['site_id'] ?? null,
                'org_unit_id' => $input['org_unit_id'] ?? null, 'job_profile_id' => $input['job_profile_id'] ?? null,
                'probation_review_template_id' => $input['probation_review_template_id'] ?? null,
                'is_default' => (bool) ($input['is_default'] ?? false), 'status' => 'draft', 'version' => 1,
            ])->save();
            $this->replaceTasks($template, $tasks);
            $this->audit->record('onboarding.template.created', 'onboarding_template', (string) $template->id, null, $this->auditable($template));

            return $template->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(OnboardingTemplate $template, array $input): OnboardingTemplate
    {
        if ($template->status !== 'draft') {
            throw new InvalidTransitionException((string) $template->status, $this->machine->allowedActions((string) $template->status));
        }

        return DB::transaction(function () use ($template, $input): OnboardingTemplate {
            $before = $this->auditable($template);
            $template->fill(array_intersect_key($input, array_flip(['name', 'description', 'legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id', 'is_default', 'probation_review_template_id'])));
            if (array_key_exists('tasks', $input)) {
                $tasks = $this->normalizeTasks((array) $input['tasks'], $template->legal_entity_id);
                $removed = $this->removedCompliance($template, $tasks);
                $reason = trim((string) ($input['compliance_removal_reason'] ?? ''));
                if ($removed !== [] && $reason === '') {
                    throw ValidationException::withMessages(['compliance_removal_reason' => [(string) trans('onboarding.templates.compliance_reason_required', ['tasks' => implode(', ', $removed)])]]);
                }
                $this->replaceTasks($template, $tasks);
                if ($removed !== []) {
                    // RN-ONB-09 · Constancia de las tareas de cumplimiento quitadas y su motivo.
                    $this->audit->record('onboarding.template.compliance_removed', 'onboarding_template', (string) $template->id, ['tasks' => $removed], null, $reason);
                }
            }
            $template->save();
            $this->audit->record('onboarding.template.updated', 'onboarding_template', (string) $template->id, $before, $this->auditable($template->refresh()));

            return $template;
        });
    }

    public function publish(OnboardingTemplate $template): OnboardingTemplate
    {
        $next = $this->machine->getNextState((string) $template->status, OnboardingTemplateStateMachine::PUBLISH);
        if (! OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('onboarding.templates.empty'));
        }

        return DB::transaction(function () use ($template, $next): OnboardingTemplate {
            if ($template->replaces_template_id !== null) {
                $previous = OnboardingTemplate::query()->whereKey($template->replaces_template_id)->lockForUpdate()->first();
                if ($previous instanceof OnboardingTemplate && $previous->status === 'active') {
                    $previous->forceFill(['status' => 'inactive', 'retired_at' => now()])->save();
                    $this->audit->record('onboarding.template.retire', 'onboarding_template', (string) $previous->id, ['status' => 'active'], ['status' => 'inactive', 'replaced_by' => $template->id]);
                }
            }
            if ($template->is_default && OnboardingTemplate::query()->where('kind', $template->kind)->where('status', 'active')->where('is_default', true)
                ->whereKeyNot($template->id)->where(fn ($q) => $template->legal_entity_id === null ? $q->whereNull('legal_entity_id') : $q->where('legal_entity_id', $template->legal_entity_id))->exists()) {
                throw new AyniException('conflict', 409, (string) trans('onboarding.templates.default_exists'));
            }
            $template->forceFill(['status' => $next, 'published_at' => now()])->save();
            $this->audit->record('onboarding.template.publish', 'onboarding_template', (string) $template->id, ['status' => 'draft'], ['status' => $next, 'version' => $template->version]);

            return $template->refresh();
        });
    }

    public function retire(OnboardingTemplate $template): OnboardingTemplate
    {
        $from = (string) $template->status;
        $next = $this->machine->getNextState($from, OnboardingTemplateStateMachine::RETIRE);
        $template->forceFill(['status' => $next, 'retired_at' => now()])->save();
        $this->audit->record('onboarding.template.retire', 'onboarding_template', (string) $template->id, ['status' => $from], ['status' => $next]);

        return $template->refresh();
    }

    /** Versión nueva en borrador de una plantilla activa, con sus tareas; al publicarse retira a la anterior. */
    public function newVersion(OnboardingTemplate $template): OnboardingTemplate
    {
        if ($template->status !== 'active') {
            throw new InvalidTransitionException((string) $template->status, $this->machine->allowedActions((string) $template->status));
        }
        if (OnboardingTemplate::query()->where('replaces_template_id', $template->id)->where('status', 'draft')->exists()) {
            throw new AyniException('conflict', 409, (string) trans('onboarding.templates.draft_exists'));
        }

        return DB::transaction(function () use ($template): OnboardingTemplate {
            $copy = $template->replicate(['status', 'published_at', 'retired_at', 'lock_version']);
            $copy->fill(['status' => 'draft', 'version' => (int) $template->version + 1, 'replaces_template_id' => $template->id]);
            $copy->save();
            foreach (OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->orderBy('sort_order')->get() as $task) {
                $clone = $task->replicate();
                $clone->onboarding_template_id = $copy->id;
                $clone->save();
            }
            $this->audit->record('onboarding.template.new_version', 'onboarding_template', (string) $copy->id, null, $this->auditable($copy));

            return $copy->refresh();
        });
    }

    /**
     * RN-ONB-01 · Plantilla activa que coincide con más criterios del ingreso; si ninguna, la por defecto (de la
     * empresa o de la organización).
     *
     * @param  array{legal_entity_id?: string|null, site_id?: string|null, org_unit_id?: string|null, job_profile_id?: string|null}  $hire
     */
    public function match(array $hire, string $kind = 'onboarding'): ?OnboardingTemplate
    {
        $best = null;
        $bestScore = -1;
        $criteria = ['legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id'];
        $candidates = OnboardingTemplate::query()->where('kind', $kind)->where('status', 'active')->orderByDesc('published_at')->get();
        foreach ($candidates as $template) {
            $score = 0;
            foreach ($criteria as $c) {
                if ($template->{$c} === null) {
                    continue;
                }
                if ($template->{$c} !== ($hire[$c] ?? null)) {
                    continue 2;
                }
                $score++;
            }
            if ($score > 0 && $score > $bestScore) {
                [$best, $bestScore] = [$template, $score];
            }
        }
        if ($best !== null) {
            return $best;
        }
        $defaults = $candidates->filter(fn (OnboardingTemplate $t): bool => (bool) $t->is_default);

        return $defaults->first(fn (OnboardingTemplate $t): bool => $t->legal_entity_id !== null && $t->legal_entity_id === ($hire['legal_entity_id'] ?? null))
            ?? $defaults->first(fn (OnboardingTemplate $t): bool => $t->legal_entity_id === null);
    }

    /**
     * Prueba de la plantilla con un ingreso de ejemplo: fechas y responsables que tendrían las tareas.
     *
     * @param  array{hire_date: string, manager_employment_id?: string|null, buddy_employment_id?: string|null}  $sample
     * @return list<array<string, mixed>>
     */
    public function preview(OnboardingTemplate $template, array $sample): array
    {
        $hireDate = CarbonImmutable::parse($sample['hire_date']);
        $context = ['employment_id' => null, 'manager_employment_id' => $sample['manager_employment_id'] ?? null, 'buddy_employment_id' => $sample['buddy_employment_id'] ?? null];

        return array_values(OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->orderBy('offset_days')->orderBy('sort_order')->get()
            ->map(function (OnboardingTemplateTask $t) use ($hireDate, $context): array {
                $user = $this->assignees->resolve((string) $t->assignee_kind, $t->assignee_role_id, $t->config, $context);

                return [
                    'title' => $t->title, 'milestone' => $t->phase_label, 'assignee_kind' => $t->assignee_kind,
                    'assignee_name' => $user === null ? null : (string) DB::table('users')->where('id', $user)->value('display_name'),
                    'due_on' => $hireDate->addDays((int) $t->offset_days)->toDateString(), 'task_kind' => $t->task_kind,
                    'is_required' => (bool) $t->is_required, 'is_compliance' => (bool) $t->is_compliance,
                ];
            })->values()->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function present(OnboardingTemplate $template, bool $withTasks = true): array
    {
        $data = [
            'id' => $template->id, 'name' => $template->name, 'kind' => $template->kind, 'description' => $template->description,
            'legal_entity_id' => $template->legal_entity_id, 'site_id' => $template->site_id, 'org_unit_id' => $template->org_unit_id,
            'job_profile_id' => $template->job_profile_id, 'is_default' => (bool) $template->is_default, 'version' => (int) $template->version,
            'replaces_template_id' => $template->replaces_template_id, 'status' => $template->status,
            // ONB-6 · Formulario breve (de DES-2) con que el jefe evalúa el periodo de prueba.
            'probation_review_template_id' => $template->probation_review_template_id,
            'probation_review_template_name' => $template->probation_review_template_id === null ? null : DB::table('review_templates')->where('id', $template->probation_review_template_id)->value('name'),
            'published_at' => $template->published_at?->toIso8601String(),
            'tasks_count' => OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->count(),
            'allowed_actions' => array_merge($this->machine->allowedActions((string) $template->status), $template->status === 'active' ? ['new_version'] : []),
            'created_at' => $template->created_at?->toIso8601String(), 'updated_at' => $template->updated_at?->toIso8601String(),
        ];
        if ($withTasks) {
            $data['tasks'] = OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->orderBy('sort_order')->get()
                ->map(fn (OnboardingTemplateTask $t): array => [
                    'id' => $t->id, 'title' => $t->title, 'description' => $t->description, 'milestone' => $t->phase_label,
                    'offset_days' => (int) $t->offset_days, 'assignee_kind' => $t->assignee_kind, 'assignee_role_id' => $t->assignee_role_id,
                    'assignee_user_id' => is_array($t->config) ? ($t->config['user_id'] ?? null) : null, 'task_kind' => $t->task_kind,
                    'is_required' => (bool) $t->is_required, 'weight' => (int) $t->weight, 'is_compliance' => (bool) $t->is_compliance,
                    'compliance_code' => is_array($t->config) ? ($t->config['compliance_code'] ?? null) : null,
                ])->values()->all();
        }

        return $data;
    }

    /**
     * @param  array<int, mixed>  $tasks
     * @return list<array<string, mixed>>
     */
    private function normalizeTasks(array $tasks, mixed $legalEntityId): array
    {
        $errors = [];
        $out = [];
        foreach (array_values($tasks) as $i => $t) {
            if (! is_array($t)) {
                $errors["tasks.{$i}"] = [(string) trans('validation.array', ['attribute' => "tasks.{$i}"])];

                continue;
            }
            $title = trim((string) ($t['title'] ?? ''));
            $milestone = (string) ($t['milestone'] ?? 'day_1');
            $kind = (string) ($t['assignee_kind'] ?? '');
            $taskKind = (string) ($t['task_kind'] ?? 'task');
            $roleId = isset($t['assignee_role_id']) && is_string($t['assignee_role_id']) ? $t['assignee_role_id'] : null;
            $userId = isset($t['assignee_user_id']) && is_string($t['assignee_user_id']) ? $t['assignee_user_id'] : null;
            if ($title === '' || mb_strlen($title) > 200) {
                $errors["tasks.{$i}.title"] = [(string) trans('onboarding.templates.task_title')];
            }
            if (! in_array($milestone, self::MILESTONES, true)) {
                $errors["tasks.{$i}.milestone"] = [(string) trans('validation.in', ['attribute' => 'milestone'])];
            }
            if (! in_array($kind, AssigneeResolver::KINDS, true)) {
                $errors["tasks.{$i}.assignee_kind"] = [(string) trans('validation.in', ['attribute' => 'assignee_kind'])];
            }
            if (in_array($kind, ['it', 'role'], true) && ($roleId === null || ! DB::table('roles')->where('id', $roleId)->exists())) {
                $errors["tasks.{$i}.assignee_role_id"] = [(string) trans('onboarding.templates.role_required')];
            }
            if ($kind === 'user' && ($userId === null || ! DB::table('users')->where('id', $userId)->exists())) {
                $errors["tasks.{$i}.assignee_user_id"] = [(string) trans('onboarding.templates.user_required')];
            }
            if (! in_array($taskKind, self::TASK_KINDS, true)) {
                $errors["tasks.{$i}.task_kind"] = [(string) trans('validation.in', ['attribute' => 'task_kind'])];
            }
            $offset = isset($t['offset_days']) && is_numeric($t['offset_days']) ? (int) $t['offset_days'] : null;
            $weight = isset($t['weight']) && is_numeric($t['weight']) ? (int) $t['weight'] : 1;
            if ($weight < 1 || $weight > 100 || ($offset !== null && abs($offset) > 365)) {
                $errors["tasks.{$i}.weight"] = [(string) trans('onboarding.templates.task_range')];
            }
            $config = [];
            if ($userId !== null) {
                $config['user_id'] = $userId;
            }
            if (is_string($t['compliance_code'] ?? null)) {
                $config['compliance_code'] = $t['compliance_code'];
            }
            $out[] = [
                'title' => $title, 'description' => isset($t['description']) && is_string($t['description']) ? $t['description'] : null,
                'phase_label' => $milestone, 'offset_days' => $offset ?? (in_array($milestone, self::MILESTONES, true) ? $this->defaultOffset($milestone, is_string($legalEntityId) ? $legalEntityId : null) : 0),
                'assignee_kind' => $kind, 'assignee_role_id' => in_array($kind, ['it', 'role'], true) ? $roleId : null, 'task_kind' => $taskKind,
                'config' => $config === [] ? null : $config, 'is_required' => (bool) ($t['is_required'] ?? true), 'weight' => $weight,
                'is_compliance' => (bool) ($t['is_compliance'] ?? isset($config['compliance_code'])), 'sort_order' => $i + 1,
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return list<array<string, mixed>>
     */
    private function withCompliance(array $tasks, mixed $legalEntityId): array
    {
        $present = array_filter(array_map(fn (array $t): ?string => is_array($t['config']) ? ($t['config']['compliance_code'] ?? null) : null, $tasks));
        foreach (self::PE_COMPLIANCE as $c) {
            if (in_array($c['code'], $present, true)) {
                continue;
            }
            $tasks[] = [
                'title' => (string) trans('onboarding.compliance.'.$c['code']), 'description' => null, 'phase_label' => $c['milestone'],
                'offset_days' => $this->defaultOffset($c['milestone'], is_string($legalEntityId) ? $legalEntityId : null),
                'assignee_kind' => $c['assignee_kind'], 'assignee_role_id' => null, 'task_kind' => $c['task_kind'],
                'config' => ['compliance_code' => $c['code']], 'is_required' => true, 'weight' => 1, 'is_compliance' => true,
                'sort_order' => count($tasks) + 1,
            ];
        }

        return $tasks;
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return list<string>
     */
    private function removedCompliance(OnboardingTemplate $template, array $tasks): array
    {
        $kept = array_filter(array_map(fn (array $t): ?string => is_array($t['config']) ? ($t['config']['compliance_code'] ?? null) : null, $tasks));
        $current = OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->where('is_compliance', true)->get()
            ->map(fn (OnboardingTemplateTask $t): string => (string) (is_array($t->config) ? ($t->config['compliance_code'] ?? $t->title) : $t->title))->all();

        return array_values(array_diff($current, $kept));
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     */
    private function replaceTasks(OnboardingTemplate $template, array $tasks): void
    {
        OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->delete();
        foreach ($tasks as $t) {
            (new OnboardingTemplateTask)->fill($t + ['onboarding_template_id' => $template->id])->save();
        }
    }

    private function isPeru(mixed $legalEntityId): bool
    {
        $country = is_string($legalEntityId)
            ? DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code')
            : DB::table('current_tenant')->value('country_code');

        return $country === 'PE';
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(OnboardingTemplate $template): array
    {
        return $this->present($template, false);
    }
}
