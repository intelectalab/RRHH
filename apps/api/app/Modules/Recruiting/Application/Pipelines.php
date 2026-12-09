<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-5 · Plantillas de proceso de selección (recruitment_pipelines) con sus etapas (pipeline_stages). Cada vacante usa
 * una plantilla (la que elige el reclutador o la de por defecto) y sus etapas son las columnas del tablero.
 *
 * - La plantilla de fábrica trae: nuevo, preselección, entrevista RRHH, entrevista técnica, evaluación, referencias,
 *   oferta y contratado. Descartado y retirado no son etapas: son estados finales de la postulación (ME-06).
 * - Cada etapa puede tener acciones automáticas al entrar: un mensaje al candidato y una tarea para el reclutador.
 * - Una etapa con postulaciones abiertas no se quita (409 stage_in_use).
 */
final class Pipelines
{
    public const KINDS = ['new', 'screening', 'interview', 'assessment', 'references', 'offer', 'hired', 'custom'];

    /** Orden del embudo por tipo de etapa (para avisos por etapa e indicadores). */
    public const KIND_ORDER = ['new' => 0, 'screening' => 1, 'interview' => 2, 'assessment' => 3, 'references' => 4, 'custom' => 4, 'offer' => 5, 'hired' => 6];

    public function __construct(private readonly AuditLogger $audit) {}

