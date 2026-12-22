<?php

namespace App\Modules\Performance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-3 · Red de evaluadores de cada evaluado.
 *
 * - Al lanzar: autoevaluación (180° en adelante), jefe vigente a la fecha de corte y, en 270° y 360°, sus subordinados
 *   directos a esa fecha. Sin jefe, la red lo avisa y RRHH asigna a quien corresponda.
 * - RN-DES-10: si el jefe lo es desde hace menos de desempeno.meses_minimos_jefe meses, se propone al jefe anterior
 *   como evaluador adicional («otro»), pendiente de validar.
 * - Pares (360°): los propone el evaluado y los valida su jefe; RRHH ajusta la red (agrega con cualquier relación,
 *   valida o rechaza). La red señala los tipos anónimos por debajo del mínimo de respuestas (RN-DES-02).
 */
final class ReviewerNetwork
{
    public const ACTIVE = ['pending', 'in_progress', 'submitted', 'calibrated', 'published', 'acknowledged'];

    public function __construct(
        private readonly ReviewAccess $access,
        private readonly ParameterResolver $parameters,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Crea las evaluaciones iniciales de un evaluado ya congelado.
     */
    public function build(\stdClass $cycle, string $participantId): void
    {
        $p = DB::table('performance_cycle_participants')->where('id', $participantId)->first();
        if ($p === null) {
            return;
        }
        $kind = (string) $cycle->kind;
        $cutoff = (string) ($cycle->cutoff_date ?? $cycle->period_end);
        if ($kind !== 'd90') {
            $this->insert($cycle, $p, (string) $p->employment_id, 'self', 'approved', null);
        }
        if ($p->manager_employment_id !== null) {
            $this->insert($cycle, $p, (string) $p->manager_employment_id, 'manager', 'approved', null);
            // RN-DES-10 · Jefe reciente: se propone al anterior.
            $since = $this->access->managerAt((string) $p->employment_id, $cutoff)['since'];
            $months = (int) ($this->parameters->value('desempeno.meses_minimos_jefe', $cycle->legal_entity_id) ?? 0);
            if ($since !== null && $months > 0 && CarbonImmutable::parse($since)->gt(CarbonImmutable::parse($cutoff)->subMonths($months))) {
                $previous = $this->access->previousManager((string) $p->employment_id, (string) $p->manager_employment_id, (string) $cycle->period_start, $since);
                if ($previous !== null) {
                    $this->insert($cycle, $p, $previous, 'other', 'proposed', null, (string) trans('performance.network.previous_manager_note'));
                }
            }
        }
        if (in_array($kind, ['d270', 'd360'], true)) {
            foreach ($this->directReports((string) $p->employment_id, $cutoff) as $report) {
                $this->insert($cycle, $p, $report, 'direct_report', 'approved', null);
            }
        }
        DB::table('performance_cycle_participants')->where('id', $participantId)->update(['status' => 'in_progress']);
    }

    /**
     * Red de un evaluado con avisos de anonimato y de falta de jefe.
     *
     * @return array<string, mixed>
     */
    public function network(\stdClass $participant, ?string $userId): array
    {
        $cycle = DB::table('performance_cycles')->where('id', $participant->performance_cycle_id)->first();
        $rows = DB::table('reviews')->where('performance_cycle_participant_id', $participant->id)->orderBy('created_at')->get();
        $isEvaluee = $this->access->isEvaluee($userId, $participant);
        $min = (int) ($cycle->min_anonymous_responses ?? 3);
        $counts = [];
        foreach ($rows as $r) {
            if ($r->nomination_status === 'approved' && ! in_array($r->status, ['cancelled', 'declined'], true)) {
                $counts[$r->relationship] = ($counts[$r->relationship] ?? 0) + 1;
            }
        }
        $warnings = [];
        if ($participant->manager_employment_id === null) {
            $warnings[] = ['code' => 'no_manager', 'message' => (string) trans('performance.network.no_manager')];
        }
        foreach (['peer', 'direct_report'] as $rel) {
            $n = $counts[$rel] ?? 0;
            if ($n > 0 && $n < $min) {
                $warnings[] = ['code' => 'below_anonymity_minimum', 'relationship' => $rel, 'count' => $n, 'minimum' => $min,
                    'message' => (string) trans('performance.network.below_minimum', ['count' => $n, 'minimum' => $min])];
            }
        }

        return ['participant_id' => (string) $participant->id, 'cycle_status' => $cycle?->status, 'min_anonymous_responses' => $min,
            'warnings' => $warnings,
            'reviewers' => $rows->map(fn (\stdClass $r): array => [
                'id' => (string) $r->id, 'relationship' => (string) $r->relationship, 'status' => (string) $r->status,
                'nomination_status' => (string) $r->nomination_status, 'nomination_note' => $r->nomination_note,
                'reviewer_employment_id' => $isEvaluee && in_array($r->relationship, ['direct_report'], true) ? null : $r->reviewer_employment_id,
                // El evaluado no ve qué subordinados lo evalúan (anonimato); sí ve los pares que propuso.
                'reviewer_name' => $isEvaluee && $r->relationship === 'direct_report' ? null : $this->access->nameOf($r->reviewer_employment_id),
            ])->all()];
    }

    /**
     * Agrega un evaluador: RRHH con cualquier relación (validado), el jefe un par u otro (validado), el evaluado propone
     * pares (pendientes de validar). Solo durante la evaluación.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function add(\stdClass $participant, array $input, ?string $userId): array
    {
        $cycle = DB::table('performance_cycles')->where('id', $participant->performance_cycle_id)->first();
        if ($cycle === null || $cycle->status !== 'in_progress' || $participant->status === 'excluded') {
            throw new InvalidTransitionException((string) ($cycle->status ?? ''), []);
        }
        $hr = $this->access->administers($userId, $participant);
        $manager = $this->access->isManagerOf($userId, $participant);
        $evaluee = $this->access->isEvaluee($userId, $participant);
        $relationship = (string) ($input['relationship'] ?? 'peer');
        $allowed = $hr ? ['manager', 'peer', 'direct_report', 'other'] : ($manager ? ['peer', 'other'] : ($evaluee ? ['peer'] : []));
        if ($allowed === []) {
            throw new AyniException('forbidden', 403, (string) trans('performance.network.not_allowed'));
        }
        if (! in_array($relationship, $allowed, true)) {
            throw ValidationException::withMessages(['relationship' => [(string) trans('validation.in', ['attribute' => 'relationship'])]]);
        }
        if ($relationship === 'peer' && ! $hr && $cycle->kind !== 'd360') {
            throw ValidationException::withMessages(['relationship' => [(string) trans('performance.network.peers_only_360')]]);
        }
        $reviewer = is_string($input['employment_id'] ?? null) ? (string) $input['employment_id'] : '';
        if (preg_match('/^[0-9a-f-]{36}$/i', $reviewer) !== 1 || ! DB::table('employments')->where('id', $reviewer)->whereNull('deleted_at')
            ->whereIn('status', ['active', 'suspended', 'terminating'])->exists()) {
            throw ValidationException::withMessages(['employment_id' => [(string) trans('validation.exists', ['attribute' => 'employment_id'])]]);
        }
        if ($reviewer === (string) $participant->employment_id) {
            throw ValidationException::withMessages(['employment_id' => [(string) trans('performance.network.self_not_allowed')]]);
        }
        $dup = DB::table('reviews')->where('performance_cycle_participant_id', $participant->id)->where('reviewer_employment_id', $reviewer)
            ->whereNotIn('status', ['cancelled', 'declined'])->exists();
        if ($dup) {
            throw new AyniException('reviewer_exists', 409, (string) trans('performance.network.reviewer_exists'));
        }
        $status = $hr || $manager ? 'approved' : 'proposed';
        $note = is_string($input['note'] ?? null) ? trim((string) $input['note']) : null;

        return DB::transaction(function () use ($cycle, $participant, $reviewer, $relationship, $status, $userId, $note): array {
            $id = $this->insert($cycle, $participant, $reviewer, $relationship, $status, $userId, $note);
            $this->audit->record('review.reviewer_added', 'review', $id, null, ['relationship' => $relationship, 'nomination_status' => $status, 'participant_id' => (string) $participant->id]);

            return $this->network($participant, $userId);
        });
    }

    /**
     * El jefe del evaluado (o RRHH) valida o rechaza un evaluador propuesto.
     *
     * @return array<string, mixed>
     */
    public function decide(string $reviewId, bool $approve, ?string $userId, ?string $reason = null): array
    {
        $r = DB::table('reviews')->where('id', $reviewId)->first();
        $participant = $r === null ? null : DB::table('performance_cycle_participants')->where('id', $r->performance_cycle_participant_id)->first();
        if ($r === null || $participant === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if (! $this->access->administers($userId, $participant) && ! $this->access->isManagerOf($userId, $participant)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.network.not_allowed'));
        }
        $cycleStatus = DB::table('performance_cycles')->where('id', $participant->performance_cycle_id)->value('status');
        if ($r->nomination_status !== 'proposed' || $cycleStatus !== 'in_progress') {
            throw new InvalidTransitionException((string) $r->nomination_status, []);
        }
        if (! $approve && ($reason === null || trim($reason) === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('performance.cycles.reason_required')]]);
        }

        return DB::transaction(function () use ($r, $participant, $approve, $userId, $reason): array {
            DB::table('reviews')->where('id', $r->id)->update($approve ? ['nomination_status' => 'approved']
                : ['nomination_status' => 'rejected', 'status' => 'declined', 'cancellation_reason' => trim((string) $reason), 'cancelled_at' => now()]);
            $this->audit->record($approve ? 'review.nomination_approved' : 'review.nomination_rejected', 'review', (string) $r->id,
                ['nomination_status' => 'proposed'], ['nomination_status' => $approve ? 'approved' : 'rejected'], $reason);
            if ($approve) {
                $cycle = DB::table('performance_cycles')->where('id', $participant->performance_cycle_id)->first();
                if ($cycle !== null) {
                    $this->assigned($cycle, $participant, (string) $r->id, (string) $r->reviewer_employment_id, (string) $r->relationship);
                }
            }

            return $this->network($participant, $userId);
        });
    }

