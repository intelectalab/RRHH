<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ObjectiveProgress;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Talent\CompetencyLevels;
use Illuminate\Support\Facades\DB;

/**
 * CMP-2 · CMP-4 · Niveles de competencia por persona y brechas frente al perfil de su puesto.
 *
 * - RN-CMP-02: cada nivel guarda fuente, fecha y autor; el vigente es el más reciente de la fuente de mayor jerarquía
 *   (evaluación > evaluación técnica > certificación > curso > jefe). Así la brecha se actualiza con la última
 *   evaluación publicada en cuanto el módulo de desempeño la registra por el puerto CompetencyLevels.
 * - RN-CMP-03: brecha = nivel requerido − nivel actual; sin nivel actual se informa «sin evaluar», nunca cero.
 * - RN-CMP-05: el nivel guarda la versión y el máximo de la escala con que se registró.
 */
final class CompetencyGaps implements CompetencyLevels
{
    /** Jerarquía de fuentes (mayor primero). */
    public const SOURCE_RANK = ['review' => 5, 'assessment' => 4, 'certification' => 3, 'course' => 2, 'manager' => 1];

    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    public function record(string $employmentId, string $competencyId, string $level, string $source, string $assessedOn, ?string $recordedByUserId = null, ?string $reviewId = null, ?string $comment = null): string
    {
        if (! isset(self::SOURCE_RANK[$source])) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.source_invalid'));
        }
        $competency = DB::table('competencies')->where('id', $competencyId)->whereNull('deleted_at')->first(['id', 'scale_version', 'status']);
        if ($competency === null) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.unknown'));
        }
        $max = (int) DB::table('competency_levels')->where('competency_id', $competencyId)->where('scale_version', $competency->scale_version)->max('level');
        if (! is_numeric($level) || ObjectiveProgress::compare($level, '0') <= 0 || ($max > 0 && ObjectiveProgress::compare($level, (string) $max) > 0)) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.level_out_of_scale', ['max' => $max]));
        }

        $run = function () use ($employmentId, $competencyId, $level, $source, $assessedOn, $recordedByUserId, $reviewId, $comment, $competency, $max): string {
            $id = (string) DB::table('employment_competency_levels')->insertGetId([
                'tenant_id' => DB::table('employments')->where('id', $employmentId)->value('tenant_id'),
                'employment_id' => $employmentId, 'competency_id' => $competencyId, 'level' => $level, 'assessed_on' => $assessedOn,
                'source' => $source, 'review_id' => $reviewId, 'scale_version' => (int) $competency->scale_version, 'scale_max' => $max > 0 ? $max : null,
                'recorded_by_user_id' => $recordedByUserId, 'comment' => $comment,
            ]);
            $this->audit->record('performance.competency_level.recorded', 'employment_competency_level', $id, null,
                ['employment_id' => $employmentId, 'competency_id' => $competencyId, 'level' => $level, 'source' => $source, 'assessed_on' => $assessedOn]);
            $this->outbox->record(DomainEventTypes::COMPETENCY_LEVEL_RECORDED, 'employment', $employmentId,
                ['employment_id' => $employmentId, 'competency_id' => $competencyId, 'level' => $level, 'source' => $source]);

            return $id;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    public function current(string $employmentId): array
    {
        $rows = DB::table('employment_competency_levels')->where('employment_id', $employmentId)
            ->orderByDesc('assessed_on')->orderByDesc('created_at')->get(['competency_id', 'level', 'source', 'assessed_on', 'scale_max']);
        $best = [];
        foreach ($rows as $r) {
            $key = (string) $r->competency_id;
            $rank = self::SOURCE_RANK[(string) $r->source] ?? 0;
            if (! isset($best[$key]) || $rank > (self::SOURCE_RANK[$best[$key]['source']] ?? 0)) {
                $best[$key] = ['level' => $this->num((string) $r->level), 'source' => (string) $r->source, 'assessed_on' => substr((string) $r->assessed_on, 0, 10), 'scale_max' => $r->scale_max === null ? null : (int) $r->scale_max];
            }
        }

        return $best;
    }

    /**
     * Perfil vigente del puesto (competencia => nivel requerido y peso).
     *
     * @return list<array{competency_id: string, code: string, name: string, family: ?string, scope: string, required_level: int, weight: ?string}>
     */
    public function requirements(string $jobProfileId): array
    {
        return array_values(DB::table('job_profile_competencies as r')->join('competencies as c', 'c.id', '=', 'r.competency_id')
            ->where('r.job_profile_id', $jobProfileId)->whereNull('c.deleted_at')->orderBy('c.name')
            ->get(['r.competency_id', 'c.code', 'c.name', 'c.family', 'c.scope', 'r.required_level', 'r.weight'])
            ->map(fn ($r): array => ['competency_id' => (string) $r->competency_id, 'code' => (string) $r->code, 'name' => (string) $r->name,
                'family' => $r->family, 'scope' => (string) $r->scope, 'required_level' => (int) $r->required_level, 'weight' => $r->weight === null ? null : $this->num((string) $r->weight)])->all());
    }

    /**
     * RN-CMP-03 · Brechas de una persona frente al perfil de su puesto vigente.
     *
     * @return array{job_profile_id: ?string, job_profile_name: ?string, items: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function forEmployment(string $employmentId): array
    {
        $profile = $this->access->currentJobProfile($employmentId);
        $current = $this->current($employmentId);
        $items = [];
        $summary = ['required' => 0, 'met' => 0, 'below' => 0, 'not_assessed' => 0];
        foreach ($profile === null ? [] : $this->requirements($profile) as $req) {
            $now = $current[$req['competency_id']] ?? null;
            $gap = $now === null ? null : $this->num(ObjectiveProgress::minus((string) $req['required_level'], $now['level']));
            $state = $now === null ? 'not_assessed' : (ObjectiveProgress::compare((string) $gap, '0') > 0 ? 'below' : 'met');
            $summary['required']++;
            $summary[$state]++;
            $items[] = $req + [
                'current_level' => $now['level'] ?? null, 'source' => $now['source'] ?? null, 'assessed_on' => $now['assessed_on'] ?? null,
                'gap' => $gap, 'state' => $state,
            ];
            unset($current[$req['competency_id']]);
        }
        // Competencias con nivel registrado que el perfil no pide: se muestran sin brecha.
        foreach ($current as $competencyId => $now) {
            $c = DB::table('competencies')->where('id', $competencyId)->first(['code', 'name', 'family', 'scope']);
            if ($c === null) {
                continue;
            }
            $items[] = ['competency_id' => $competencyId, 'code' => (string) $c->code, 'name' => (string) $c->name, 'family' => $c->family, 'scope' => (string) $c->scope,
                'required_level' => null, 'weight' => null, 'current_level' => $now['level'], 'source' => $now['source'], 'assessed_on' => $now['assessed_on'], 'gap' => null, 'state' => 'not_required'];
        }

        return [
            'job_profile_id' => $profile,
            'job_profile_name' => $profile === null ? null : DB::table('job_profiles')->where('id', $profile)->value('name'),
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * CMP-4 · Brechas agregadas por competencia de un conjunto de personas (equipo o unidad).
     *
     * @param  list<string>  $employments
     * @return list<array<string, mixed>>
     */
    public function aggregate(array $employments): array
    {
        $agg = [];
        foreach ($employments as $employmentId) {
            foreach ($this->forEmployment($employmentId)['items'] as $item) {
                if ($item['required_level'] === null) {
                    continue;
                }
                $key = (string) $item['competency_id'];
                $agg[$key] ??= ['competency_id' => $key, 'code' => $item['code'], 'name' => $item['name'], 'family' => $item['family'],
                    'people' => 0, 'below' => 0, 'met' => 0, 'not_assessed' => 0, 'gap_sum' => '0', 'gap_count' => 0];
                $agg[$key]['people']++;
                $agg[$key][$item['state']]++;
                if ($item['gap'] !== null && ObjectiveProgress::compare((string) $item['gap'], '0') > 0) {
                    $agg[$key]['gap_sum'] = ObjectiveProgress::sum($agg[$key]['gap_sum'], (string) $item['gap']);
                    $agg[$key]['gap_count']++;
                }
            }
        }
        $out = array_map(function (array $a): array {
            $a['avg_gap'] = $a['gap_count'] > 0 ? $this->num((string) ObjectiveProgress::average($a['gap_sum'], $a['gap_count'])) : null;
            unset($a['gap_sum'], $a['gap_count']);

            return $a;
        }, array_values($agg));
        usort($out, fn (array $x, array $y): int => [$y['below'], $x['name']] <=> [$x['below'], $y['name']]);

        return $out;
    }

    private function num(string $s): string
    {
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
