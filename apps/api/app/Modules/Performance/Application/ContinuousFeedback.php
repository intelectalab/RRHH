<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Infrastructure\Models\Feedback;
use App\Modules\Performance\Infrastructure\Models\FeedbackRequest;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FBK-3 · Feedback continuo: pedir, dar (reconocimiento, constructivo o seguimiento) y consultar, con visibilidad.
 *
 * - RN-FBK-02 (se aplica aquí, en la consulta): recipient = autor y receptor; recipient_and_manager = además el jefe
 *   vigente del receptor; manager_only = autor y jefe vigente; private = solo su autor. El jefe ve lo de su equipo
 *   solo con performance.feedback.view_team.
 * - Quien recibe feedback sabe quién lo dio, salvo que la política (desempeno.feedback_anonimo) permita el anonimato y
 *   el autor lo elija: entonces el autor no viaja en la respuesta para nadie más que él.
 * - La solicitud aparece en Pendientes de quien debe responder; responder crea el feedback y declinar lleva motivo.
 * - RN-FBK-05: los indicadores de uso cuentan, nunca muestran contenido.
 * - Puede vincularse a una competencia o a un objetivo; FBK-4 lo muestra al evaluador según esta misma visibilidad.
 */
final class ContinuousFeedback
{
    public const KINDS = ['praise', 'constructive', 'note'];

    public const VISIBILITIES = ['recipient', 'recipient_and_manager', 'manager_only', 'private'];

    public function __construct(
        private readonly OneOnOnes $oneOnOnes,
        private readonly PerformanceAccess $access,
        private readonly MasterData $masterData,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
        private readonly ParameterResolver $parameters,
    ) {}