    /** Plantilla por defecto de la organización; se crea con las etapas de fábrica si no hay ninguna. */
    public function defaultId(): string
    {
        $id = DB::table('recruitment_pipelines')->whereNull('deleted_at')->where('is_default', true)->orderBy('created_at')->value('id');
        if ($id !== null) {
            return (string) $id;
        }
        $id = (string) DB::table('recruitment_pipelines')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
            'name' => (string) trans('recruiting.pipelines.default_name'), 'is_default' => true]);
        foreach ([['new', 'new'], ['screening', 'screening'], ['interview', 'hr_interview'], ['interview', 'technical_interview'],
            ['assessment', 'assessment'], ['references', 'references'], ['offer', 'offer'], ['hired', 'hired']] as $i => [$kind, $key]) {
            DB::table('pipeline_stages')->insert(['tenant_id' => TenancyScope::requireTenant(), 'recruitment_pipeline_id' => $id,
                'name' => (string) trans('recruiting.pipelines.stages.'.$key), 'kind' => $kind, 'sort_order' => $i + 1]);
        }

        return $id;
    }

    /**
     * Plantilla de una vacante (asigna la de por defecto si no tiene).
     */
    public function forRequisition(\stdClass $r): string
    {
        if ($r->recruitment_pipeline_id !== null) {
            return (string) $r->recruitment_pipeline_id;
        }
        $id = $this->defaultId();
        DB::table('job_requisitions')->where('id', $r->id)->update(['recruitment_pipeline_id' => $id]);
        $r->recruitment_pipeline_id = $id;

        return $id;
    }

    /**
     * @return list<\stdClass>
     */
    public function stages(string $pipelineId): array
    {
        return array_values(DB::table('pipeline_stages')->where('recruitment_pipeline_id', $pipelineId)->whereNull('deleted_at')
            ->orderBy('sort_order')->get()->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->defaultId();

        return array_values(DB::table('recruitment_pipelines')->whereNull('deleted_at')->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn ($p) => $this->present($p))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $name = $this->name($input, true);
        $stages = $this->validatedStages($input['stages'] ?? null);

        return DB::transaction(function () use ($name, $stages, $input): array {
            $this->defaultId();
            $id = (string) DB::table('recruitment_pipelines')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $name, 'is_default' => false]);
            $this->saveStages($id, $stages);
            if (($input['is_default'] ?? false) === true) {
                $this->makeDefault($id);
            }
            $this->audit->record('recruitment_pipeline.created', 'recruitment_pipeline', $id, null, ['name' => $name, 'stages' => array_column($stages, 'name')]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, ?string $userId): array
    {
        $p = $this->find($id);
        $name = array_key_exists('name', $input) ? $this->name($input, true) : null;
        $stages = array_key_exists('stages', $input) ? $this->validatedStages($input['stages']) : null;

        return DB::transaction(function () use ($id, $p, $name, $stages, $input): array {
            if ($name !== null) {
                DB::table('recruitment_pipelines')->where('id', $id)->update(['name' => $name]);
            }
            if ($stages !== null) {
                $this->saveStages($id, $stages);
            }
            if (($input['is_default'] ?? false) === true) {
                $this->makeDefault($id);
            }
            $this->audit->record('recruitment_pipeline.updated', 'recruitment_pipeline', $id, ['name' => $p->name],
                array_filter(['name' => $name, 'stages' => $stages === null ? null : array_column($stages, 'name')]));

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $p): array
    {
        $stages = $this->stages((string) $p->id);
        $open = DB::table('applications')->whereIn('pipeline_stage_id', array_map(fn ($s) => $s->id, $stages))->whereNull('deleted_at')
            ->whereIn('status', ['new', 'active', 'offer'])->selectRaw('pipeline_stage_id, count(*) AS n')->groupBy('pipeline_stage_id')->pluck('n', 'pipeline_stage_id');

        return ['id' => (string) $p->id, 'name' => (string) $p->name, 'is_default' => (bool) $p->is_default,
            'stages' => array_map(fn ($s) => ['id' => (string) $s->id, 'name' => (string) $s->name, 'kind' => (string) $s->kind, 'sort_order' => (int) $s->sort_order,
                'sla_days' => $s->sla_days === null ? null : (int) $s->sla_days, 'automation' => $s->automation === null ? null : json_decode((string) $s->automation, true),
                'open_applications' => (int) ($open[$s->id] ?? 0)], $stages),
            'requisitions' => DB::table('job_requisitions')->where('recruitment_pipeline_id', $p->id)->whereNull('deleted_at')->count(),
            'created_at' => $p->created_at === null ? null : CarbonImmutable::parse((string) $p->created_at)->toIso8601String(),
            'updated_at' => $p->updated_at === null ? null : CarbonImmutable::parse((string) $p->updated_at)->toIso8601String()];
    }

    public function find(string $id): \stdClass
    {
        $p = DB::table('recruitment_pipelines')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function name(array $input, bool $required): string
    {
        $name = is_string($input['name'] ?? null) ? trim((string) $input['name']) : '';
        if (($required && $name === '') || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => [(string) trans('validation.required', ['attribute' => 'name'])]]);
        }

        return $name;
    }

    /**
     * @return list<array{id: string|null, name: string, kind: string, sla_days: int|null, automation: string|null}>
     */
    private function validatedStages(mixed $stages): array
    {
        if (! is_array($stages) || ! array_is_list($stages) || count($stages) < 2 || count($stages) > 20) {
            throw ValidationException::withMessages(['stages' => [(string) trans('recruiting.pipelines.invalid_stages')]]);
        }
        $out = [];
        $errors = [];
        foreach ($stages as $i => $s) {
            $name = is_array($s) && is_string($s['name'] ?? null) ? trim((string) $s['name']) : '';
            $kind = is_array($s) ? ($s['kind'] ?? 'custom') : null;
            $sla = is_array($s) ? ($s['sla_days'] ?? null) : null;
            $auto = is_array($s) ? ($s['automation'] ?? null) : null;
            if ($name === '' || mb_strlen($name) > 80 || ! in_array($kind, self::KINDS, true) || ($sla !== null && (! is_int($sla) || $sla < 0 || $sla > 365))) {
                $errors["stages.{$i}"] = [(string) trans('recruiting.pipelines.invalid_stage')];

                continue;
            }
            if ($auto !== null && (! is_array($auto) || array_diff(array_keys($auto), ['candidate_message', 'recruiter_task']) !== []
                || array_filter($auto, fn ($v) => $v !== null && (! is_string($v) || mb_strlen($v) > 2000)) !== [])) {
                $errors["stages.{$i}.automation"] = [(string) trans('recruiting.pipelines.invalid_automation')];

                continue;
            }
            $auto = is_array($auto) ? array_filter($auto, fn ($v) => is_string($v) && trim($v) !== '') : [];
            $out[] = ['id' => is_string($s['id'] ?? null) ? (string) $s['id'] : null, 'name' => $name, 'kind' => (string) $kind,
                'sla_days' => $sla === null ? null : (int) $sla, 'automation' => $auto === [] ? null : (string) json_encode($auto)];
        }
        $kinds = array_column($out, 'kind');
        if ($errors === [] && (count(array_keys($kinds, 'new', true)) !== 1 || $kinds[0] !== 'new' || count(array_keys($kinds, 'hired', true)) > 1)) {
            $errors['stages'] = [(string) trans('recruiting.pipelines.new_first')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * Reemplaza las etapas: conserva las que vienen con id, crea las nuevas y quita las que faltan (si no tienen
     * postulaciones abiertas).
     *
     * @param  list<array{id: string|null, name: string, kind: string, sla_days: int|null, automation: string|null}>  $stages
     */
    private function saveStages(string $pipelineId, array $stages): void
    {
        $existing = DB::table('pipeline_stages')->where('recruitment_pipeline_id', $pipelineId)->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (string) $v)->all();
        $kept = [];
        foreach ($stages as $i => $s) {
            $row = ['name' => $s['name'], 'kind' => $s['kind'], 'sla_days' => $s['sla_days'], 'automation' => $s['automation'], 'sort_order' => $i + 1];
            if ($s['id'] !== null && in_array($s['id'], $existing, true)) {
                DB::table('pipeline_stages')->where('id', $s['id'])->update($row);
                $kept[] = $s['id'];
            } else {
                DB::table('pipeline_stages')->insert(['tenant_id' => TenancyScope::requireTenant(), 'recruitment_pipeline_id' => $pipelineId] + $row);
            }
        }
        $removed = array_values(array_diff($existing, $kept));
        if ($removed !== [] && DB::table('applications')->whereIn('pipeline_stage_id', $removed)->whereNull('deleted_at')->whereIn('status', ['new', 'active', 'offer'])->exists()) {
            throw new AyniException('stage_in_use', 409, (string) trans('recruiting.pipelines.stage_in_use'));
        }
        if ($removed !== []) {
            DB::table('pipeline_stages')->whereIn('id', $removed)->update(['deleted_at' => now()]);
        }
    }

    private function makeDefault(string $id): void
    {
        DB::table('recruitment_pipelines')->where('id', '<>', $id)->update(['is_default' => false]);
        DB::table('recruitment_pipelines')->where('id', $id)->update(['is_default' => true]);
    }
}
