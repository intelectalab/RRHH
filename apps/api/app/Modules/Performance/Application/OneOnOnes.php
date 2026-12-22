<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\OneOnOneCommitmentStateMachine;
use App\Modules\Performance\Domain\OneOnOneMeetingStateMachine;
use App\Modules\Performance\Infrastructure\Models\OneOnOneItem;
use App\Modules\Performance\Infrastructure\Models\OneOnOneMeeting;
use App\Modules\Performance\Infrastructure\Models\OneOnOneSeries;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FBK-1 · FBK-2 · Reuniones 1:1.
 *
 * - El jefe vigente crea la serie con su colaborador y su frecuencia; la primera reunión queda programada y, al
 *   realizarse o cancelarse cada una, se programa la siguiente.
 * - Ambos agregan temas antes de la reunión; durante ella se toman notas y compromisos con responsable y fecha.
 * - RN-FBK-01: una nota o tema privado solo lo ve su autor; ni RRHH ni administradores lo ven (se filtra aquí, en la
 *   consulta, y nunca viaja en la respuesta).
 * - RN-FBK-03: los compromisos abiertos aparecen en la agenda de las reuniones siguientes de la serie.
 * - RN-FBK-04: si cambia el jefe, la serie se cierra; el nuevo jefe empieza una serie propia sin las notas anteriores.
 * - RN-FBK-06: sin 1:1 realizado dentro de la frecuencia más la tolerancia (desempeno.uno_a_uno_tolerancia_dias) se
 *   recuerda a ambos. FBK-2: los compromisos vencidos se avisan una vez a su responsable y a su autor.
 * - Solo participan el jefe y el colaborador de la serie: el alcance es «propio» y se aplica en la consulta.
 */
final class OneOnOnes
{
    public const CADENCES = ['weekly', 'biweekly', 'monthly', 'custom'];

    public function __construct(
        private readonly OneOnOneMeetingStateMachine $meetings,
        private readonly OneOnOneCommitmentStateMachine $commitments,
        private readonly MasterData $masterData,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
        private readonly ParameterResolver $parameters,
    ) {}

    // ---------------------------------------------------------------- Series

    /**
     * @return list<array<string, mixed>>
     */
    public function seriesList(string $userId): array
    {
        $mine = $this->myEmployments($userId);
        if ($mine === []) {
            return [];
        }

        return array_values(OneOnOneSeries::query()->where(fn ($q) => $q->whereIn('manager_employment_id', $mine)->orWhereIn('report_employment_id', $mine))
            ->orderByDesc('is_active')->orderBy('created_at')->get()->map(fn (OneOnOneSeries $s): array => $this->presentSeries($s, $userId, false))->all());
    }

    public function findSeries(string $id, string $userId): OneOnOneSeries
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $mine = $this->myEmployments($userId);
        $series = OneOnOneSeries::query()->whereKey($id)->where(fn ($q) => $q->whereIn('manager_employment_id', $mine)->orWhereIn('report_employment_id', $mine))->first();
        abort_unless($series instanceof OneOnOneSeries, 404);

        return $series;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(string $userId, array $input): OneOnOneSeries
    {
        $report = (string) $input['report_employment_id'];
        $manager = $this->masterData->managerAt($report, LocalDate::string());
        if ($manager === null || ! in_array($manager, $this->myEmployments($userId), true)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.one_on_ones.only_manager'));
        }
        $cadence = (string) $input['cadence'];
        if ($cadence === 'custom' && ! isset($input['cadence_days'])) {
            throw ValidationException::withMessages(['cadence_days' => [(string) trans('performance.one_on_ones.cadence_days_required')]]);
        }
        $existing = OneOnOneSeries::query()->where('manager_employment_id', $manager)->where('report_employment_id', $report)->first();
        if ($existing instanceof OneOnOneSeries && $existing->is_active) {
            throw new AyniException('one_on_one_series_exists', 409, (string) trans('performance.one_on_ones.series_exists'));
        }

        return DB::transaction(function () use ($existing, $manager, $report, $cadence, $input): OneOnOneSeries {
            $series = $existing ?? new OneOnOneSeries;
            $series->forceFill(['manager_employment_id' => $manager, 'report_employment_id' => $report, 'cadence' => $cadence,
                'cadence_days' => $cadence === 'custom' ? (int) $input['cadence_days'] : null, 'is_active' => true, 'closed_at' => null, 'closed_reason' => null])->save();
            $meeting = new OneOnOneMeeting;
            $meeting->forceFill(['one_on_one_series_id' => $series->id, 'scheduled_at' => CarbonImmutable::parse((string) $input['first_meeting_at']), 'status' => 'scheduled'])->save();
            $this->audit->record('one_on_one.series.created', 'one_on_one_series', $series->id, null, ['manager_employment_id' => $manager, 'report_employment_id' => $report, 'cadence' => $cadence]);

            return $series->refresh();
        });
    }

