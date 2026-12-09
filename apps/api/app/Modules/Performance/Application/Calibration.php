<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ResultCalculator;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-5 · Calibración por unidad antes de publicar.
 *
 * - RRHH y los líderes abren sesiones (por unidad, con sus unidades hijas, o de toda la campaña) mientras la campaña
 *   está en calibración, ven la distribución de resultados por unidad y por jefe y ajustan con motivo.
 * - RN-DES-05: cada ajuste guarda el valor original, el nuevo, quién y por qué (tabla inalterable); la evaluación pasa a
 *   calibrada y el nivel de la escala se recalcula para el puntaje nuevo.
 * - Publicar la campaña exige al menos una sesión cerrada y ninguna abierta.
 */
final class Calibration
{
    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly ReviewForms $forms,
        private readonly ResultCalculator $calculator,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function sessions(string $cycleId): array
    {
        return DB::table('calibration_sessions')->where('performance_cycle_id', $cycleId)->orderBy('created_at')->get()
            ->map(fn (\stdClass $s): array => $this->presentSession($s))->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(\stdClass $cycle, array $input, string $userId): array
    {
        if ($cycle->status !== 'calibration') {
            throw new InvalidTransitionException((string) $cycle->status, []);
        }
        $name = trim((string) ($input['name'] ?? ''));
        $unit = $input['org_unit_id'] ?? null;
        $errors = [];
        if ($name === '') {
            $errors['name'] = [(string) trans('validation.required', ['attribute' => 'name'])];
        }
        if ($unit !== null && (! is_string($unit) || ! DB::table('org_units')->where('id', $unit)->whereNull('deleted_at')->exists())) {
            $errors['org_unit_id'] = [(string) trans('validation.exists', ['attribute' => 'org_unit_id'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $id = (string) DB::table('calibration_sessions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'performance_cycle_id' => $cycle->id,
            'name' => $name, 'org_unit_id' => $unit, 'facilitator_user_id' => $userId, 'held_at' => now(), 'status' => 'in_progress']);
        $this->audit->record('calibration_session.created', 'calibration_session', $id, null, ['name' => $name, 'org_unit_id' => $unit]);

        return $this->show($id, $userId);
    }

    /**
     * Sesión con los evaluados de su alcance, su resultado (original y calibrado), la distribución y los ajustes.
     *
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        $s = $this->find($id);
        $rows = $this->participantsQuery($s, $userId)->orderBy('pe.paternal_surname')
            ->get(['p.id', 'p.employment_id', 'p.org_unit_id', 'p.manager_employment_id', 'p.final_score', 'p.final_rating_label', 'p.calibrated_score',
                'p.calibrated_rating_label', 'pe.first_names', 'pe.paternal_surname', 'u.name as org_unit_name']);
        $adjustments = DB::table('calibration_adjustments')->where('calibration_session_id', $id)->orderBy('created_at')->get();

        return $this->presentSession($s) + [
            'participants' => $rows->map(fn (\stdClass $r): array => ['participant_id' => (string) $r->id, 'employment_id' => (string) $r->employment_id,
                'person_name' => trim($r->first_names.' '.$r->paternal_surname), 'org_unit_id' => $r->org_unit_id, 'org_unit_name' => $r->org_unit_name,
                'manager_employment_id' => $r->manager_employment_id, 'manager_name' => $this->access->nameOf($r->manager_employment_id),
                'final_score' => $this->dec($r->final_score), 'final_rating_label' => $r->final_rating_label,
                'calibrated_score' => $this->dec($r->calibrated_score), 'calibrated_rating_label' => $r->calibrated_rating_label])->all(),
            'distribution' => $this->tally($rows),
            'adjustments' => $adjustments->map(fn (\stdClass $a): array => ['id' => (string) $a->id, 'participant_id' => (string) $a->performance_cycle_participant_id,
                'previous_score' => $this->dec($a->previous_score), 'new_score' => (string) $a->new_score, 'justification' => (string) $a->justification,
                'adjusted_by_user_id' => (string) $a->adjusted_by_user_id, 'created_at' => $this->ts($a->created_at)])->all(),
        ];
    }

    /**
     * RN-DES-05 · Ajuste con motivo; queda el original, el nuevo y quién.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function adjust(string $sessionId, array $input, string $userId): array
    {
        $s = $this->find($sessionId);
        if ($s->status === 'closed' || DB::table('performance_cycles')->where('id', $s->performance_cycle_id)->value('status') !== 'calibration') {
            throw new InvalidTransitionException((string) $s->status, []);
        }
        $pid = is_string($input['participant_id'] ?? null) ? (string) $input['participant_id'] : '';
        $p = preg_match('/^[0-9a-f-]{36}$/i', $pid) === 1 ? $this->participantsQuery($s, $userId)->where('p.id', $pid)->first(['p.*']) : null;
        $justification = trim((string) ($input['justification'] ?? ''));
        $score = $input['new_score'] ?? null;
        $errors = [];
        if ($p === null) {
            $errors['participant_id'] = [(string) trans('validation.exists', ['attribute' => 'participant_id'])];
        }
        if ($justification === '') {
            $errors['justification'] = [(string) trans('performance.calibration.justification_required')];
        }
        $templateId = $p === null ? null : (string) ($p->review_template_id ?? DB::table('performance_cycles')->where('id', $s->performance_cycle_id)->value('review_template_id'));
        $scaleId = $templateId === null ? null : DB::table('review_templates')->where('id', $templateId)->value('rating_scale_id');
        $scale = $scaleId === null ? null : DB::table('rating_scales')->where('id', $scaleId)->first(['min_value', 'max_value']);
        if (! is_numeric($score) || $scale === null || (float) $score < (float) $scale->min_value || (float) $score > (float) $scale->max_value) {
            $errors['new_score'] = [(string) trans('performance.reviews.rating_out_of_scale')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($s, $p, $score, $justification, $userId, $scaleId): array {
            $previous = $p->calibrated_score ?? $p->final_score;
            $new = number_format(round((float) $score, 3), 3, '.', '');
            $label = $this->calculator->label((float) $new, $this->forms->levelsOf($scaleId === null ? null : (string) $scaleId));
            DB::table('calibration_adjustments')->insert(['tenant_id' => TenancyScope::requireTenant(), 'calibration_session_id' => $s->id,
                'performance_cycle_participant_id' => $p->id, 'previous_score' => $previous, 'new_score' => $new, 'justification' => $justification,
                'adjusted_by_user_id' => $userId]);
            DB::table('performance_cycle_participants')->where('id', $p->id)->update(['calibrated_score' => $new, 'calibrated_rating_label' => $label]);
            DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->where('status', 'submitted')->update(['status' => 'calibrated']);
            $this->audit->record('performance_cycle_participant.calibrated', 'performance_cycle_participant', (string) $p->id,
                ['calibrated_score' => $previous === null ? null : (string) $previous], ['calibrated_score' => $new, 'calibrated_rating_label' => $label], $justification);
            $this->outbox->record(DomainEventTypes::REVIEW_CALIBRATED, 'performance_cycle_participant', (string) $p->id,
                ['participant_id' => (string) $p->id, 'cycle_id' => (string) $s->performance_cycle_id]);

            return $this->show((string) $s->id, $userId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $id, string $userId): array
    {
        $s = $this->find($id);
        if ($s->status === 'closed') {
            throw new InvalidTransitionException('closed', []);
        }
        DB::table('calibration_sessions')->where('id', $id)->update(['status' => 'closed', 'closed_at' => now()]);
        $this->audit->record('calibration_session.closed', 'calibration_session', $id, ['status' => $s->status], ['status' => 'closed']);

        return $this->show($id, $userId);
    }

    /**
     * Distribución de resultados de la campaña por unidad o por jefe (con el resultado calibrado si lo hay).
     *
     * @return array<string, mixed>
     */
    public function distribution(string $cycleId, string $groupBy, string $userId): array
    {
        $q = DB::table('performance_cycle_participants as p')->leftJoin('org_units as u', 'u.id', '=', 'p.org_unit_id')
            ->where('p.performance_cycle_id', $cycleId)->where('p.status', '!=', 'excluded')->whereNotNull('p.final_score');
        $this->access->applyScope($q, $userId, 'performance.reviews.results.view', 'p.employment_id');
        $rows = $q->get(['p.org_unit_id', 'u.name as org_unit_name', 'p.manager_employment_id', 'p.final_score', 'p.final_rating_label', 'p.calibrated_score', 'p.calibrated_rating_label']);
        $key = $groupBy === 'manager' ? 'manager_employment_id' : 'org_unit_id';
        $groups = [];
        foreach ($rows->groupBy(fn (\stdClass $r): string => (string) ($r->{$key} ?? '')) as $k => $items) {
            $first = $items->first();
            $groups[] = ['key' => $k === '' ? null : $k, 'name' => $groupBy === 'manager' ? $this->access->nameOf($k === '' ? null : (string) $k) : $first?->org_unit_name,
                'participants' => $items->count(), 'distribution' => $this->tally($items),
                'average' => $this->dec($items->avg(fn (\stdClass $r): float => (float) ($r->calibrated_score ?? $r->final_score)))];
        }

        return ['cycle_id' => $cycleId, 'group_by' => $groupBy === 'manager' ? 'manager' : 'org_unit', 'overall' => $this->tally($rows),
            'participants' => $rows->count(), 'groups' => $groups];
    }

    public function find(string $id): \stdClass
    {
        $s = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('calibration_sessions as s')->join('performance_cycles as c', 'c.id', '=', 's.performance_cycle_id')
            ->whereNull('c.deleted_at')->where('s.id', $id)->first(['s.*']) : null;
        if ($s === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $s;
    }

    /**
     * @return Builder
     */
    private function participantsQuery(\stdClass $s, string $userId)
    {
        $q = DB::table('performance_cycle_participants as p')->join('employments as e', 'e.id', '=', 'p.employment_id')->join('people as pe', 'pe.id', '=', 'e.person_id')
            ->leftJoin('org_units as u', 'u.id', '=', 'p.org_unit_id')
            ->where('p.performance_cycle_id', $s->performance_cycle_id)->where('p.status', '!=', 'excluded');
        if ($s->org_unit_id !== null) {
            $units = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ? UNION SELECT o.id FROM org_units o JOIN t ON o.parent_id = t.id) SELECT id FROM t', [$s->org_unit_id]);
            $q->whereIn('p.org_unit_id', array_map(fn (\stdClass $r): string => (string) $r->id, $units));
        }
        $this->access->applyScope($q, $userId, 'performance.reviews.calibrate', 'p.employment_id');

        return $q;
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<int, array{label: string, count: int}>
     */
    private function tally(iterable $rows): array
    {
        $count = [];
        foreach ($rows as $r) {
            $label = (string) ($r->calibrated_rating_label ?? $r->final_rating_label ?? '—');
            $count[$label] = ($count[$label] ?? 0) + 1;
        }
        ksort($count);
        $out = [];
        foreach ($count as $label => $n) {
            $out[] = ['label' => (string) $label, 'count' => $n];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSession(\stdClass $s): array
    {
        return ['id' => (string) $s->id, 'performance_cycle_id' => (string) $s->performance_cycle_id, 'name' => (string) $s->name,
            'org_unit_id' => $s->org_unit_id, 'org_unit_name' => $s->org_unit_id === null ? null : DB::table('org_units')->where('id', $s->org_unit_id)->value('name'),
            'facilitator_user_id' => $s->facilitator_user_id, 'status' => (string) $s->status, 'held_at' => $this->ts($s->held_at), 'closed_at' => $this->ts($s->closed_at),
            'adjustments_count' => DB::table('calibration_adjustments')->where('calibration_session_id', $s->id)->count(),
            'allowed_actions' => $s->status === 'closed' ? [] : ['adjust', 'close']];
    }

    private function dec(mixed $v): ?string
    {
        return $v === null ? null : number_format((float) $v, 3, '.', '');
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