    // ---------------------------------------------------------------- Feedback

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, string $box): array
    {
        $mine = $this->oneOnOnes->myEmployments($userId);
        $query = Feedback::query()->orderByDesc('created_at')->limit(500);
        $rows = match ($box) {
            'given' => $query->where('author_user_id', $userId)->get(),
            'team' => $this->access->has($userId, 'performance.feedback.view_team')
                ? $query->whereIn('visibility', ['recipient_and_manager', 'manager_only'])->where('author_user_id', '!=', $userId)->get()
                    ->filter(fn (Feedback $f): bool => $this->isCurrentManager($f->about_employment_id, $mine))
                : collect(),
            default => $mine === [] ? collect() : $query->whereIn('about_employment_id', $mine)->whereIn('visibility', ['recipient', 'recipient_and_manager'])
                ->where('author_user_id', '!=', $userId)->get(),
        };

        return array_values($rows->map(fn (Feedback $f): array => $this->present($f, $userId))->all());
    }

    public function find(string $id, string $userId): Feedback
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $f = Feedback::query()->whereKey($id)->first();
        abort_unless($f instanceof Feedback && $this->canSee($f, $userId), 404);

        return $f;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function give(string $userId, array $input): Feedback
    {
        $request = null;
        if (isset($input['feedback_request_id'])) {
            $request = FeedbackRequest::query()->whereKey((string) $input['feedback_request_id'])->where('asked_user_id', $userId)->first();
            if (! $request instanceof FeedbackRequest) {
                throw ValidationException::withMessages(['feedback_request_id' => [(string) trans('performance.feedback.request_invalid')]]);
            }
            if ($request->status !== 'pending') {
                throw new AyniException('invalid_transition', 409, (string) trans('performance.feedback.request_closed'));
            }
            $input['about_employment_id'] ??= $request->about_employment_id;
            $input['competency_id'] ??= $request->competency_id;
            $input['goal_id'] ??= $request->goal_id;
        }
        if (! isset($input['about_employment_id'])) {
            throw ValidationException::withMessages(['about_employment_id' => [(string) trans('validation.required', ['attribute' => 'about_employment_id'])]]);
        }
        $about = (string) $input['about_employment_id'];
        if (in_array($about, $this->oneOnOnes->myEmployments($userId), true)) {
            throw ValidationException::withMessages(['about_employment_id' => [(string) trans('performance.feedback.not_self')]]);
        }
        if (! in_array(DB::table('employments')->where('id', $about)->value('status'), ['active', 'suspended', 'terminating'], true)) {
            // Caso borde: feedback hacia alguien que cesó.
            throw ValidationException::withMessages(['about_employment_id' => [(string) trans('performance.feedback.about_inactive')]]);
        }
        $anonymous = (bool) ($input['is_anonymous'] ?? false);
        if ($anonymous && ! $this->anonymityAllowed()) {
            throw ValidationException::withMessages(['is_anonymous' => [(string) trans('performance.feedback.anonymous_not_allowed')]]);
        }

        return DB::transaction(function () use ($userId, $input, $about, $anonymous, $request): Feedback {
            $f = new Feedback;
            $f->forceFill(['about_employment_id' => $about, 'author_user_id' => $userId, 'feedback_request_id' => $request?->id,
                'kind' => $input['kind'], 'content' => trim((string) $input['content']), 'visibility' => $input['visibility'] ?? 'recipient',
                'competency_id' => $input['competency_id'] ?? null, 'goal_id' => $input['goal_id'] ?? null, 'is_anonymous' => $anonymous])->save();
            if ($request instanceof FeedbackRequest) {
                $request->forceFill(['status' => 'answered', 'answered_at' => now()])->save();
            }
            $this->outbox->record(DomainEventTypes::FEEDBACK_GIVEN, 'feedback', $f->id, ['feedback_id' => $f->id, 'about_employment_id' => $about, 'visibility' => $f->visibility]);
            if (in_array($f->visibility, ['recipient', 'recipient_and_manager'], true)) {
                $this->notifier->notify('feedback.received', $this->usersOf($about), ['author' => $anonymous ? (string) trans('performance.feedback.anonymous') : $this->userName($userId)], 'feedback', $f->id);
            }

            return $f->refresh();
        });
    }

    // ---------------------------------------------------------------- Solicitudes

    /**
     * @return list<array<string, mixed>>
     */
    public function requests(string $userId, string $box): array
    {
        $query = FeedbackRequest::query()->orderByDesc('created_at')->limit(500);
        $query->where($box === 'sent' ? 'requester_user_id' : 'asked_user_id', $userId);

        return array_values($query->get()->map(fn (FeedbackRequest $r): array => $this->presentRequest($r, $userId))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function request(string $userId, array $input): FeedbackRequest
    {
        $mine = $this->oneOnOnes->myEmployments($userId);
        $about = (string) ($input['about_employment_id'] ?? ($this->access->ownEmployments($userId)[0] ?? ''));
        if ($about === '') {
            throw ValidationException::withMessages(['about_employment_id' => [(string) trans('validation.required', ['attribute' => 'about_employment_id'])]]);
        }
        if (! in_array($about, $mine, true) && ! ($this->access->has($userId, 'performance.feedback.view_team') && $this->isCurrentManager($about, $mine))) {
            throw new AyniException('forbidden', 403, (string) trans('performance.feedback.request_scope'));
        }
        if (! isset($input['asked_user_id']) && isset($input['asked_employment_id'])) {
            $input['asked_user_id'] = $this->usersOf((string) $input['asked_employment_id'])[0] ?? null;
            if ($input['asked_user_id'] === null) {
                throw ValidationException::withMessages(['asked_employment_id' => [(string) trans('performance.feedback.no_account')]]);
            }
        }
        if ((string) $input['asked_user_id'] === $userId) {
            throw ValidationException::withMessages(['asked_user_id' => [(string) trans('performance.feedback.not_self')]]);
        }

        return DB::transaction(function () use ($userId, $input, $about): FeedbackRequest {
            $r = new FeedbackRequest;
            $r->forceFill(['requester_user_id' => $userId, 'about_employment_id' => $about, 'asked_user_id' => $input['asked_user_id'],
                'question' => trim((string) $input['question']), 'due_on' => $input['due_on'] ?? null, 'status' => 'pending',
                'competency_id' => $input['competency_id'] ?? null, 'goal_id' => $input['goal_id'] ?? null])->save();
            $this->outbox->record(DomainEventTypes::FEEDBACK_REQUESTED, 'feedback_request', $r->id, ['feedback_request_id' => $r->id, 'asked_user_id' => $r->asked_user_id]);
            $this->notifier->notify('feedback.requested', [$r->asked_user_id], ['requester' => $this->userName($userId), 'about' => $this->personName($about)], 'feedback_request', $r->id);

            return $r->refresh();
        });
    }

    public function findRequest(string $id, string $userId): FeedbackRequest
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $r = FeedbackRequest::query()->whereKey($id)->where(fn ($q) => $q->where('asked_user_id', $userId)->orWhere('requester_user_id', $userId))->first();
        abort_unless($r instanceof FeedbackRequest, 404);

        return $r;
    }

    public function decline(FeedbackRequest $r, string $userId, string $reason): FeedbackRequest
    {
        if ($r->asked_user_id !== $userId) {
            throw new AyniException('forbidden', 403, (string) trans('performance.feedback.only_asked'));
        }
        if ($r->status !== 'pending') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.feedback.request_closed'));
        }
        $r->forceFill(['status' => 'declined', 'declined_at' => now(), 'decline_reason' => $reason])->save();

        return $r->refresh();
    }

    // ---------------------------------------------------------------- Indicadores (RN-FBK-05)

    /**
     * Frecuencia y cumplimiento sin contenido: series, reuniones realizadas, compromisos y feedback por tipo.
     *
     * @return array<string, mixed>
     */
    public function usage(string $userId, string $since): array
    {
        $scope = $this->access->scope($userId, 'performance.feedback.view_usage');
        $within = function ($q, string $column) use ($scope): void {
            if ($scope !== null) {
                [$sql, $bindings] = $scope;
                $q->whereRaw("{$column} IN ({$sql})", $bindings);
            }
        };
        $series = DB::table('one_on_one_series')->whereNull('deleted_at')->tap(fn ($q) => $within($q, 'report_employment_id'));
        $seriesIds = (clone $series)->pluck('id');
        $meetings = DB::table('one_on_one_meetings')->whereIn('one_on_one_series_id', $seriesIds)->where('scheduled_at', '>=', $since);
        $commitments = DB::table('one_on_one_items')->where('kind', 'commitment')->whereIn('one_on_one_meeting_id', DB::table('one_on_one_meetings')->whereIn('one_on_one_series_id', $seriesIds)->select('id'));
        $feedback = DB::table('feedback_entries')->whereNull('deleted_at')->where('created_at', '>=', $since)->tap(fn ($q) => $within($q, 'about_employment_id'));
        $requests = DB::table('feedback_requests')->where('created_at', '>=', $since)->tap(fn ($q) => $within($q, 'about_employment_id'));

        return [
            'since' => $since,
            'series_active' => (clone $series)->where('is_active', true)->count(),
            'meetings_held' => (clone $meetings)->where('status', 'held')->count(),
            'meetings_cancelled' => (clone $meetings)->where('status', 'cancelled')->count(),
            'commitments_open' => (clone $commitments)->where('status', 'open')->count(),
            'commitments_done' => (clone $commitments)->where('status', 'done')->count(),
            'commitments_overdue' => (clone $commitments)->where('status', 'open')->where('due_on', '<', LocalDate::string())->count(),
            'feedback_by_kind' => collect(self::KINDS)->mapWithKeys(fn (string $k): array => [$k => (clone $feedback)->where('kind', $k)->count()])->all(),
            'requests_pending' => (clone $requests)->where('status', 'pending')->count(),
            'requests_answered' => (clone $requests)->where('status', 'answered')->count(),
        ];
    }

    // ---------------------------------------------------------------- FBK-4

    /**
     * Feedback del periodo sobre una relación laboral que puede ver quien evalúa, según la visibilidad (nunca el
     * privado del autor) y sin el autor si es anónimo.
     *
     * @return list<array<string, mixed>>
     */
    public function forReview(string $employmentId, string $viewerUserId, bool $viewerIsManager, bool $viewerIsEvaluee, string $from, string $to): array
    {
        $visibilities = array_values(array_unique(array_merge(
            $viewerIsManager ? ['recipient_and_manager', 'manager_only'] : [],
            $viewerIsEvaluee ? ['recipient', 'recipient_and_manager'] : [],
        )));
        if ($visibilities === []) {
            return [];
        }

        return array_values(Feedback::query()->where('about_employment_id', $employmentId)->whereIn('visibility', $visibilities)
            ->whereBetween('created_at', [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()])
            ->orderBy('created_at')->get()->map(fn (Feedback $f): array => $this->present($f, $viewerUserId))->all());
    }

    // ---------------------------------------------------------------- Presentación

    /**
     * @return array<string, mixed>
     */
    public function present(Feedback $f, string $userId): array
    {
        $mine = $f->author_user_id === $userId;

        return [
            'id' => $f->id, 'about_employment_id' => $f->about_employment_id, 'about_name' => $this->personName($f->about_employment_id),
            'author_name' => $f->is_anonymous && ! $mine ? null : $this->userName($f->author_user_id), 'is_mine' => $mine,
            'kind' => $f->kind, 'content' => $f->content, 'visibility' => $f->visibility, 'is_anonymous' => $f->is_anonymous,
            'competency_id' => $f->competency_id, 'competency_name' => $f->competency_id === null ? null : DB::table('competencies')->where('id', $f->competency_id)->value('name'),
            'goal_id' => $f->goal_id, 'goal_title' => $f->goal_id === null ? null : DB::table('goals')->where('id', $f->goal_id)->value('title'),
            'feedback_request_id' => $f->feedback_request_id,
            'created_at' => $f->created_at?->toIso8601String(), 'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentRequest(FeedbackRequest $r, string $userId): array
    {
        return [
            'id' => $r->id, 'requester_name' => $this->userName($r->requester_user_id), 'asked_user_id' => $r->asked_user_id, 'asked_name' => $this->userName($r->asked_user_id),
            'about_employment_id' => $r->about_employment_id, 'about_name' => $this->personName($r->about_employment_id),
            'question' => $r->question, 'due_on' => $r->due_on?->toDateString(), 'status' => $r->status,
            'competency_id' => $r->competency_id, 'goal_id' => $r->goal_id, 'decline_reason' => $r->decline_reason,
            'answered_at' => $r->answered_at?->toIso8601String(), 'is_for_me' => $r->asked_user_id === $userId,
            'allowed_actions' => $r->status === 'pending' && $r->asked_user_id === $userId ? ['answer', 'decline'] : [],
            'created_at' => $r->created_at?->toIso8601String(), 'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------- Internos

    /** RN-FBK-02 aplicada a un registro. */
    private function canSee(Feedback $f, string $userId): bool
    {
        if ($f->author_user_id === $userId) {
            return true;
        }
        $mine = $this->oneOnOnes->myEmployments($userId);
        $recipient = in_array($f->about_employment_id, $mine, true);

        return match ($f->visibility) {
            'recipient' => $recipient,
            'recipient_and_manager' => $recipient || ($this->access->has($userId, 'performance.feedback.view_team') && $this->isCurrentManager($f->about_employment_id, $mine)),
            'manager_only' => $this->access->has($userId, 'performance.feedback.view_team') && $this->isCurrentManager($f->about_employment_id, $mine),
            default => false,
        };
    }

    /**
     * @param  list<string>  $mine
     */
    private function isCurrentManager(string $employmentId, array $mine): bool
    {
        $manager = $this->masterData->managerAt($employmentId, LocalDate::string());

        return $manager !== null && in_array($manager, $mine, true);
    }

    private function anonymityAllowed(): bool
    {
        $v = $this->parameters->value('desempeno.feedback_anonimo', null);

        return $v === true || $v === 'true' || $v === 1 || $v === '1';
    }

    /**
     * @return list<string>
     */
    private function usersOf(string $employmentId): array
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $person === null ? [] : array_values(DB::table('users')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    private function userName(string $userId): string
    {
        return (string) DB::table('users')->where('id', $userId)->value('display_name');
    }

    private function personName(string $employmentId): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)->first(['p.first_names', 'p.paternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname);
    }
}