    /** Cierra la serie (por ejemplo, porque cambió el jefe); las reuniones programadas se cancelan. */
    public function close(OneOnOneSeries $series, string $reason): OneOnOneSeries
    {
        if (! $series->is_active) {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.one_on_ones.series_closed'));
        }

        return DB::transaction(function () use ($series, $reason): OneOnOneSeries {
            $series->forceFill(['is_active' => false, 'closed_at' => now(), 'closed_reason' => $reason])->save();
            OneOnOneMeeting::query()->where('one_on_one_series_id', $series->id)->where('status', 'scheduled')->get()
                ->each(fn (OneOnOneMeeting $m) => $m->forceFill(['status' => 'cancelled', 'cancellation_reason' => $reason])->save());
            $this->audit->record('one_on_one.series.closed', 'one_on_one_series', $series->id, ['is_active' => true], ['is_active' => false], $reason);

            return $series->refresh();
        });
    }

    // ---------------------------------------------------------------- Reuniones

    public function findMeeting(string $id, string $userId): OneOnOneMeeting
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $meeting = OneOnOneMeeting::query()->whereKey($id)->first();
        abort_unless($meeting instanceof OneOnOneMeeting, 404);
        $this->findSeries($meeting->one_on_one_series_id, $userId);

        return $meeting;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addItem(OneOnOneMeeting $meeting, string $userId, array $input): OneOnOneItem
    {
        $series = $this->seriesOf($meeting);
        if ($meeting->status !== 'scheduled' || ! $series->is_active) {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.one_on_ones.meeting_closed'));
        }
        $kind = (string) $input['kind'];
        $owner = $input['owner_employment_id'] ?? null;
        if ($kind === 'commitment') {
            $owner ??= $series->report_employment_id;
            if (! in_array($owner, [$series->manager_employment_id, $series->report_employment_id], true)) {
                throw ValidationException::withMessages(['owner_employment_id' => [(string) trans('performance.one_on_ones.owner_invalid')]]);
            }
            if (! isset($input['due_on'])) {
                throw ValidationException::withMessages(['due_on' => [(string) trans('performance.one_on_ones.due_required')]]);
            }
        }

        return DB::transaction(function () use ($meeting, $userId, $input, $kind, $owner): OneOnOneItem {
            $item = new OneOnOneItem;
            $item->forceFill(['one_on_one_meeting_id' => $meeting->id, 'kind' => $kind, 'author_user_id' => $userId, 'content' => trim((string) $input['content']),
                'is_private' => (bool) ($input['is_private'] ?? false), 'owner_employment_id' => $kind === 'commitment' ? $owner : null,
                'due_on' => $kind === 'commitment' ? $input['due_on'] : null, 'status' => 'open'])->save();
            if ($kind === 'commitment') {
                $this->outbox->record(DomainEventTypes::ONE_ON_ONE_COMMITMENT_CREATED, 'one_on_one_meeting', $meeting->id, ['item_id' => $item->id, 'meeting_id' => $meeting->id]);
            }

            return $item->refresh();
        });
    }

