<?php

namespace App\Modules\Offboarding\Application;

use App\Modules\Offboarding\Domain\OffboardingTemplateStateMachine;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingTemplate;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OFF-2 · Plantillas de salida por motivo (categoría del cese), empresa, sede, unidad y puesto, con tareas de desfase
 * en días respecto del último día de labores y responsable por rol. La más específica que coincide gana; sin ninguna
 * publicada se usa la lista estándar (carta, liquidación, activos, accesos, documentos, encuesta y entrevista).
 */
final class OffboardingTemplates
{
    public const CATEGORIES = ['resignation', 'dismissal', 'contract_end', 'mutual_agreement', 'retirement', 'death', 'probation_failure', 'other'];

    public const TASK_KINDS = ['task', 'letter', 'settlement', 'asset_return', 'access_revoke', 'termination_documents', 'exit_interview', 'survey', 'handover', 'document_request', 'meeting'];

    public const ASSIGNEES = ['new_hire', 'manager', 'hr', 'it', 'buddy', 'role'];

    /** Tareas que el sistema completa solo (OFF-4, OFF-5). */
    public const AUTOMATIC = ['settlement', 'termination_documents', 'access_revoke'];

    /**
     * Lista estándar cuando no hay plantilla publicada que coincida.
     *
     * @return list<array{task_kind: string, assignee_kind: string, offset_days: int, is_required: bool, title: string|null, assignee_role_id: string|null}>
     */
    public static function standard(string $category, int $surveyDaysBefore): array
    {
        $rows = [
            ['letter', 'hr', -5, in_array($category, ['resignation', 'dismissal', 'mutual_agreement'], true)],
            ['handover', 'manager', -3, false],
            ['asset_return', 'manager', 0, true],
            ['access_revoke', 'it', 0, true],
            ['settlement', 'hr', 0, true],
            ['termination_documents', 'hr', 0, true],
            ['survey', 'hr', -$surveyDaysBefore, false],
            ['exit_interview', 'hr', -1, false],
        ];

        return array_map(fn (array $r): array => ['task_kind' => $r[0], 'assignee_kind' => $r[1], 'offset_days' => $r[2], 'is_required' => $r[3],
            'title' => null, 'assignee_role_id' => null], $rows);
    }

