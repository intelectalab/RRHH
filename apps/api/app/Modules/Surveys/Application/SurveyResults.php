<?php

namespace App\Modules\Surveys\Application;

use App\Modules\Surveys\Domain\Anonymity;
use App\Modules\Surveys\Domain\Enps;
use App\Shared\Exceptions\AyniException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ENC-4 · ENC-5 · ENC-6 · Resultados agregados con anonimato real.
 *
 *  - Todo resultado sale de survey_responses/survey_answers, que no tienen columnas de identidad: no existe consulta
 *    que una una respuesta anónima con una persona.
 *  - RN-ENC-02 · Nada se muestra para un conjunto con menos respuestas que el umbral (mínimo de la plataforma 3).
 *  - RN-ENC-03 · Un filtro (empresa, sede o unidad) solo procede si lo filtrado y su complemento cumplen el umbral; en
 *    el mapa de calor y en los desgloses se ocultan también los segmentos complementarios.
 *  - Las unidades bajo el umbral se agrupan con su unidad superior.
 *  - RN-ENC-08 · Los comentarios abiertos solo con el permiso de comentarios, agrupados al nivel que cumple el umbral
 *    y ordenados por texto (no por orden de envío).
 *  - Los jefes ven resultados publicados y solo de las unidades de su equipo; RRHH, de toda la organización.
 *  - Los puntajes por dimensión van de 0 a 100: cada respuesta de escala se lleva a esa escala ((v − mín) / (máx − mín)).
 */
final class SurveyResults
{
    public const RESULTS = 'engagement.surveys.results';

    private const VIEWABLE = ['closed', 'results_published', 'archived'];