    public function complete(OneOnOneMeeting $meeting, string $userId, ?string $sharedNotes): OneOnOneMeeting
    {
        $next = $this->meetings->getNextState($meeting->status, OneOnOneMeetingStateMachine::COMPLETE);

        return DB::transaction(function () use ($meeting, $userId, $sharedNotes, $next): OneOnOneMeeting {
            $meeting->forceFill(['status' => $next, 'held_at' => now(), 'held_by_user_id' => $userId, 'shared_notes' => $sharedNotes])->save();
            $this->scheduleNext($meeting);
            $this->outbox->record(DomainEventTypes::ONE_ON_ONE_HELD, 'one_on_one_meeting', $meeting->id, ['meeting_id' => $meeting->id, 'series_id' => $meeting->one_on_one_series_id]);

            return $meeting->refresh();
        });
    }

    public function cancel(OneOnOneMeeting $meeting, string $reason): OneOnOneMeeting
    {
        $next = $this->meetings->getNextState($meeting->status, OneOnOneMeetingStateMachine::CANCEL);

        return DB::transaction(function () use ($meeting, $reason, $next): OneOnOneMeeting {
            $meeting->forceFill(['status' => $next, 'cancellation_reason' => $reason])->save();
            $this->scheduleNext($meeting);

            return $meeting->refresh();
        });
    }

    // ---------------------------------------------------------------- Compromisos (FBK-2)

    public function findItem(string $id, string $userId): OneOnOneItem
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $item = OneOnOneItem::query()->whereKey($id)->first();
        abort_unless($item instanceof OneOnOneItem && $this->visible($item, $userId), 404);
        $this->findMeeting($item->one_on_one_meeting_id, $userId);