    /**
     * Cancela las evaluaciones abiertas de un evaluado (excluido, cancelado o cesado, RN-DES-07).
     */
    public function cancelFor(string $participantId, string $reason): void
    {
        $open = DB::table('reviews')->where('performance_cycle_participant_id', $participantId)->whereIn('status', ['pending', 'in_progress'])->get(['id']);
        foreach ($open as $r) {
            $this->cancel((string) $r->id, $reason);
        }
    }

    public function cancel(string $reviewId, string $reason): void
    {
        $r = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->where('r.id', $reviewId)->first(['r.id', 'r.status', 'p.performance_cycle_id']);
        if ($r === null || ! in_array($r->status, ['pending', 'in_progress'], true)) {
            return;
        }
        DB::table('reviews')->where('id', $reviewId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => $reason]);
        $this->outbox->record(DomainEventTypes::REVIEW_CANCELLED, 'review', $reviewId, ['review_id' => $reviewId, 'cycle_id' => (string) $r->performance_cycle_id]);
    }

    /**
     * Al pasar a calibración: lo no enviado se cancela y lo propuesto sin validar se descarta.
     */
    public function closeEvaluation(string $cycleId): void
    {
        $ids = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->where('p.performance_cycle_id', $cycleId)->pluck('r.id');
        DB::table('reviews')->whereIn('id', $ids)->where('nomination_status', 'proposed')
            ->update(['nomination_status' => 'rejected', 'status' => 'declined', 'cancelled_at' => now(), 'cancellation_reason' => (string) trans('performance.network.closed_unvalidated')]);
        foreach (DB::table('reviews')->whereIn('id', $ids)->whereIn('status', ['pending', 'in_progress'])->pluck('id') as $id) {
            $this->cancel((string) $id, (string) trans('performance.network.closed_unsubmitted'));
        }
    }

    /**
     * RN-DES-08 · Aviso a cada evaluador con pendientes (uno por evaluador, a lo sumo una vez por día salvo que RRHH lo pida).
     */
    public function remind(\stdClass $cycle, bool $force): int
    {
        $q = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->where('p.performance_cycle_id', $cycle->id)->where('r.nomination_status', 'approved')->whereIn('r.status', ['pending', 'in_progress'])
            ->whereNotNull('r.reviewer_employment_id');
        if (! $force) {
            $q->where(fn ($w) => $w->whereNull('r.last_reminded_at')->orWhere('r.last_reminded_at', '<', LocalDate::today()));
        }
        $byReviewer = $q->get(['r.id', 'r.reviewer_employment_id'])->groupBy('reviewer_employment_id');
        $sent = 0;
        foreach ($byReviewer as $employment => $reviews) {
            $user = $this->access->userOf((string) $employment);
            if ($user !== null) {
                $sent += $this->notifier->notify('performance.review_reminder', [$user], ['cycle' => (string) $cycle->name, 'pending' => $reviews->count(),
                    'due_on' => (string) ($cycle->evaluation_due_on ?? '')], 'performance_cycle', (string) $cycle->id) > 0 ? 1 : 0;
            }
            DB::table('reviews')->whereIn('id', $reviews->pluck('id'))->update(['last_reminded_at' => now()]);
        }

        return $sent;
    }

    // ---------------------------------------------------------------- Internos

    private function insert(\stdClass $cycle, \stdClass $participant, string $reviewer, string $relationship, string $nomination, ?string $userId, ?string $note = null): string
    {
        $exists = DB::table('reviews')->where('performance_cycle_participant_id', $participant->id)->where('reviewer_employment_id', $reviewer)
            ->whereNotIn('status', ['cancelled', 'declined'])->value('id');
        if ($exists !== null) {
            return (string) $exists;
        }
        $id = (string) DB::table('reviews')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'performance_cycle_participant_id' => $participant->id,
            'reviewer_employment_id' => $reviewer, 'relationship' => $relationship, 'status' => 'pending', 'nomination_status' => $nomination,
            'nominated_by_user_id' => $userId, 'nomination_note' => $note]);
        if ($nomination === 'approved') {
            $this->assigned($cycle, $participant, $id, $reviewer, $relationship);
        }

        return $id;
    }

    private function assigned(\stdClass $cycle, \stdClass $participant, string $reviewId, string $reviewer, string $relationship): void
    {
        $this->outbox->record(DomainEventTypes::REVIEW_ASSIGNED, 'review', $reviewId, ['review_id' => $reviewId, 'cycle_id' => (string) $cycle->id, 'relationship' => $relationship]);
        $user = $this->access->userOf($reviewer);
        if ($user !== null) {
            $this->notifier->notify('performance.review_assigned', [$user], ['cycle' => (string) $cycle->name,
                'evaluee' => (string) ($relationship === 'self' ? trans('performance.network.yourself') : ($this->access->nameOf((string) $participant->employment_id) ?? '')),
                'due_on' => (string) ($cycle->evaluation_due_on ?? '')], 'performance_cycle', (string) $cycle->id);
        }
    }

    /**
     * Subordinados directos a una fecha: con el evaluado como jefe en su asignación o, si no lo indica, en una posición
     * que reporta a la del evaluado.
     *
     * @return array<int, string>
     */
    private function directReports(string $employmentId, string $date): array
    {
        $active = fn ($q) => $q->whereNull('a.deleted_at')->where('a.valid_from', '<=', $date)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
        $positions = DB::table('employment_assignments as a')->where('a.employment_id', $employmentId)->where($active)->whereNotNull('a.position_id')->pluck('a.position_id');
        $rows = DB::table('employment_assignments as a')->join('employments as e', 'e.id', '=', 'a.employment_id')->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where($active)->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating'])->where('a.employment_id', '!=', $employmentId)
            ->where(function ($q) use ($employmentId, $positions): void {
                $q->where('a.manager_employment_id', $employmentId);
                if ($positions->isNotEmpty()) {
                    $q->orWhere(fn ($w) => $w->whereNull('a.manager_employment_id')->whereIn('p.reports_to_position_id', $positions));
                }
            })->distinct()->pluck('a.employment_id');

        return $rows->map(fn ($v): string => (string) $v)->all();
    }
}
