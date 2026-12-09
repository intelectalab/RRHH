<?php

namespace App\Modules\Recruiting\Application;

use App\Modules\Recruiting\Domain\ScorecardTemplateStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ENT-2 · Guías y formularios de entrevista (scorecards).
 *
 * - Un formulario tiene una guía, una escala (mínimo y máximo) y criterios con descripción, peso, preguntas sugeridas y,
 *   si se quiere, la competencia del puesto a la que corresponde (catálogo de competencias).
 * - Se edita en borrador; publicado ya no cambia: los cambios van en una versión nueva que, al publicarse, retira la
 *   anterior. Las entrevistas guardan el formulario con el que se agendaron.
 * - Cada vacante elige qué formulario usa en cada etapa (tipo de entrevista); al agendar sin elegir, se usa ese.
 */
final class ScorecardTemplates
{
    public function __construct(
        private readonly ScorecardTemplateStateMachine $machine,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $data = $this->validated($input, true);

        return DB::transaction(function () use ($data, $userId): array {
            $id = (string) DB::table('scorecard_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $data['name'],
                'guide' => $data['guide'] ?? null, 'job_profile_id' => $data['job_profile_id'] ?? null, 'scale_min' => $data['scale_min'] ?? 1,
                'scale_max' => $data['scale_max'] ?? 5, 'status' => 'draft', 'version' => 1, 'created_by_user_id' => $userId]);
            $this->replaceCriteria($id, $data['criteria']);
            $this->audit->record('scorecard_template.created', 'scorecard_template', $id, null, ['name' => $data['name'], 'criteria' => count($data['criteria'])]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $t = $this->find($id);
        if ((string) $t->status !== 'draft') {
            throw new AyniException('not_editable', 409, (string) trans('interviews.template_not_editable'));
        }
        $data = $this->validated($input + ['name' => $t->name, 'scale_min' => $t->scale_min, 'scale_max' => $t->scale_max], false);

        return DB::transaction(function () use ($id, $t, $data): array {
            DB::table('scorecard_templates')->where('id', $id)->update(array_intersect_key($data, array_flip(['name', 'guide', 'job_profile_id', 'scale_min', 'scale_max'])));
            if (array_key_exists('criteria', $data)) {
                $this->replaceCriteria($id, $data['criteria']);
            }
            $this->audit->record('scorecard_template.updated', 'scorecard_template', $id, ['name' => $t->name], array_diff_key($data, ['criteria' => 1]));

            return $this->show($id);
        });
    }

    /**
     * Publicar, retirar o crear una versión nueva (copia en borrador del formulario publicado).
     *
     * @return array<string, mixed>
     */
    public function act(string $id, string $action, ?string $userId): array
    {
        return DB::transaction(function () use ($id, $action, $userId): array {
            $t = DB::table('scorecard_templates')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($t === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if ($action === 'new_version') {
                if ((string) $t->status !== 'active') {
                    throw new InvalidTransitionException((string) $t->status, $this->allowed((string) $t->status));
                }
                if (DB::table('scorecard_templates')->where('replaces_template_id', $id)->where('status', 'draft')->whereNull('deleted_at')->exists()) {
                    throw new AyniException('draft_exists', 409, (string) trans('interviews.template_draft_exists'));
                }
                $newId = (string) DB::table('scorecard_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $t->name,
                    'guide' => $t->guide, 'job_profile_id' => $t->job_profile_id, 'scale_min' => $t->scale_min, 'scale_max' => $t->scale_max,
                    'status' => 'draft', 'version' => (int) $t->version + 1, 'replaces_template_id' => $id, 'created_by_user_id' => $userId]);
                $criteria = DB::table('scorecard_template_criteria')->where('scorecard_template_id', $id)->orderBy('sort_order')->get();
                $this->replaceCriteria($newId, $criteria->map(fn ($c) => ['name' => (string) $c->name, 'description' => $c->description,
                    'weight' => $c->weight === null ? null : (string) $c->weight, 'competency_id' => $c->competency_id,
                    'questions' => $c->questions === null ? [] : (array) json_decode((string) $c->questions, true)])->all());
                $this->audit->record('scorecard_template.new_version', 'scorecard_template', $newId, null, ['replaces' => $id, 'version' => (int) $t->version + 1]);

                return $this->show($newId);
            }
            if (! $this->machine->can((string) $t->status, $action)) {
                throw new InvalidTransitionException((string) $t->status, $this->allowed((string) $t->status));
            }
            if ($action === 'publish' && ! DB::table('scorecard_template_criteria')->where('scorecard_template_id', $id)->exists()) {
                throw ValidationException::withMessages(['criteria' => [(string) trans('interviews.criteria_required')]]);
            }
            $next = $this->machine->getNextState((string) $t->status, $action);
            DB::table('scorecard_templates')->where('id', $id)->update(['status' => $next] + ($action === 'publish' ? ['published_at' => now()] : ['retired_at' => now()]));
            if ($action === 'publish' && $t->replaces_template_id !== null) {
                // La versión anterior se retira y las vacantes que la usaban pasan a la nueva.
                DB::table('scorecard_templates')->where('id', $t->replaces_template_id)->where('status', 'active')->update(['status' => 'retired', 'retired_at' => now()]);
                DB::table('requisition_scorecards')->where('scorecard_template_id', $t->replaces_template_id)->update(['scorecard_template_id' => $id]);
            }
            $this->audit->record('scorecard_template.'.$action, 'scorecard_template', $id, ['status' => (string) $t->status], ['status' => $next]);

            return $this->show($id);
        });
    }

    /**
     * Formularios por etapa de una vacante: tipo de entrevista => formulario publicado (o null para quitarlo).
     *
     * @param  array<string, mixed>  $byKind
     * @return array<string, string>
     */
    public function setForRequisition(string $requisitionId, array $byKind): array
    {
        $errors = [];
        foreach ($byKind as $kind => $templateId) {
            if (! in_array($kind, Interviews::KINDS, true)) {
                $errors['stages.'.$kind] = [(string) trans('validation.in', ['attribute' => 'kind'])];
            } elseif ($templateId !== null && (! is_string($templateId) || ! DB::table('scorecard_templates')->where('id', $templateId)->where('status', 'active')->whereNull('deleted_at')->exists())) {
                $errors['stages.'.$kind] = [(string) trans('interviews.template_not_active')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(function () use ($requisitionId, $byKind): void {
            $before = $this->requisitionStages($requisitionId);
            foreach ($byKind as $kind => $templateId) {
                DB::table('requisition_scorecards')->where('job_requisition_id', $requisitionId)->where('interview_kind', $kind)->delete();
                if ($templateId !== null) {
                    DB::table('requisition_scorecards')->insert(['tenant_id' => TenancyScope::requireTenant(), 'job_requisition_id' => $requisitionId,
                        'interview_kind' => $kind, 'scorecard_template_id' => $templateId]);
                }
            }
            $this->audit->record('job_requisition.scorecards_set', 'job_requisition', $requisitionId, $before, $this->requisitionStages($requisitionId));
        });

        return $this->requisitionStages($requisitionId);
    }

    /** @return array<string, string> */
    public function requisitionStages(string $requisitionId): array
    {
        return DB::table('requisition_scorecards')->where('job_requisition_id', $requisitionId)->orderBy('interview_kind')
            ->pluck('scorecard_template_id', 'interview_kind')->map(fn ($v) => (string) $v)->all();
    }

    public function forRequisition(string $requisitionId, string $kind): ?string
    {
        $v = DB::table('requisition_scorecards as rs')->join('scorecard_templates as t', 't.id', '=', 'rs.scorecard_template_id')
            ->where('rs.job_requisition_id', $requisitionId)->where('rs.interview_kind', $kind)->where('t.status', 'active')->value('t.id');

        return $v === null ? null : (string) $v;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $t): array
    {
        return ['id' => (string) $t->id, 'name' => (string) $t->name, 'guide' => $t->guide, 'job_profile_id' => $t->job_profile_id,
            'scale_min' => (int) $t->scale_min, 'scale_max' => (int) $t->scale_max, 'version' => (int) $t->version,
            'replaces_template_id' => $t->replaces_template_id, 'status' => (string) $t->status,
            'published_at' => $t->published_at === null ? null : CarbonImmutable::parse((string) $t->published_at)->toIso8601String(),
            'criteria' => $this->criteria((string) $t->id), 'allowed_actions' => $this->allowed((string) $t->status)];
    }

    /** @return list<array<string, mixed>> */
    public function criteria(string $templateId): array
    {
        return array_values(DB::table('scorecard_template_criteria as c')->leftJoin('competencies as k', 'k.id', '=', 'c.competency_id')
            ->where('c.scorecard_template_id', $templateId)->orderBy('c.sort_order')
            ->get(['c.id', 'c.name', 'c.description', 'c.weight', 'c.competency_id', 'k.name as competency_name', 'c.questions', 'c.sort_order'])
            ->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name, 'description' => $c->description,
                'weight' => $c->weight === null ? null : (string) BigDecimal::of((string) $c->weight)->toScale(2), 'competency_id' => $c->competency_id,
                'competency_name' => $c->competency_name, 'questions' => $c->questions === null ? [] : array_values((array) json_decode((string) $c->questions, true)),
                'sort_order' => (int) $c->sort_order])->all());
    }

    public function find(string $id): \stdClass
    {
        $t = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('scorecard_templates')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($t === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $t;
    }

    /** @return list<string> */
    private function allowed(string $status): array
    {
        return array_merge($this->machine->allowedActions($status), $status === 'active' ? ['new_version'] : []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $criteria
     */
    private function replaceCriteria(string $templateId, array $criteria): void
    {
        DB::table('scorecard_template_criteria')->where('scorecard_template_id', $templateId)->delete();
        foreach (array_values($criteria) as $i => $c) {
            DB::table('scorecard_template_criteria')->insert(['tenant_id' => TenancyScope::requireTenant(), 'scorecard_template_id' => $templateId,
                'name' => $c['name'], 'description' => $c['description'] ?? null, 'weight' => $c['weight'] ?? null, 'competency_id' => $c['competency_id'] ?? null,
                'questions' => json_encode(array_values((array) ($c['questions'] ?? []))), 'sort_order' => $i + 1]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, bool $creating): array
    {
        $errors = [];
        $out = [];
        if (! is_string($input['name'] ?? null) || trim((string) $input['name']) === '' || mb_strlen((string) $input['name']) > 150) {
            $errors['name'] = [(string) trans('validation.required', ['attribute' => 'name'])];
        } else {
            $out['name'] = trim((string) $input['name']);
        }
        if (array_key_exists('guide', $input)) {
            $out['guide'] = is_string($input['guide']) ? mb_substr($input['guide'], 0, 20000) : null;
        }
        if (array_key_exists('job_profile_id', $input)) {
            $jp = $input['job_profile_id'];
            if ($jp !== null && (! is_string($jp) || ! DB::table('job_profiles')->where('id', $jp)->exists())) {
                $errors['job_profile_id'] = [(string) trans('validation.exists', ['attribute' => 'job_profile_id'])];
            }
            $out['job_profile_id'] = $jp;
        }
        $min = $input['scale_min'] ?? 1;
        $max = $input['scale_max'] ?? 5;
        if (! is_numeric($min) || ! is_numeric($max) || (int) $min < 0 || (int) $max > 10 || (int) $max <= (int) $min) {
            $errors['scale_max'] = [(string) trans('interviews.invalid_scale')];
        }
        $out['scale_min'] = (int) $min;
        $out['scale_max'] = (int) $max;
        if ($creating || array_key_exists('criteria', $input)) {
            $criteria = $input['criteria'] ?? [];
            if (! is_array($criteria) || ! array_is_list($criteria) || count($criteria) > 30) {
                $errors['criteria'] = [(string) trans('interviews.criteria_required')];
                $criteria = [];
            }
            $clean = [];
            foreach ($criteria as $i => $c) {
                if (! is_array($c) || ! is_string($c['name'] ?? null) || trim((string) $c['name']) === '') {
                    $errors["criteria.$i.name"] = [(string) trans('validation.required', ['attribute' => 'name'])];

                    continue;
                }
                $competency = $c['competency_id'] ?? null;
                if ($competency !== null && (! is_string($competency) || ! DB::table('competencies')->where('id', $competency)->exists())) {
                    $errors["criteria.$i.competency_id"] = [(string) trans('validation.exists', ['attribute' => 'competency_id'])];
                }
                $weight = $c['weight'] ?? null;
                if ($weight !== null && (! is_numeric($weight) || (float) $weight < 0 || (float) $weight > 100)) {
                    $errors["criteria.$i.weight"] = [(string) trans('validation.numeric', ['attribute' => 'weight'])];
                }
                $questions = $c['questions'] ?? [];
                if (! is_array($questions) || count($questions) > 20 || array_filter($questions, fn ($q) => ! is_string($q) || mb_strlen($q) > 500) !== []) {
                    $errors["criteria.$i.questions"] = [(string) trans('interviews.invalid_questions')];
                    $questions = [];
                }
                $clean[] = ['name' => trim((string) $c['name']), 'description' => is_string($c['description'] ?? null) ? $c['description'] : null,
                    'weight' => $weight === null ? null : (string) $weight, 'competency_id' => $competency, 'questions' => array_values($questions)];
            }
            $out['criteria'] = $clean;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }
}