        return $item;
    }

    public function transitionCommitment(OneOnOneItem $item, string $action): OneOnOneItem
    {
        if ($item->kind !== 'commitment') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.one_on_ones.not_commitment'));
        }
        $next = $this->commitments->getNextState($item->status, $action);
        $item->forceFill(['status' => $next, 'completed_at' => $next === 'done' ? now() : null])->save();

        return $item->refresh();
    }

    /**
     * Compromisos abiertos que me tocan (como responsable o como autor), con su serie.
     *
     * @return list<array<string, mixed>>
     */
    public function myCommitments(string $userId): array
    {
        $mine = $this->myEmployments($userId);
        $items = OneOnOneItem::query()->where('kind', 'commitment')->where('status', 'open')
            ->where(fn ($q) => $q->whereIn('owner_employment_id', $mine === [] ? ['00000000-0000-0000-0000-000000000000'] : $mine)->orWhere('author_user_id', $userId))
            ->orderBy('due_on')->get()->filter(fn (OneOnOneItem $i): bool => $this->visible($i, $userId));

        return array_values($items->map(fn (OneOnOneItem $i): array => $this->presentItem($i, $userId) + [
            'series_id' => (string) DB::table('one_on_one_meetings')->where('id', $i->one_on_one_meeting_id)->value('one_on_one_series_id'),
        ])->all());
    }

    // ---------------------------------------------------------------- Tarea diaria

    /**
     * RN-FBK-04, RN-FBK-06 y compromisos vencidos (FBK-2). Cada aviso sale una vez.
     *
     * @return array{closed: int, reminded: int, overdue: int}
     */
    public function daily(string $today): array
    {
        $counts = ['closed' => 0, 'reminded' => 0, 'overdue' => 0];
        $tolerance = $this->parameters->value('desempeno.uno_a_uno_tolerancia_dias', null);
        $tolerance = is_numeric($tolerance) ? max(0, (int) $tolerance) : 3;
        foreach (OneOnOneSeries::query()->where('is_active', true)->get() as $series) {
            if ($this->masterData->managerAt($series->report_employment_id, $today) !== $series->manager_employment_id) {
                $this->close($series, (string) trans('performance.one_on_ones.manager_changed'));
                $counts['closed']++;

                continue;
            }
            $last = DB::table('one_on_one_meetings')->where('one_on_one_series_id', $series->id)->where('status', 'held')->max('held_at');
            $since = CarbonImmutable::parse((string) ($last ?? $series->created_at))->startOfDay();
            $limit = $this->advance($series, $since)->addDays($tolerance);
            if ($limit->toDateString() < $today && ($series->reminded_at === null || $series->reminded_at->lt($since))) {
                $days = (int) $since->diffInDays(CarbonImmutable::parse($today));
                $this->notifier->notify('one_on_ones.reminder', $this->usersOf($series->manager_employment_id), ['person' => $this->personName($series->report_employment_id), 'days' => $days], 'one_on_one_series', $series->id);
                $this->notifier->notify('one_on_ones.reminder', $this->usersOf($series->report_employment_id), ['person' => $this->personName($series->manager_employment_id), 'days' => $days], 'one_on_one_series', $series->id);
                $series->forceFill(['reminded_at' => now()])->save();
                $counts['reminded']++;
            }
        }
        foreach (OneOnOneItem::query()->where('kind', 'commitment')->where('status', 'open')->whereNotNull('due_on')->where('due_on', '<', $today)->whereNull('overdue_notified_at')->get() as $item) {
            $users = [$item->author_user_id];
            if (! $item->is_private && $item->owner_employment_id !== null) {
                $users = array_values(array_unique(array_merge($users, $this->usersOf($item->owner_employment_id))));
            }
            $this->notifier->notify('one_on_ones.commitment_overdue', $users, ['commitment' => mb_substr($item->content, 0, 120), 'due_on' => $item->due_on?->toDateString() ?? ''], 'one_on_one_item', $item->id);
            $item->forceFill(['overdue_notified_at' => now()])->save();
            $counts['overdue']++;
        }

        return $counts;
    }

    // ---------------------------------------------------------------- Presentación

    /**
     * @return array<string, mixed>
     */
    public function presentSeries(OneOnOneSeries $s, string $userId, bool $detail): array
    {
        $mine = $this->myEmployments($userId);
        $meetings = OneOnOneMeeting::query()->where('one_on_one_series_id', $s->id)->orderBy('scheduled_at')->get();
        $next = $meetings->firstWhere('status', 'scheduled');
        $lastHeld = $meetings->where('status', 'held')->sortByDesc('held_at')->first();
        $data = [
            'id' => $s->id, 'manager_employment_id' => $s->manager_employment_id, 'manager_name' => $this->personName($s->manager_employment_id),
            'report_employment_id' => $s->report_employment_id, 'report_name' => $this->personName($s->report_employment_id),
            'my_role' => in_array($s->manager_employment_id, $mine, true) ? 'manager' : 'report',
            'cadence' => $s->cadence, 'cadence_days' => $s->cadence_days, 'is_active' => $s->is_active,
            'closed_at' => $s->closed_at?->toIso8601String(), 'closed_reason' => $s->closed_reason,
            'next_meeting_id' => $next?->id, 'next_meeting_at' => $next?->scheduled_at->toIso8601String(),
            'last_held_at' => $lastHeld?->held_at?->toIso8601String(),
            'open_commitments' => $this->openCommitments($s, $userId)->count(),
            'allowed_actions' => $s->is_active ? ['close'] : [],
            'created_at' => $s->created_at?->toIso8601String(), 'updated_at' => $s->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $data['meetings'] = array_values($meetings->sortByDesc('scheduled_at')->map(fn (OneOnOneMeeting $m): array => [
                'id' => $m->id, 'scheduled_at' => $m->scheduled_at->toIso8601String(), 'status' => $m->status, 'held_at' => $m->held_at?->toIso8601String(),
                'cancellation_reason' => $m->cancellation_reason,
            ])->all());
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentMeeting(OneOnOneMeeting $m, string $userId): array
    {
        $series = $this->seriesOf($m);
        $items = OneOnOneItem::query()->where('one_on_one_meeting_id', $m->id)->orderBy('created_at')->get()->filter(fn (OneOnOneItem $i): bool => $this->visible($i, $userId));
        $carried = $this->openCommitments($series, $userId)->filter(fn (OneOnOneItem $i): bool => $i->one_on_one_meeting_id !== $m->id
            && (string) DB::table('one_on_one_meetings')->where('id', $i->one_on_one_meeting_id)->value('scheduled_at') < $m->scheduled_at->toDateTimeString());

        return [
            'id' => $m->id, 'series_id' => $series->id, 'scheduled_at' => $m->scheduled_at->toIso8601String(), 'status' => $m->status,
            'held_at' => $m->held_at?->toIso8601String(), 'held_by_name' => $m->held_by_user_id === null ? null : DB::table('users')->where('id', $m->held_by_user_id)->value('display_name'),
            'shared_notes' => $m->shared_notes, 'cancellation_reason' => $m->cancellation_reason,
            'manager_name' => $this->personName($series->manager_employment_id), 'report_name' => $this->personName($series->report_employment_id),
            'manager_employment_id' => $series->manager_employment_id, 'report_employment_id' => $series->report_employment_id,
            'items' => array_values($items->map(fn (OneOnOneItem $i): array => $this->presentItem($i, $userId))->all()),
            'carried_commitments' => array_values($carried->map(fn (OneOnOneItem $i): array => $this->presentItem($i, $userId))->all()),
            'allowed_actions' => $series->is_active ? $this->meetings->allowedActions($m->status) : [],
            'created_at' => $m->created_at?->toIso8601String(), 'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentItem(OneOnOneItem $i, string $userId): array
    {
        return [
            'id' => $i->id, 'meeting_id' => $i->one_on_one_meeting_id, 'kind' => $i->kind, 'content' => $i->content, 'is_private' => $i->is_private,
            'is_mine' => $i->author_user_id === $userId,
            'author_name' => DB::table('users')->where('id', $i->author_user_id)->value('display_name'),
            'owner_employment_id' => $i->owner_employment_id, 'owner_name' => $i->owner_employment_id === null ? null : $this->personName($i->owner_employment_id),
            'due_on' => $i->due_on?->toDateString(), 'status' => $i->status,
            'overdue' => $i->kind === 'commitment' && $i->status === 'open' && $i->due_on !== null && $i->due_on->toDateString() < LocalDate::string(),
            'completed_at' => $i->completed_at?->toIso8601String(),
            'allowed_actions' => $i->kind === 'commitment' ? $this->commitments->allowedActions($i->status) : [],
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------- Internos

    /** RN-FBK-01: lo privado solo lo ve su autor. */
    private function visible(OneOnOneItem $item, string $userId): bool
    {
        return ! $item->is_private || $item->author_user_id === $userId;
    }

    /**
     * @return Collection<int, OneOnOneItem>
     */
    private function openCommitments(OneOnOneSeries $series, string $userId): Collection
    {
        return OneOnOneItem::query()->where('kind', 'commitment')->where('status', 'open')
            ->whereIn('one_on_one_meeting_id', DB::table('one_on_one_meetings')->where('one_on_one_series_id', $series->id)->select('id'))
            ->orderBy('due_on')->get()->filter(fn (OneOnOneItem $i): bool => $this->visible($i, $userId))->values();
    }

    private function scheduleNext(OneOnOneMeeting $meeting): void
    {
        $series = $this->seriesOf($meeting);
        if (! $series->is_active || OneOnOneMeeting::query()->where('one_on_one_series_id', $series->id)->where('status', 'scheduled')->exists()) {
            return;
        }
        $at = $this->advance($series, CarbonImmutable::parse($meeting->scheduled_at));
        while ($at->lt(now())) {
            $at = $this->advance($series, $at);
        }
        $next = new OneOnOneMeeting;
        $next->forceFill(['one_on_one_series_id' => $series->id, 'scheduled_at' => $at, 'status' => 'scheduled'])->save();
    }

    private function advance(OneOnOneSeries $series, CarbonImmutable $from): CarbonImmutable
    {
        return match ($series->cadence) {
            'weekly' => $from->addWeek(),
            'monthly' => $from->addMonthNoOverflow(),
            'custom' => $from->addDays(max(1, (int) $series->cadence_days)),
            default => $from->addWeeks(2),
        };
    }

    private function seriesOf(OneOnOneMeeting $meeting): OneOnOneSeries
    {
        return OneOnOneSeries::query()->whereKey($meeting->one_on_one_series_id)->firstOrFail();
    }

    /**
     * Relaciones laborales de la persona del usuario (todas: una serie cerrada sigue siendo suya).
     *
     * @return list<string>
     */
    public function myEmployments(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');

        return $person === null ? [] : array_values(DB::table('employments')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * @return list<string>
     */
    private function usersOf(string $employmentId): array
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $person === null ? [] : array_values(DB::table('users')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    private function personName(string $employmentId): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)->first(['p.first_names', 'p.paternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname);
    }
}
