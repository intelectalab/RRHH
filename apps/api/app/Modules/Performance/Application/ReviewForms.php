<?php

namespace App\Modules\Performance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-2 · Formularios, preguntas y escalas.
 *
 * - Escalas con niveles y descriptores; una escala que ya usa un formulario publicado no cambia (se crea otra).
 * - Formularios con secciones de competencias, objetivos, preguntas abiertas y resumen, con peso por sección. Una
 *   sección de competencias puede tomar las competencias del perfil del puesto de cada evaluado (CMP-2): el
 *   formulario no las lista, se resuelven al lanzar para cada persona.
 * - Versionado: el borrador se edita; publicado queda fijo (una campaña lanzada lo usa tal cual) y los cambios van en
 *   una versión nueva que parte de la anterior. Archivado ya no se elige para campañas nuevas.
 */
final class ReviewForms
{
    public const KINDS = ['competencies', 'goals', 'questions', 'summary'];

    public const QUESTION_KINDS = ['rating', 'text', 'choice'];

    public const RELATIONSHIPS = ['self', 'manager', 'peer', 'direct_report', 'other'];

    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------- Escalas

    /**
     * @return array<int, array<string, mixed>>
     */
    public function scales(?string $status = null): array
    {
        $q = DB::table('rating_scales')->whereNull('deleted_at')->orderBy('name');
        if ($status !== null) {
            $q->where('status', $status);
        }

        return $q->get()->map(fn (\stdClass $s): array => $this->presentScale($s))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function scale(string $id): array
    {
        return $this->presentScale($this->findScale($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveScale(?string $id, array $input): array
    {
        $current = $id === null ? null : $this->findScale($id);
        if ($id !== null && $this->scaleInUse($id)) {
            throw new AyniException('scale_in_use', 409, (string) trans('performance.forms.scale_in_use'));
        }
        $name = trim((string) ($input['name'] ?? ($current->name ?? '')));
        $min = $input['min_value'] ?? ($current->min_value ?? null);
        $max = $input['max_value'] ?? ($current->max_value ?? null);
        $errors = [];
        if ($name === '') {
            $errors['name'] = [(string) trans('validation.required', ['attribute' => 'name'])];
        }
        if (! is_numeric($min) || ! is_numeric($max) || (float) $min >= (float) $max) {
            $errors['max_value'] = [(string) trans('performance.forms.scale_range')];
        }
        $levels = $input['levels'] ?? null;
        if ($current === null || $levels !== null) {
            if (! is_array($levels) || count($levels) < 2) {
                $errors['levels'] = [(string) trans('performance.forms.levels_required')];
            } else {
                $seen = [];
                foreach (array_values($levels) as $i => $l) {
                    $v = is_array($l) ? ($l['value'] ?? null) : null;
                    $label = is_array($l) ? trim((string) ($l['label'] ?? '')) : '';
                    if (! is_numeric($v) || $label === '' || (is_numeric($min) && is_numeric($max) && ((float) $v < (float) $min || (float) $v > (float) $max)) || isset($seen[(string) (float) $v])) {
                        $errors["levels.{$i}"] = [(string) trans('performance.forms.level_invalid')];
                    }
                    $seen[(string) (float) $v] = true;
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($id, $current, $name, $min, $max, $levels, $input): array {
            $data = ['name' => $name, 'min_value' => (string) $min, 'max_value' => (string) $max, 'description' => $input['description'] ?? ($current->description ?? null)];
            if ($id === null) {
                $id = (string) DB::table('rating_scales')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $data);
            } else {
                DB::table('rating_scales')->where('id', $id)->update($data);
            }
            if (is_array($levels)) {
                DB::table('rating_scale_levels')->where('rating_scale_id', $id)->delete();
                foreach ($levels as $l) {
                    DB::table('rating_scale_levels')->insert(['tenant_id' => TenancyScope::requireTenant(), 'rating_scale_id' => $id, 'value' => (string) $l['value'],
                        'label' => trim((string) $l['label']), 'description' => $l['description'] ?? null]);
                }
            }
            $this->audit->record($current === null ? 'rating_scale.created' : 'rating_scale.updated', 'rating_scale', $id,
                $current === null ? null : ['name' => $current->name], $data + ['levels' => is_array($levels) ? count($levels) : null]);

            return $this->scale($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function archiveScale(string $id): array
    {
        $s = $this->findScale($id);
        if ($s->status !== 'active') {
            throw new InvalidTransitionException((string) $s->status, []);
        }
        DB::table('rating_scales')->where('id', $id)->update(['status' => 'archived']);
        $this->audit->record('rating_scale.archived', 'rating_scale', $id, ['status' => 'active'], ['status' => 'archived']);

        return $this->scale($id);
    }

    // ---------------------------------------------------------------- Formularios

    /**
     * @return array<int, array<string, mixed>>
     */
    public function templates(?string $status = null): array
    {
        $q = DB::table('review_templates')->whereNull('deleted_at')->orderBy('name')->orderByDesc('version');
        if ($status !== null) {
            $q->where('status', $status);
        }

        return $q->get()->map(fn (\stdClass $t): array => $this->presentTemplate($t, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function template(string $id): array
    {
        return $this->presentTemplate($this->findTemplate($id), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveTemplate(?string $id, array $input): array
    {
        $current = $id === null ? null : $this->findTemplate($id);
        if ($current !== null && $current->status !== 'draft') {
            throw new AyniException('template_not_editable', 409, (string) trans('performance.forms.template_not_editable'));
        }
        $name = trim((string) ($input['name'] ?? ($current->name ?? '')));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => [(string) trans('validation.required', ['attribute' => 'name'])]]);
        }
        $scaleId = array_key_exists('rating_scale_id', $input) ? $input['rating_scale_id'] : ($current->rating_scale_id ?? null);
        if ($scaleId !== null && (! is_string($scaleId) || ! DB::table('rating_scales')->where('id', $scaleId)->whereNull('deleted_at')->where('status', 'active')->exists())) {
            throw ValidationException::withMessages(['rating_scale_id' => [(string) trans('validation.exists', ['attribute' => 'rating_scale_id'])]]);
        }
        $sections = $input['sections'] ?? null;
        if ($sections !== null) {
            $sections = $this->validateSections($sections);
        }

        return DB::transaction(function () use ($id, $current, $name, $scaleId, $sections, $input): array {
            $data = ['name' => $name, 'rating_scale_id' => $scaleId, 'description' => $input['description'] ?? ($current->description ?? null)];
            if ($id === null) {
                $id = (string) DB::table('review_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'version' => 1] + $data);
            } else {
                DB::table('review_templates')->where('id', $id)->update($data);
            }
            if ($sections !== null) {
                $this->replaceSections($id, $sections);
            }
            $this->audit->record($current === null ? 'review_template.created' : 'review_template.updated', 'review_template', $id,
                $current === null ? null : ['name' => $current->name], $data + ['sections' => $sections === null ? null : count($sections)]);

            return $this->template($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function transitionTemplate(string $id, string $action): array
    {
        $t = $this->findTemplate($id);
        $allowed = ['draft' => ['publish', 'archive'], 'published' => ['archive'], 'archived' => []][$t->status] ?? [];
        if (! in_array($action, $allowed, true)) {
            throw new InvalidTransitionException((string) $t->status, $allowed);
        }
        if ($action === 'publish') {
            $this->assertPublishable($id, $t);
        }
        $next = $action === 'publish' ? 'published' : 'archived';
        DB::table('review_templates')->where('id', $id)->update(['status' => $next] + ($action === 'publish' ? ['published_at' => now()] : []));
        $this->audit->record('review_template.'.$action, 'review_template', $id, ['status' => $t->status], ['status' => $next]);

        return $this->template($id);
    }

    /**
     * Versión nueva (borrador) que copia la anterior: así una campaña lanzada sigue con la versión que usó.
     *
     * @return array<string, mixed>
     */
    public function newVersion(string $id): array
    {
        $t = $this->findTemplate($id);
        if ($t->status === 'draft') {
            throw new AyniException('template_is_draft', 409, (string) trans('performance.forms.template_is_draft'));
        }
        $newer = DB::table('review_templates')->where('previous_version_id', $id)->whereNull('deleted_at')->where('status', 'draft')->value('id');
        if ($newer !== null) {
            throw new AyniException('draft_version_exists', 409, (string) trans('performance.forms.draft_version_exists'));
        }

        return DB::transaction(function () use ($id, $t): array {
            $newId = (string) DB::table('review_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $t->name,
                'description' => $t->description, 'rating_scale_id' => $t->rating_scale_id, 'status' => 'draft',
                'version' => (int) DB::table('review_templates')->where('name', $t->name)->max('version') + 1, 'previous_version_id' => $id]);
            $this->replaceSections($newId, $this->sectionsOf($id));
            $this->audit->record('review_template.new_version', 'review_template', $newId, null, ['previous_version_id' => $id]);

            return $this->template($newId);
        });
    }

    /**
     * Secciones con sus preguntas, como las guarda replaceSections().
     *
     * @return array<int, array<string, mixed>>
     */
    public function sectionsOf(string $templateId): array
    {
        $sections = DB::table('review_template_sections')->where('review_template_id', $templateId)->orderBy('sort_order')->get();
        $questions = DB::table('review_template_questions')->whereIn('review_template_section_id', $sections->pluck('id'))->orderBy('sort_order')->get()->groupBy('review_template_section_id');

        return $sections->map(fn (\stdClass $s): array => [
            'id' => (string) $s->id, 'title' => $s->title, 'kind' => $s->kind, 'weight' => $s->weight === null ? null : (string) $s->weight,
            'competencies_from_job_profile' => (bool) $s->competencies_from_job_profile, 'sort_order' => (int) $s->sort_order,
            'questions' => ($questions[$s->id] ?? collect())->map(fn (\stdClass $q): array => ['id' => (string) $q->id, 'text' => $q->text, 'kind' => $q->kind,
                'is_required' => (bool) $q->is_required, 'competency_id' => $q->competency_id, 'help_text' => $q->help_text,
                'applies_to' => $this->pgArray($q->applies_to)])->values()->all(),
        ])->all();
    }

    /**
     * @return array<int, array{value: string, label: string, description: string|null}>
     */
    public function levelsOf(?string $scaleId): array
    {
        if ($scaleId === null) {
            return [];
        }

        return DB::table('rating_scale_levels')->where('rating_scale_id', $scaleId)->orderBy('value')->get()
            ->map(fn (\stdClass $l): array => ['value' => (string) $l->value, 'label' => (string) $l->label, 'description' => $l->description])->all();
    }

    // ---------------------------------------------------------------- Internos

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validateSections(mixed $sections): array
    {
        if (! is_array($sections)) {
            throw ValidationException::withMessages(['sections' => [(string) trans('performance.forms.sections_invalid')]]);
        }
        $out = [];
        $errors = [];
        foreach (array_values($sections) as $i => $s) {
            if (! is_array($s) || ! in_array($s['kind'] ?? null, self::KINDS, true) || trim((string) ($s['title'] ?? '')) === '') {
                $errors["sections.{$i}"] = [(string) trans('performance.forms.section_invalid')];

                continue;
            }
            $weight = $s['weight'] ?? null;
            if ($weight !== null && (! is_numeric($weight) || (float) $weight < 0 || (float) $weight > 100)) {
                $errors["sections.{$i}.weight"] = [(string) trans('performance.forms.weight_invalid')];
            }
            $questions = [];
            foreach (array_values(is_array($s['questions'] ?? null) ? $s['questions'] : []) as $j => $q) {
                $kind = is_array($q) ? ($q['kind'] ?? 'rating') : null;
                if (! is_array($q) || trim((string) ($q['text'] ?? '')) === '' || ! in_array($kind, self::QUESTION_KINDS, true)) {
                    $errors["sections.{$i}.questions.{$j}"] = [(string) trans('performance.forms.question_invalid')];

                    continue;
                }
                $applies = $q['applies_to'] ?? null;
                if ($applies !== null && (! is_array($applies) || array_diff($applies, self::RELATIONSHIPS) !== [])) {
                    $errors["sections.{$i}.questions.{$j}.applies_to"] = [(string) trans('performance.forms.applies_invalid')];
                }
                $competency = $q['competency_id'] ?? null;
                if ($competency !== null && (! is_string($competency) || ! DB::table('competencies')->where('id', $competency)->whereNull('deleted_at')->exists())) {
                    $errors["sections.{$i}.questions.{$j}.competency_id"] = [(string) trans('validation.exists', ['attribute' => 'competency_id'])];
                }
                $questions[] = ['text' => trim((string) $q['text']), 'kind' => $kind, 'is_required' => (bool) ($q['is_required'] ?? true),
                    'competency_id' => $competency, 'help_text' => $q['help_text'] ?? null, 'applies_to' => is_array($applies) ? array_values($applies) : null];
            }
            $fromProfile = (bool) ($s['competencies_from_job_profile'] ?? false);
            if ($fromProfile && $s['kind'] !== 'competencies') {
                $errors["sections.{$i}.competencies_from_job_profile"] = [(string) trans('performance.forms.profile_only_competencies')];
            }
            $out[] = ['title' => trim((string) $s['title']), 'kind' => $s['kind'], 'weight' => $weight === null ? null : (string) $weight,
                'competencies_from_job_profile' => $fromProfile, 'questions' => $questions];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sections
     */
    private function replaceSections(string $templateId, array $sections): void
    {
        $old = DB::table('review_template_sections')->where('review_template_id', $templateId)->pluck('id');
        DB::table('review_template_questions')->whereIn('review_template_section_id', $old)->delete();
        DB::table('review_template_sections')->where('review_template_id', $templateId)->delete();
        $tenant = TenancyScope::requireTenant();
        foreach (array_values($sections) as $i => $s) {
            $sid = (string) DB::table('review_template_sections')->insertGetId(['tenant_id' => $tenant, 'review_template_id' => $templateId,
                'title' => $s['title'], 'kind' => $s['kind'], 'weight' => $s['weight'], 'sort_order' => $i + 1,
                'competencies_from_job_profile' => (bool) $s['competencies_from_job_profile']]);
            foreach (array_values($s['questions']) as $j => $q) {
                DB::table('review_template_questions')->insert(['tenant_id' => $tenant, 'review_template_section_id' => $sid, 'text' => $q['text'],
                    'kind' => $q['kind'], 'is_required' => (bool) $q['is_required'], 'competency_id' => $q['competency_id'], 'help_text' => $q['help_text'],
                    'applies_to' => $q['applies_to'] === null ? null : '{'.implode(',', $q['applies_to']).'}', 'sort_order' => $j + 1]);
            }
        }
    }

    private function assertPublishable(string $id, \stdClass $t): void
    {
        $sections = $this->sectionsOf($id);
        $rated = false;
        $weights = [];
        foreach ($sections as $s) {
            // OKR-5 · La sección de objetivos se califica con el cumplimiento del módulo de objetivos: no necesita preguntas.
            $hasRating = $s['competencies_from_job_profile'] || $s['kind'] === 'goals' || in_array('rating', array_column($s['questions'], 'kind'), true);
            $rated = $rated || $hasRating;
            if ($s['kind'] !== 'summary' && $s['weight'] !== null) {
                $weights[] = (float) $s['weight'];
            }
            if ($s['questions'] === [] && ! $s['competencies_from_job_profile'] && $s['kind'] !== 'goals') {
                throw ValidationException::withMessages(['sections' => [(string) trans('performance.forms.empty_section', ['section' => $s['title']])]]);
            }
        }
        if ($sections === []) {
            throw ValidationException::withMessages(['sections' => [(string) trans('performance.forms.sections_required')]]);
        }
        if ($rated && $t->rating_scale_id === null) {
            throw ValidationException::withMessages(['rating_scale_id' => [(string) trans('performance.forms.scale_required')]]);
        }
        // Si se ponderan las secciones, los pesos suman 100.
        if ($weights !== [] && abs(array_sum($weights) - 100) > 0.001) {
            throw ValidationException::withMessages(['sections' => [(string) trans('performance.forms.weights_sum')]]);
        }
    }

    private function scaleInUse(string $id): bool
    {
        return DB::table('review_templates')->where('rating_scale_id', $id)->whereNull('deleted_at')->whereIn('status', ['published', 'archived'])->exists();
    }

    private function findScale(string $id): \stdClass
    {
        $s = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('rating_scales')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($s === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $s;
    }

    private function findTemplate(string $id): \stdClass
    {
        $t = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('review_templates')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($t === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $t;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentScale(\stdClass $s): array
    {
        return ['id' => (string) $s->id, 'name' => (string) $s->name, 'description' => $s->description, 'min_value' => (string) $s->min_value,
            'max_value' => (string) $s->max_value, 'status' => (string) $s->status, 'levels' => $this->levelsOf((string) $s->id),
            'in_use' => $this->scaleInUse((string) $s->id), 'created_at' => $this->ts($s->created_at), 'updated_at' => $this->ts($s->updated_at)];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTemplate(\stdClass $t, bool $full): array
    {
        $allowed = ['draft' => ['publish', 'archive'], 'published' => ['archive', 'new-version'], 'archived' => ['new-version']][$t->status] ?? [];
        $scale = $t->rating_scale_id === null ? null : DB::table('rating_scales')->where('id', $t->rating_scale_id)->first();

        return ['id' => (string) $t->id, 'name' => (string) $t->name, 'description' => $t->description, 'rating_scale_id' => $t->rating_scale_id,
            'rating_scale' => $scale === null ? null : ['id' => (string) $scale->id, 'name' => (string) $scale->name, 'min_value' => (string) $scale->min_value,
                'max_value' => (string) $scale->max_value, 'levels' => $this->levelsOf((string) $scale->id)],
            'status' => (string) $t->status, 'version' => (int) $t->version, 'previous_version_id' => $t->previous_version_id,
            'published_at' => $this->ts($t->published_at), 'sections' => $full ? $this->sectionsOf((string) $t->id) : [],
            'in_use' => DB::table('performance_cycles')->where('review_template_id', $t->id)->whereNull('deleted_at')->exists(),
            'allowed_actions' => $allowed, 'created_at' => $this->ts($t->created_at), 'updated_at' => $this->ts($t->updated_at)];
    }

    /**
     * @return array<int, string>|null
     */
    private function pgArray(mixed $v): ?array
    {
        if ($v === null) {
            return null;
        }
        $v = trim((string) $v, '{}');

        return $v === '' ? [] : array_map(fn (string $x): string => trim($x, '"'), explode(',', $v));
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