    public function __construct(private readonly OffboardingTemplateStateMachine $machine, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): OffboardingTemplate
    {
        $tasks = $this->validTasks($input['tasks'] ?? []);

        return DB::transaction(function () use ($input, $tasks): OffboardingTemplate {
            $template = new OffboardingTemplate;
            $template->fill($this->attributes($input) + ['kind' => 'offboarding', 'status' => 'draft'])->save();
            $this->replaceTasks((string) $template->id, $tasks);
            $this->audit->record('offboarding.template.created', 'offboarding_template', (string) $template->id, null, $this->present($template->refresh()));

            return $template;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(OffboardingTemplate $template, array $input): OffboardingTemplate
    {
        $tasks = array_key_exists('tasks', $input) ? $this->validTasks($input['tasks']) : null;
        if ($tasks !== null && $template->status !== 'draft') {
            // Las tareas de una plantilla publicada ya generaron procesos: se cambian en una plantilla nueva.
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.templates.published_tasks'));
        }

        return DB::transaction(function () use ($template, $input, $tasks): OffboardingTemplate {
            $before = $this->present($template);
            $template->fill($this->attributes($input))->save();
            if ($tasks !== null) {
                $this->replaceTasks((string) $template->id, $tasks);
            }
            $this->audit->record('offboarding.template.updated', 'offboarding_template', (string) $template->id, $before, $this->present($template->refresh()));

            return $template;
        });
    }

    public function transition(OffboardingTemplate $template, string $action): OffboardingTemplate
    {
        $next = $this->machine->getNextState($template->status, $action);
        if ($action === OffboardingTemplateStateMachine::PUBLISH && ! DB::table('onboarding_template_tasks')->where('onboarding_template_id', $template->id)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.templates.no_tasks'));
        }
        $from = $template->status;
        $template->forceFill(['status' => $next])->save();
        $this->audit->record('offboarding.template.'.$action, 'offboarding_template', (string) $template->id, ['status' => $from], ['status' => $next]);

        return $template;
    }

    public function exists(string $id): bool
    {
        return preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && OffboardingTemplate::query()->whereKey($id)->where('status', 'active')->exists();
    }

    public function find(string $id): ?OffboardingTemplate
    {
        return OffboardingTemplate::query()->whereKey($id)->first();
    }

    /**
     * Plantilla publicada más específica para la salida: cada condición fijada debe coincidir.
     *
     * @param  array{category: string, legal_entity_id: string|null, site_id: string|null, org_unit_id: string|null, job_profile_id: string|null}  $subject
     */
    public function resolve(array $subject): ?OffboardingTemplate
    {
        $best = null;
        $bestScore = -1;
        foreach (OffboardingTemplate::query()->where('status', 'active')->orderBy('created_at')->get() as $t) {
            $score = 0;
            foreach (['termination_category' => 'category', 'legal_entity_id' => 'legal_entity_id', 'site_id' => 'site_id', 'org_unit_id' => 'org_unit_id', 'job_profile_id' => 'job_profile_id'] as $col => $key) {
                $value = $t->getAttribute($col);
                if ($value === null) {
                    continue;
                }
                if ((string) $value !== (string) ($subject[$key] ?? '')) {
                    continue 2;
                }
                $score += $col === 'termination_category' ? 2 : 1;
            }
            if ($score > $bestScore || ($score === $bestScore && $t->is_default && ($best === null || ! $best->is_default))) {
                $best = $t;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @return list<array{task_kind: string, assignee_kind: string, offset_days: int, is_required: bool, title: string|null, assignee_role_id: string|null}>
     */
    public function tasksOf(string $templateId): array
    {
        return array_values(DB::table('onboarding_template_tasks')->where('onboarding_template_id', $templateId)->orderBy('sort_order')->get()
            ->map(fn ($t): array => ['task_kind' => (string) $t->task_kind, 'assignee_kind' => (string) $t->assignee_kind, 'offset_days' => (int) $t->offset_days,
                'is_required' => (bool) $t->is_required, 'title' => $t->title === null ? null : (string) $t->title,
                'assignee_role_id' => $t->assignee_role_id === null ? null : (string) $t->assignee_role_id])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function present(OffboardingTemplate $t): array
    {
        return [
            'id' => (string) $t->id,
            'name' => (string) $t->name,
            'termination_category' => $t->termination_category,
            'legal_entity_id' => $t->legal_entity_id,
            'site_id' => $t->site_id,
            'org_unit_id' => $t->org_unit_id,
            'job_profile_id' => $t->job_profile_id,
            'is_default' => (bool) $t->is_default,
            'tasks' => $this->tasksOf((string) $t->id),
            'status' => (string) $t->status,
            'allowed_actions' => $this->machine->allowedActions((string) $t->status),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(array $input): array
    {
        $out = [];
        foreach (['name', 'termination_category', 'legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('is_default', $input)) {
            $out['is_default'] = (bool) $input['is_default'];
        }
        foreach (['legal_entity_id' => 'legal_entities', 'site_id' => 'sites', 'org_unit_id' => 'org_units', 'job_profile_id' => 'job_profiles'] as $k => $table) {
            if (isset($out[$k]) && ! DB::table($table)->where('id', $out[$k])->exists()) {
                throw ValidationException::withMessages([$k => [(string) trans('offboarding.templates.unknown_reference')]]);
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validTasks(mixed $tasks): array
    {
        if (! is_array($tasks) || $tasks === []) {
            throw ValidationException::withMessages(['tasks' => [(string) trans('offboarding.templates.no_tasks')]]);
        }
        $out = [];
        foreach (array_values($tasks) as $i => $t) {
            if (! is_array($t) || ! in_array($t['task_kind'] ?? null, self::TASK_KINDS, true) || ! in_array($t['assignee_kind'] ?? null, self::ASSIGNEES, true)
                || (isset($t['offset_days']) && (! is_int($t['offset_days']) || abs($t['offset_days']) > 365))) {
                throw ValidationException::withMessages(["tasks.{$i}" => [(string) trans('offboarding.templates.invalid_task')]]);
            }
            if ($t['assignee_kind'] === 'role' && (! is_string($t['assignee_role_id'] ?? null) || ! DB::table('roles')->where('id', $t['assignee_role_id'])->whereNull('deleted_at')->exists())) {
                throw ValidationException::withMessages(["tasks.{$i}.assignee_role_id" => [(string) trans('offboarding.templates.unknown_reference')]]);
            }
            $out[] = ['task_kind' => $t['task_kind'], 'assignee_kind' => $t['assignee_kind'], 'offset_days' => (int) ($t['offset_days'] ?? 0),
                'is_required' => (bool) ($t['is_required'] ?? true), 'title' => isset($t['title']) && is_string($t['title']) && trim($t['title']) !== '' ? trim($t['title']) : null,
                'assignee_role_id' => $t['assignee_kind'] === 'role' ? $t['assignee_role_id'] : null];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     */
    private function replaceTasks(string $templateId, array $tasks): void
    {
        DB::table('onboarding_template_tasks')->where('onboarding_template_id', $templateId)->delete();
        $tenant = DB::table('onboarding_templates')->where('id', $templateId)->value('tenant_id');
        foreach ($tasks as $i => $t) {
            DB::table('onboarding_template_tasks')->insert([
                'tenant_id' => $tenant, 'onboarding_template_id' => $templateId, 'title' => $t['title'] ?? (string) trans('offboarding.task_kinds.'.$t['task_kind']),
                'offset_days' => $t['offset_days'], 'assignee_kind' => $t['assignee_kind'], 'assignee_role_id' => $t['assignee_role_id'],
                'task_kind' => $t['task_kind'], 'is_required' => $t['is_required'], 'sort_order' => $i,
            ]);
        }
    }
}
