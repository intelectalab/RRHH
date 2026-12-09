<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-9 · Indicadores de reclutamiento por vacante y por reclutador, calculados desde los movimientos reales del
 * tablero (application_stage_events, inalterables) y de las vacantes; cada indicador trae su definición. Los costos
 * de reclutamiento (avisos, agencia, pruebas) se registran por vacante para el costo por contratación.
 */
final class RecruitingMetrics
{
    public const COST_CATEGORIES = ['job_board', 'agency', 'assessment', 'advertising', 'referral_bonus', 'other'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  Builder  $requisitions  consulta de vacantes ya con el alcance aplicado (alias r)
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function compute(Builder $requisitions, array $filters): array
    {
        if (is_string($filters['requisition_id'] ?? null) && $filters['requisition_id'] !== '') {
            $requisitions->where('r.id', $filters['requisition_id']);
        }
        if (is_string($filters['recruiter_user_id'] ?? null) && $filters['recruiter_user_id'] !== '') {
            $requisitions->where('r.recruiter_user_id', $filters['recruiter_user_id']);
        }
        $from = self::date($filters['from'] ?? null, 'from');
        $to = self::date($filters['to'] ?? null, 'to');
        $reqs = $requisitions->whereNull('r.deleted_at')->get(['r.id', 'r.code', 'r.title', 'r.status', 'r.opened_at', 'r.closed_at', 'r.recruiter_user_id', 'r.currency']);
        $ids = $reqs->pluck('id')->map(fn ($v) => (string) $v)->all();
        $apps = DB::table('applications AS a')->join('candidates AS c', 'c.id', '=', 'a.candidate_id')->whereIn('a.job_requisition_id', $ids === [] ? ['00000000-0000-0000-0000-000000000000'] : $ids)
            ->whereNull('a.deleted_at')
            ->when($from !== null, fn ($q) => $q->where('a.applied_at', '>=', $from?->startOfDay()))
            ->when($to !== null, fn ($q) => $q->where('a.applied_at', '<=', $to?->endOfDay()))
            ->get(['a.id', 'a.job_requisition_id', 'a.status', 'a.source', 'a.applied_at', 'c.source AS candidate_source']);
        $appIds = $apps->pluck('id')->map(fn ($v) => (string) $v)->all();

        // Embudo: postulaciones que alguna vez entraron a cada tipo de etapa (desde los movimientos reales).
        $reached = $appIds === [] ? collect() : DB::table('application_stage_events AS e')->join('pipeline_stages AS s', 's.id', '=', 'e.to_stage_id')
            ->whereIn('e.application_id', $appIds)->selectRaw('s.kind, count(DISTINCT e.application_id) AS n')->groupBy('s.kind')->pluck('n', 'kind');
        $hired = $apps->where('status', 'hired');
        $funnel = [];
        $total = $apps->count();
        foreach (Pipelines::KIND_ORDER as $kind => $order) {
            if ($kind === 'custom') {
                continue;
            }
            $n = $kind === 'new' ? $total : ($kind === 'hired' ? max($hired->count(), (int) ($reached[$kind] ?? 0)) : (int) ($reached[$kind] ?? 0));
            $funnel[] = ['stage_kind' => $kind, 'applications' => $n, 'conversion_pct' => $total === 0 ? null : (string) BigDecimal::of($n * 100)->dividedBy($total, 1, RoundingMode::HALF_UP)];
        }
        // Tiempo de cobertura: días entre la publicación y la cobertura de cada vacante cubierta.
        $filled = $reqs->filter(fn ($r) => $r->status === 'filled' && $r->opened_at !== null && $r->closed_at !== null);
        $days = $filled->map(fn ($r) => (int) CarbonImmutable::parse((string) $r->opened_at)->startOfDay()->diffInDays(CarbonImmutable::parse((string) $r->closed_at)->startOfDay()))->values();
        $sources = $apps->groupBy(fn ($a) => (string) ($a->source ?? $a->candidate_source ?? 'manual'))
            ->map(fn ($g, $k) => ['source' => (string) $k, 'applications' => $g->count(), 'hires' => $g->where('status', 'hired')->count()])->values()->all();
        $costs = $ids === [] ? collect() : DB::table('requisition_costs')->whereIn('job_requisition_id', $ids)
            ->when($from !== null, fn ($q) => $q->where('incurred_on', '>=', $from?->toDateString()))
            ->when($to !== null, fn ($q) => $q->where('incurred_on', '<=', $to?->toDateString()))->get(['amount', 'currency']);
        $currency = (string) ($costs->first()->currency ?? $reqs->first()->currency ?? 'PEN');
        $costTotal = $costs->reduce(fn (BigDecimal $sum, $c) => $sum->plus((string) $c->amount), BigDecimal::zero())->toScale(2);
        $perRecruiter = $reqs->groupBy(fn ($r) => (string) ($r->recruiter_user_id ?? ''))->map(function ($g, $userId) use ($apps): array {
            $rid = $g->pluck('id')->map(fn ($v) => (string) $v)->all();
            $mine = $apps->whereIn('job_requisition_id', $rid);

            return ['recruiter_user_id' => $userId === '' ? null : (string) $userId,
                'recruiter_name' => $userId === '' ? null : DB::table('users')->where('id', $userId)->value('display_name'),
                'requisitions' => $g->count(), 'applications' => $mine->count(), 'hires' => $mine->where('status', 'hired')->count()];
        })->values()->all();

        return [
            'period' => ['from' => $from?->toDateString(), 'to' => $to?->toDateString()],
            'indicators' => [
                ['code' => 'time_to_fill', 'value' => $days->isEmpty() ? null : (string) BigDecimal::of((int) $days->sum())->dividedBy($days->count(), 1, RoundingMode::HALF_UP),
                    'unit' => 'days', 'sample' => $days->count(), 'definition' => (string) trans('recruiting.metrics.definitions.time_to_fill')],
                ['code' => 'applications', 'value' => (string) $total, 'unit' => 'count', 'sample' => $total, 'definition' => (string) trans('recruiting.metrics.definitions.applications')],
                ['code' => 'hires', 'value' => (string) $hired->count(), 'unit' => 'count', 'sample' => $total, 'definition' => (string) trans('recruiting.metrics.definitions.hires')],
                ['code' => 'cost_per_hire', 'value' => $hired->count() === 0 ? null : (string) $costTotal->dividedBy($hired->count(), 2, RoundingMode::HALF_UP),
                    'unit' => 'money', 'currency' => $currency, 'sample' => $hired->count(), 'definition' => (string) trans('recruiting.metrics.definitions.cost_per_hire')],
                ['code' => 'recruiting_cost', 'value' => (string) $costTotal, 'unit' => 'money', 'currency' => $currency, 'sample' => $costs->count(),
                    'definition' => (string) trans('recruiting.metrics.definitions.recruiting_cost')],
            ],
            'funnel' => $funnel, 'funnel_definition' => (string) trans('recruiting.metrics.definitions.funnel'),
            'sources' => $sources, 'sources_definition' => (string) trans('recruiting.metrics.definitions.sources'),
            'by_recruiter' => $perRecruiter,
            'by_requisition' => array_values($reqs->map(fn ($r) => ['requisition_id' => (string) $r->id, 'code' => (string) $r->code, 'title' => (string) $r->title,
                'status' => (string) $r->status, 'applications' => $apps->where('job_requisition_id', $r->id)->count(),
                'hires' => $apps->where('job_requisition_id', $r->id)->where('status', 'hired')->count(),
                'days_open' => $r->opened_at === null ? null : (int) CarbonImmutable::parse((string) $r->opened_at)->startOfDay()->diffInDays(
                    ($r->closed_at === null ? CarbonImmutable::now() : CarbonImmutable::parse((string) $r->closed_at))->startOfDay())])->all()),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function costs(string $requisitionId): array
    {
        return array_values(DB::table('requisition_costs')->where('job_requisition_id', $requisitionId)->orderByDesc('incurred_on')->get()
            ->map(fn ($c) => ['id' => (string) $c->id, 'concept' => (string) $c->concept, 'category' => (string) $c->category,
                'amount' => ['amount' => (string) BigDecimal::of((string) $c->amount)->toScale(2), 'currency' => (string) ($c->currency ?? 'PEN')],
                'incurred_on' => substr((string) $c->incurred_on, 0, 10)])->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    public function addCost(string $requisitionId, array $input, ?string $userId): array
    {
        $errors = [];
        $concept = is_string($input['concept'] ?? null) ? trim((string) $input['concept']) : '';
        if ($concept === '' || mb_strlen($concept) > 160) {
            $errors['concept'] = [(string) trans('validation.required', ['attribute' => 'concept'])];
        }
        $category = $input['category'] ?? 'other';
        if (! in_array($category, self::COST_CATEGORIES, true)) {
            $errors['category'] = [(string) trans('validation.in', ['attribute' => 'category'])];
        }
        $amount = is_array($input['amount'] ?? null) ? ($input['amount']['amount'] ?? null) : ($input['amount'] ?? null);
        if (! is_numeric($amount) || BigDecimal::of((string) $amount)->isNegativeOrZero()) {
            $errors['amount'] = [(string) trans('recruiting.requisitions.invalid_amount')];
        }
        $on = $input['incurred_on'] ?? null;
        if (! is_string($on) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) !== 1) {
            $errors['incurred_on'] = [(string) trans('validation.date', ['attribute' => 'incurred_on'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $currency = is_array($input['amount'] ?? null) && is_string($input['amount']['currency'] ?? null) ? strtoupper(substr((string) $input['amount']['currency'], 0, 3))
            : (string) (DB::table('job_requisitions')->where('id', $requisitionId)->value('currency') ?? 'PEN');
        $id = (string) DB::table('requisition_costs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'job_requisition_id' => $requisitionId,
            'concept' => $concept, 'category' => $category, 'amount' => (string) BigDecimal::of((string) $amount)->toScale(2), 'currency' => $currency,
            'incurred_on' => $on, 'created_by_user_id' => $userId]);
        $this->audit->record('requisition_cost.created', 'job_requisition', $requisitionId, null, ['cost_id' => $id, 'concept' => $concept, 'category' => $category]);

        return $this->costs($requisitionId);
    }

    private static function date(mixed $v, string $field): ?CarbonImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            throw ValidationException::withMessages([$field => [(string) trans('validation.date', ['attribute' => $field])]]);
        }
        try {
            return CarbonImmutable::parse($v);
        } catch (\Throwable) {
            throw new AyniException('validation_failed', 422, (string) trans('validation.date', ['attribute' => $field]));
        }
    }
}