    public function __construct(
        private readonly Surveys $surveys,
        private readonly SurveyAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function results(string $id, string $userId, array $filters): array
    {
        $s = $this->surveys->find($id);
        [$ids, $n, $total, $k, $insufficient] = $this->base($s, $userId, $filters);
        $out = ['survey_id' => $id, 'title' => (string) $s->title, 'status' => (string) $s->status, 'is_anonymous' => (bool) $s->is_anonymous,
            'threshold' => $k, 'responses' => $insufficient ? null : $n, 'insufficient' => $insufficient, 'filters' => $this->filterEcho($filters),
            'participation' => $this->surveys->participation($id)['participation_pct'], 'dimensions' => [], 'questions' => [], 'enps' => null, 'previous' => null];
        if ($insufficient) {
            return $out;
        }
        $dims = $this->dimensionScores($ids);
        $previous = $this->previous($s);
        $prevDims = [];
        if ($previous !== null) {
            [$pIds, $pn, , , $pInsufficient] = $this->base($previous, $userId, $filters, true);
            $prevDims = $pInsufficient ? [] : $this->dimensionScores($pIds);
            $out['previous'] = ['survey_id' => (string) $previous->id, 'title' => (string) $previous->title, 'responses' => $pInsufficient ? null : $pn];
        }
        foreach ($dims as $dim => $d) {
            $ok = $d['n'] >= $k;
            $prev = $prevDims[$dim] ?? null;
            $prevScore = $prev !== null && $prev['n'] >= $k ? $prev['score'] : null;
            $out['dimensions'][] = ['dimension' => $dim, 'name' => $this->dimensionName($dim), 'score' => $ok ? $d['score'] : null, 'responses' => $ok ? $d['n'] : null,
                'insufficient' => ! $ok, 'previous_score' => $prevScore, 'delta' => $ok && $prevScore !== null ? bcsub(SurveyAccess::decimal($d['score']), SurveyAccess::decimal($prevScore), 1) : null];
        }
        $out['questions'] = $this->questionStats($s, $ids, $k);
        $enps = $this->enpsOf($ids);
        $out['enps'] = $enps['responses'] === 0 ? null : ($enps['responses'] >= $k ? $enps : ['insufficient' => true]);

        return $out;
    }

    /**
     * ENC-6 · Mapa de calor: filas por unidad (agrupadas hacia arriba si no cumplen el umbral), columnas por dimensión.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function heatmap(string $id, string $userId, array $filters): array
    {
        $s = $this->surveys->find($id);
        $filters = array_intersect_key($filters, array_flip(['legal_entity_id', 'site_id']));
        [$ids, $n, , $k, $insufficient] = $this->base($s, $userId, $filters);
        $dimensions = $this->surveys->array($s->dimensions);
        $out = ['survey_id' => $id, 'threshold' => $k, 'insufficient' => $insufficient, 'dimensions' => array_map(fn (string $d): array => ['dimension' => $d, 'name' => $this->dimensionName($d)], $dimensions),
            'organization' => [], 'rows' => []];
        if ($insufficient) {
            return $out;
        }
        $org = $this->dimensionScores($ids);
        foreach ($dimensions as $d) {
            $out['organization'][$d] = isset($org[$d]) && $org[$d]['n'] >= $k ? $org[$d]['score'] : null;
        }
        // Respuestas por unidad y sumas por unidad y dimensión.
        $perUnit = DB::table('survey_responses')->whereIn('id', $ids)->selectRaw('segment_org_unit_id as unit, count(*) as n')->groupBy('segment_org_unit_id')->get();
        $counts = [];
        foreach ($perUnit as $r) {
            $counts[$r->unit === null ? Anonymity::REST : (string) $r->unit] = (int) $r->n;
        }
        $cells = DB::table('survey_answers as a')->join('survey_questions as q', 'q.id', '=', 'a.survey_question_id')->join('survey_responses as r', 'r.id', '=', 'a.survey_response_id')
            ->whereIn('a.survey_response_id', $ids)->whereIn('q.kind', ['scale', 'matrix'])->whereNotNull('q.dimension')
            ->selectRaw('r.segment_org_unit_id as unit, q.dimension, sum((a.value_numeric - q.scale_min) * 100.0 / nullif(q.scale_max - q.scale_min, 0)) as s, count(*) as c, count(distinct a.survey_response_id) as n')
            ->groupBy('r.segment_org_unit_id', 'q.dimension')->get();
        $group = Anonymity::rollUp($counts, $this->surveys->unitParents(), $k);
        $agg = [];
        foreach ($cells as $c) {
            $g = $group[$c->unit === null ? Anonymity::REST : (string) $c->unit] ?? Anonymity::REST;
            $agg[$g][$c->dimension]['s'] = bcadd($agg[$g][$c->dimension]['s'] ?? '0', SurveyAccess::decimal($c->s), 6);
            $agg[$g][$c->dimension]['c'] = ($agg[$g][$c->dimension]['c'] ?? 0) + (int) $c->c;
            $agg[$g][$c->dimension]['n'] = ($agg[$g][$c->dimension]['n'] ?? 0) + (int) $c->n;
        }
        $groupCounts = [];
        foreach ($group as $unit => $g) {
            $groupCounts[$g] = ($groupCounts[$g] ?? 0) + ($counts[$unit] ?? 0);
        }
        $hidden = Anonymity::suppressed($groupCounts, $k);
        $names = $this->surveys->unitNames();
        foreach ($groupCounts as $g => $gn) {
            $insufficientRow = in_array((string) $g, $hidden, true);
            $row = ['org_unit_id' => $g === Anonymity::REST ? null : (string) $g, 'name' => $g === Anonymity::REST ? (string) trans('surveys.results.rest') : ($names[$g] ?? (string) $g),
                'grouped' => count(array_filter($group, fn (string $x): bool => $x === (string) $g)) > 1 || ! isset($counts[$g]),
                'responses' => $insufficientRow ? null : $gn, 'insufficient' => $insufficientRow, 'cells' => []];
            foreach ($dimensions as $d) {
                $cell = $agg[$g][$d] ?? null;
                $ok = ! $insufficientRow && $cell !== null && $cell['n'] >= $k && $cell['c'] > 0;
                $score = $ok ? bcdiv((string) $cell['s'], (string) $cell['c'], 1) : null;
                $orgScore = $out['organization'][$d] ?? null;
                $row['cells'][] = ['dimension' => $d, 'score' => $score, 'delta' => $score !== null && $orgScore !== null ? bcsub($score, SurveyAccess::decimal($orgScore), 1) : null, 'insufficient' => ! $ok];
            }
            $out['rows'][] = $row;
        }
        usort($out['rows'], fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $out;
    }

    /**
     * RN-ENC-08 · Comentarios abiertos del conjunto (que cumple el umbral), por pregunta y ordenados por texto.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function comments(string $id, string $userId, array $filters): array
    {
        $s = $this->surveys->find($id);
        [$ids, $n, , $k, $insufficient] = $this->base($s, $userId, $filters);
        $out = ['survey_id' => $id, 'threshold' => $k, 'insufficient' => $insufficient, 'questions' => []];
        if ($insufficient) {
            return $out;
        }
        $rows = DB::table('survey_answers as a')->join('survey_questions as q', 'q.id', '=', 'a.survey_question_id')
            ->whereIn('a.survey_response_id', $ids)->where('q.kind', 'text')->whereNotNull('a.value_text')->where('a.value_text', '<>', '')
            ->orderBy('q.sort_order')->orderBy('a.value_text')->get(['q.id', 'q.text', 'q.dimension', 'a.value_text']);
        $byQuestion = [];
        foreach ($rows as $r) {
            $byQuestion[(string) $r->id]['question_id'] = (string) $r->id;
            $byQuestion[(string) $r->id]['text'] = (string) $r->text;
            $byQuestion[(string) $r->id]['dimension'] = $r->dimension;
            $byQuestion[(string) $r->id]['comments'][] = (string) $r->value_text;
        }
        foreach ($byQuestion as $q) {
            // Una pregunta con menos comentarios que el umbral tampoco se muestra (un área podría reconocer el estilo).
            $out['questions'][] = count($q['comments']) >= $k ? $q + ['insufficient' => false] : ['question_id' => $q['question_id'], 'text' => $q['text'], 'dimension' => $q['dimension'], 'comments' => [], 'insufficient' => true];
        }

        return $out;
    }

    /**
     * ENC-5 · eNPS de la encuesta y su desglose por segmento.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function enps(string $id, string $userId, array $filters): array
    {
        $s = $this->surveys->find($id);
        $by = is_string($filters['by'] ?? null) ? $filters['by'] : 'org_unit';
        if (! in_array($by, ['org_unit', 'site', 'legal_entity', 'tenure_band'], true)) {
            throw SurveyAccess::invalid('by', (string) trans('surveys.validation.segment_invalid'));
        }
        [$ids, $n, , $k, $insufficient] = $this->base($s, $userId, []);
        $out = ['survey_id' => $id, 'threshold' => $k, 'insufficient' => $insufficient, 'enps' => null, 'by' => $by, 'segments' => []];
        if ($insufficient) {
            return $out;
        }
        $overall = $this->enpsOf($ids);
        if ($overall['responses'] < $k) {
            return ['insufficient' => true] + $out;
        }
        $out['enps'] = $overall;
        $column = ['org_unit' => 'r.segment_org_unit_id', 'site' => 'r.segment_site_id', 'legal_entity' => 'r.segment_legal_entity_id', 'tenure_band' => 'r.tenure_band'][$by];
        $rows = DB::table('survey_answers as a')->join('survey_questions as q', 'q.id', '=', 'a.survey_question_id')->join('survey_responses as r', 'r.id', '=', 'a.survey_response_id')
            ->whereIn('a.survey_response_id', $ids)->where('q.kind', 'enps')->get([DB::raw("{$column} as seg"), 'a.value_numeric']);
        $values = [];
        foreach ($rows as $r) {
            $values[$r->seg === null ? Anonymity::REST : (string) $r->seg][] = (string) $r->value_numeric;
        }
        $counts = array_map('count', $values);
        if ($by === 'org_unit') {
            $group = Anonymity::rollUp($counts, $this->surveys->unitParents(), $k);
            $grouped = [];
            foreach ($values as $unit => $v) {
                $grouped[$group[$unit] ?? Anonymity::REST] = [...($grouped[$group[$unit] ?? Anonymity::REST] ?? []), ...$v];
            }
            $values = $grouped;
            $counts = array_map('count', $values);
        }
        $hidden = Anonymity::suppressed($counts, $k);
        $names = $this->segmentNames($by);
        foreach ($values as $seg => $v) {
            $hide = in_array((string) $seg, $hidden, true);
            $out['segments'][] = ['segment' => $seg === Anonymity::REST ? null : (string) $seg, 'name' => $seg === Anonymity::REST ? (string) trans('surveys.results.rest') : ($names[$seg] ?? (string) trans("surveys.tenure.{$seg}")),
                'insufficient' => $hide, 'enps' => $hide ? null : Enps::compute($v)];
        }
        usort($out['segments'], fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $out;
    }

    /**
     * ENC-5 · Tendencia del eNPS entre mediciones sucesivas (encuestas cerradas con pregunta de eNPS).
     *
     * @return array<string, mixed>
     */
    public function trend(string $userId, ?string $kind): array
    {
        $q = DB::table('surveys as s')->whereNull('s.deleted_at')->whereIn('s.status', self::VIEWABLE)
            ->whereExists(fn (Builder $w) => $w->select(DB::raw(1))->from('survey_questions as q')->whereColumn('q.survey_id', 's.id')->where('q.kind', 'enps')->whereNull('q.deleted_at'));
        if ($kind !== null && $kind !== '') {
            if (! in_array($kind, Surveys::KINDS, true)) {
                throw SurveyAccess::invalid('kind', (string) trans('surveys.validation.kind_invalid'));
            }
            $q->where('s.kind', $kind);
        }
        $points = [];
        $prev = null;
        foreach ($q->orderBy('s.closed_at')->orderBy('s.created_at')->limit(40)->get(['s.*']) as $s) {
            if (! $this->canSee($s, $userId)) {
                continue;
            }
            [$ids, , , $k, $insufficient] = $this->base($s, $userId, [], true);
            $e = $insufficient ? null : $this->enpsOf($ids);
            $ok = $e !== null && $e['responses'] >= $k;
            $score = $ok ? $e['score'] : null;
            $points[] = ['survey_id' => (string) $s->id, 'title' => (string) $s->title, 'kind' => (string) $s->kind, 'closed_at' => $s->closed_at === null ? null : now()->parse((string) $s->closed_at)->toIso8601String(),
                'responses' => $ok ? $e['responses'] : null, 'score' => $score, 'insufficient' => ! $ok, 'change' => $score !== null && $prev !== null ? bcsub($score, $prev, 1) : null];
            if ($score !== null) {
                $prev = $score;
            }
        }

        return ['kind' => $kind, 'points' => $points];
    }

    /**
     * Puntaje de una dimensión en un conjunto de respuestas (línea base y medición siguiente de un plan de acción).
     */
    public function dimensionScore(\stdClass $s, string $dimension, ?string $orgUnitId): ?string
    {
        $k = Anonymity::threshold((int) $s->min_responses_per_segment);
        $q = DB::table('survey_responses')->where('survey_id', $s->id);
        if ($orgUnitId !== null) {
            $q->whereIn('segment_org_unit_id', $this->access->withDescendants($orgUnitId));
        }
        $ids = array_values($q->pluck('id')->map(fn ($v): string => (string) $v)->all());
        if (count($ids) < $k) {
            return null;
        }
        $d = $this->dimensionScores($ids)[$dimension] ?? null;

        return $d !== null && $d['n'] >= $k ? $d['score'] : null;
    }

    /**
     * La medición anterior: la versión previa o la última del mismo tipo (o plantilla) ya cerrada.
     */
    public function previous(\stdClass $s): ?\stdClass
    {
        if ($s->previous_version_id !== null) {
            $p = DB::table('surveys')->where('id', $s->previous_version_id)->whereIn('status', self::VIEWABLE)->whereNull('deleted_at')->first();
            if ($p !== null) {
                return $p;
            }
        }
        $q = DB::table('surveys')->where('id', '<>', $s->id)->whereIn('status', self::VIEWABLE)->whereNull('deleted_at')
            ->where('closed_at', '<', $s->closed_at ?? now());
        $s->template_code !== null ? $q->where('template_code', $s->template_code) : $q->where('kind', $s->kind);

        return $q->orderByDesc('closed_at')->first();
    }

    /**
     * La medición siguiente (para comparar un plan de acción).
     */
    public function next(\stdClass $s): ?\stdClass
    {
        $q = DB::table('surveys')->where('id', '<>', $s->id)->whereIn('status', self::VIEWABLE)->whereNull('deleted_at')
            ->where('closed_at', '>', $s->closed_at ?? now());
        $q->where(fn ($w) => $w->where('previous_version_id', $s->id)->orWhere(fn ($x) => $s->template_code !== null ? $x->where('template_code', $s->template_code) : $x->where('kind', $s->kind)));

        return $q->orderBy('closed_at')->first();
    }

    // ── Base del cálculo ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Respuestas del alcance y los filtros, con el umbral aplicado.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: list<string>, 1: int, 2: int, 3: int, 4: bool}
     */
    private function base(\stdClass $s, string $userId, array $filters, bool $silent = false): array
    {
        $k = Anonymity::threshold((int) $s->min_responses_per_segment);
        if (! $silent) {
            if (! in_array($s->status, self::VIEWABLE, true)) {
                throw new AyniException('results_not_available', 409, (string) trans('surveys.results.not_available'));
            }
            if (! $this->canSee($s, $userId)) {
                throw SurveyAccess::notFound();
            }
        }
        $units = $this->access->units($userId, self::RESULTS);
        $scoped = DB::table('survey_responses')->where('survey_id', $s->id);
        if ($units !== null) {
            $scoped->whereIn('segment_org_unit_id', $units === [] ? ['00000000-0000-0000-0000-000000000000'] : $units);
        }
        $total = (int) (clone $scoped)->count();
        $filtered = clone $scoped;
        $hasFilter = false;
        foreach (['legal_entity_id' => 'segment_legal_entity_id', 'site_id' => 'segment_site_id'] as $f => $col) {
            if (isset($filters[$f]) && $filters[$f] !== '') {
                if (! SurveyAccess::isUuid($filters[$f])) {
                    throw SurveyAccess::invalid($f, (string) trans('surveys.validation.reference_invalid'));
                }
                $filtered->where($col, $filters[$f]);
                $hasFilter = true;
            }
        }
        if (isset($filters['org_unit_id']) && $filters['org_unit_id'] !== '') {
            if (! SurveyAccess::isUuid($filters['org_unit_id'])) {
                throw SurveyAccess::invalid('org_unit_id', (string) trans('surveys.validation.reference_invalid'));
            }
            $filtered->whereIn('segment_org_unit_id', $this->access->withDescendants((string) $filters['org_unit_id']));
            $hasFilter = true;
        }
        $ids = $filtered->pluck('id')->map(fn ($v): string => (string) $v)->all();
        $n = count($ids);
        $insufficient = $n < $k || ($hasFilter && ! Anonymity::filterAllowed($n, $total, $k));

        return [$insufficient ? [] : array_values($ids), $n, $total, $k, $insufficient];
    }

    private function canSee(\stdClass $s, string $userId): bool
    {
        // RRHH ve resultados desde el cierre; los jefes, solo los publicados.
        return $this->access->organizationWide($userId, self::RESULTS) || in_array($s->status, ['results_published', 'archived'], true) && $s->results_published_at !== null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{score: string, n: int}>
     */
    private function dimensionScores(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('survey_answers as a')->join('survey_questions as q', 'q.id', '=', 'a.survey_question_id')
            ->whereIn('a.survey_response_id', $ids)->whereIn('q.kind', ['scale', 'matrix'])->whereNotNull('q.dimension')
            ->selectRaw('q.dimension, round(avg((a.value_numeric - q.scale_min) * 100.0 / nullif(q.scale_max - q.scale_min, 0)), 1)::text as score, count(distinct a.survey_response_id) as n')
            ->groupBy('q.dimension')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->dimension] = ['score' => (string) $r->score, 'n' => (int) $r->n];
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function enpsOf(array $ids): array
    {
        $values = $ids === [] ? [] : DB::table('survey_answers as a')->join('survey_questions as q', 'q.id', '=', 'a.survey_question_id')
            ->whereIn('a.survey_response_id', $ids)->where('q.kind', 'enps')->pluck('a.value_numeric')->map(fn ($v): string => (string) $v)->all();

        return Enps::compute($values);
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function questionStats(\stdClass $s, array $ids, int $k): array
    {
        $out = [];
        foreach ($this->surveys->questions((string) $s->id) as $q) {
            $answers = DB::table('survey_answers')->where('survey_question_id', $q['id'])->whereIn('survey_response_id', $ids)->get(['value_numeric', 'value_options', 'value_text']);
            $n = $answers->count();
            $row = ['question_id' => $q['id'], 'question_code' => $q['question_code'], 'text' => $q['text'], 'kind' => $q['kind'], 'dimension' => $q['dimension'],
                'responses' => $n >= $k ? $n : null, 'insufficient' => $n < $k];
            if ($n >= $k) {
                switch ($q['kind']) {
                    case 'scale':
                        $dist = [];
                        $sum = '0';
                        foreach ($answers as $a) {
                            $v = (string) (int) $a->value_numeric;
                            $dist[$v] = ($dist[$v] ?? 0) + 1;
                            $sum = bcadd($sum, SurveyAccess::decimal($a->value_numeric), 2);
                        }
                        ksort($dist);
                        $row['average'] = bcdiv($sum, (string) $n, 2);
                        $row['distribution'] = $dist;
                        break;
                    case 'enps':
                        $row['enps'] = Enps::compute($answers->pluck('value_numeric')->map(fn ($v): string => (string) $v)->all());
                        break;
                    case 'single_choice':
                    case 'multiple_choice':
                        $counts = array_fill_keys(array_column((array) $q['options'], 'value'), 0);
                        foreach ($answers as $a) {
                            foreach ((array) json_decode((string) $a->value_options, true) as $o) {
                                $counts[(string) $o] = ($counts[(string) $o] ?? 0) + 1;
                            }
                        }
                        $row['options'] = array_map(fn (array $o): array => $o + ['count' => $counts[$o['value']] ?? 0], (array) $q['options']);
                        break;
                    case 'matrix':
                        $rows = [];
                        foreach ($answers as $a) {
                            foreach ((array) json_decode((string) $a->value_options, true) as $rowKey => $v) {
                                $rows[(string) $rowKey]['sum'] = ($rows[(string) $rowKey]['sum'] ?? 0) + (int) $v;
                                $rows[(string) $rowKey]['n'] = ($rows[(string) $rowKey]['n'] ?? 0) + 1;
                            }
                        }
                        $row['rows'] = array_map(fn (array $o): array => $o + ['average' => isset($rows[$o['value']]) ? bcdiv((string) $rows[$o['value']]['sum'], (string) $rows[$o['value']]['n'], 2) : null], (array) $q['options']);
                        break;
                    default:
                        $row['comments'] = $answers->filter(fn (\stdClass $a): bool => $a->value_text !== null && $a->value_text !== '')->count();
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, string>
     */
    private function filterEcho(array $filters): array
    {
        return array_filter(array_intersect_key(array_map('strval', array_filter($filters, 'is_scalar')), array_flip(['legal_entity_id', 'site_id', 'org_unit_id'])), fn (string $v): bool => $v !== '');
    }

    private function dimensionName(string $dimension): string
    {
        $key = "surveys.dimensions.{$dimension}";
        $name = (string) trans($key);

        return $name === $key ? $dimension : $name;
    }

    /**
     * @return array<string, string>
     */
    private function segmentNames(string $by): array
    {
        return match ($by) {
            'org_unit' => $this->surveys->unitNames(),
            'site' => DB::table('sites')->pluck('name', 'id')->map(fn ($v): string => (string) $v)->all(),
            'legal_entity' => DB::table('legal_entities')->pluck('legal_name', 'id')->map(fn ($v): string => (string) $v)->all(),
            default => [],
        };
    }
}
