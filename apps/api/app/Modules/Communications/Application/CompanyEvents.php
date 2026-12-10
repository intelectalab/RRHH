<?php

namespace App\Modules\Communications\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CIN-4 · Eventos de RRHH con inscripción. El evento nace con su publicación (kind=event) y aparece en el calendario de
 * RRHH cuando la publicación sale; lo ven e inscriben quienes están en su segmento. El cupo y el cierre de inscripción
 * se validan en el servidor; la asistencia la registra quien gestiona eventos.
 */
final class CompanyEvents
{
    public function __construct(
        private readonly Audience $audience,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Crea o actualiza el evento de una publicación.
     *
     * @param  array<string, mixed>  $in
     */
    public function saveForPost(string $postId, array $in, string $userId, bool $creating): void
    {
        $existing = DB::table('calendar_events')->where('post_id', $postId)->whereNull('deleted_at')->first();
        $title = (string) DB::table('posts')->where('id', $postId)->value('title');
        $starts = $this->date($in['starts_at'] ?? $existing?->starts_at, 'event.starts_at', true);
        $ends = $this->date($in['ends_at'] ?? $existing?->ends_at, 'event.ends_at', false);
        if ($starts === null) {
            throw Posts::invalid('event.starts_at', (string) trans('communications.events.starts_required'));
        }
        if ($ends !== null && $ends->lt($starts)) {
            throw Posts::invalid('event.ends_at', (string) trans('communications.events.ends_before'));
        }
        $capacity = $in['capacity'] ?? $existing?->capacity;
        if ($capacity !== null && $capacity !== '' && (! is_numeric($capacity) || (int) $capacity < 1)) {
            throw Posts::invalid('event.capacity', (string) trans('communications.events.capacity_invalid'));
        }
        $closes = $this->date($in['registration_closes_at'] ?? $existing?->registration_closes_at, 'event.registration_closes_at', false);
        if ($closes !== null && $closes->gt($starts)) {
            throw Posts::invalid('event.registration_closes_at', (string) trans('communications.events.closes_after'));
        }
        $row = [
            'title' => $title, 'kind' => 'company_event', 'starts_at' => $starts->toIso8601String(), 'ends_at' => $ends?->toIso8601String(),
            'all_day' => filter_var($in['all_day'] ?? ($existing === null ? false : $existing->all_day), FILTER_VALIDATE_BOOL),
            'location_text' => isset($in['location_text']) ? (string) $in['location_text'] : $existing?->location_text,
            'registration_required' => filter_var($in['registration_required'] ?? ($existing === null ? false : $existing->registration_required), FILTER_VALIDATE_BOOL),
            'capacity' => $capacity === null || $capacity === '' ? null : (int) $capacity,
            'registration_closes_at' => $closes?->toIso8601String(), 'visibility' => 'audience',
        ];
        if ($existing === null) {
            DB::table('calendar_events')->insert($row + ['tenant_id' => TenancyScope::requireTenant(), 'post_id' => $postId, 'created_by_user_id' => $userId,
                'subject_type' => 'post', 'subject_id' => $postId]);
        } else {
            DB::table('calendar_events')->where('id', $existing->id)->update($row + ['updated_at' => now()]);
        }
    }

    /** RN-CIN-06 · La versión nueva de un evento publicado lleva su propio evento (con los mismos datos). */
    public function copyForRevision(string $fromPostId, string $toPostId): void
    {
        $e = DB::table('calendar_events')->where('post_id', $fromPostId)->whereNull('deleted_at')->first();
        if ($e === null) {
            return;
        }
        $row = (array) $e;
        unset($row['id'], $row['created_at'], $row['updated_at'], $row['deleted_at'], $row['lock_version']);
        DB::table('calendar_events')->insert(['post_id' => $toPostId, 'subject_id' => $toPostId] + $row);
    }

    /** Al publicarse la publicación del evento: evento creado (calendario de RRHH). */
    public function announce(string $postId): void
    {
        $e = DB::table('calendar_events')->where('post_id', $postId)->whereNull('deleted_at')->first();
        if ($e === null) {
            return;
        }
        $this->outbox->record(DomainEventTypes::COMPANY_EVENT_CREATED, 'calendar_event', (string) $e->id,
            ['calendar_event_id' => (string) $e->id, 'post_id' => $postId, 'starts_at' => CarbonImmutable::parse((string) $e->starts_at)->toIso8601String()]);
    }

    /**
     * Eventos publicados del segmento del usuario (o todos para quien gestiona eventos).
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId, bool $manager, ?string $from, ?string $to): array
    {
        $q = $this->base($userId, $manager);
        if ($from !== null) {
            $q->where('ce.starts_at', '>=', CarbonImmutable::parse($from)->startOfDay());
        } else {
            $q->where('ce.starts_at', '>=', now()->subDays(30));
        }
        if ($to !== null) {
            $q->where('ce.starts_at', '<=', CarbonImmutable::parse($to)->endOfDay());
        }

        return $q->orderBy('ce.starts_at')->limit(200)->get(['ce.*'])->map(fn (\stdClass $e): array => $this->present($e, $userId))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId, bool $manager): array
    {
        return $this->present($this->visible($id, $userId, $manager), $userId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forPost(string $postId, string $userId): ?array
    {
        $e = DB::table('calendar_events')->where('post_id', $postId)->whereNull('deleted_at')->first();

        return $e === null ? null : $this->present($e, $userId);
    }

    public function visible(string $id, string $userId, bool $manager): \stdClass
    {
        if (! Str::isUuid($id)) {
            throw Posts::notFound();
        }
        $e = $this->base($userId, $manager)->where('ce.id', $id)->first(['ce.*']);
        if ($e === null) {
            throw Posts::notFound();
        }

        return $e;
    }

    /**
     * @return array<string, mixed>
     */
    public function register(string $id, string $userId): array
    {
        $e = $this->visible($id, $userId, false);
        DB::transaction(function () use ($e, $userId): void {
            $e = DB::table('calendar_events')->where('id', $e->id)->lockForUpdate()->first();
            if ($e === null) {
                throw Posts::notFound();
            }
            $this->assertOpen($e);
            $current = DB::table('event_registrations')->where('calendar_event_id', $e->id)->where('user_id', $userId)->first();
            if ($current !== null && $current->status === 'registered') {
                throw new AyniException('invalid_transition', 409, (string) trans('communications.events.already_registered'));
            }
            if ($e->capacity !== null && DB::table('event_registrations')->where('calendar_event_id', $e->id)->whereIn('status', ['registered', 'attended'])->count() >= (int) $e->capacity) {
                throw new AyniException('event_full', 409, (string) trans('communications.events.full'));
            }
            $employment = $this->audience->ownEmployments($userId)[0] ?? null;
            if ($current === null) {
                DB::table('event_registrations')->insert(['tenant_id' => TenancyScope::requireTenant(), 'calendar_event_id' => $e->id, 'user_id' => $userId,
                    'employment_id' => $employment, 'status' => 'registered', 'registered_at' => now()]);
            } else {
                DB::table('event_registrations')->where('id', $current->id)->update(['status' => 'registered', 'registered_at' => now(), 'cancelled_at' => null, 'updated_at' => now()]);
            }
            $this->audit->record('event.registered', 'calendar_event', (string) $e->id, null, ['user_id' => $userId]);
        });

        return $this->show($id, $userId, false);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelRegistration(string $id, string $userId): array
    {
        $e = $this->visible($id, $userId, false);
        $current = DB::table('event_registrations')->where('calendar_event_id', $e->id)->where('user_id', $userId)->first();
        if ($current === null || $current->status !== 'registered' || CarbonImmutable::parse((string) $e->starts_at)->isPast()) {
            throw new AyniException('invalid_transition', 409, (string) trans('communications.events.cannot_cancel'));
        }
        DB::transaction(function () use ($current, $e, $userId): void {
            DB::table('event_registrations')->where('id', $current->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'updated_at' => now()]);
            $this->audit->record('event.registration_cancelled', 'calendar_event', (string) $e->id, ['status' => 'registered'], ['status' => 'cancelled', 'user_id' => $userId]);
        });

        return $this->show($id, $userId, false);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function registrations(string $id, string $userId): array
    {
        $e = $this->visible($id, $userId, true);

        return DB::table('event_registrations as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('employments as em', 'em.id', '=', 'r.employment_id')
            ->where('r.calendar_event_id', $e->id)->orderBy('u.display_name')
            ->get(['r.id', 'r.user_id', 'r.employment_id', 'r.status', 'r.registered_at', 'r.cancelled_at', 'r.attendance_marked_at', 'u.display_name', 'em.employee_code'])
            ->map(fn (\stdClass $r): array => [
                'id' => (string) $r->id, 'user_id' => (string) $r->user_id, 'employment_id' => $r->employment_id, 'employee_code' => $r->employee_code,
                'name' => (string) $r->display_name, 'status' => (string) $r->status,
                'registered_at' => CarbonImmutable::parse((string) $r->registered_at)->toIso8601String(),
                'cancelled_at' => $r->cancelled_at === null ? null : CarbonImmutable::parse((string) $r->cancelled_at)->toIso8601String(),
            ])->all();
    }

    /**
     * @param  mixed  $items
     * @return array<int, array<string, mixed>>
     */
    public function attendance(string $id, $items, string $userId): array
    {
        $e = $this->visible($id, $userId, true);
        if ($e->status === 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('communications.events.cancelled'));
        }
        if (CarbonImmutable::parse((string) $e->starts_at)->isFuture()) {
            throw new AyniException('event_not_started', 409, (string) trans('communications.events.not_started'));
        }
        if (! is_array($items) || $items === []) {
            throw Posts::invalid('items', (string) trans('communications.events.items_required'));
        }
        DB::transaction(function () use ($e, $items): void {
            foreach ($items as $i) {
                $uid = is_array($i) ? (string) ($i['user_id'] ?? '') : '';
                $reg = Str::isUuid($uid) ? DB::table('event_registrations')->where('calendar_event_id', $e->id)->where('user_id', $uid)->whereIn('status', ['registered', 'attended', 'no_show'])->first() : null;
                if ($reg === null) {
                    throw Posts::invalid('items', (string) trans('communications.events.not_registered'));
                }
                $status = filter_var($i['attended'] ?? false, FILTER_VALIDATE_BOOL) ? 'attended' : 'no_show';
                DB::table('event_registrations')->where('id', $reg->id)->update(['status' => $status, 'attendance_marked_at' => now(), 'updated_at' => now()]);
                $this->audit->record('event.attendance_marked', 'calendar_event', (string) $e->id, ['status' => $reg->status], ['status' => $status, 'user_id' => $uid]);
            }
        });

        return $this->registrations($id, '');
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $id, string $userId, string $reason): array
    {
        $e = $this->visible($id, $userId, true);
        if ($e->status === 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('communications.events.cancelled'));
        }
        if (trim($reason) === '') {
            throw Posts::invalid('reason', (string) trans('communications.posts.reason_required'));
        }
        DB::transaction(function () use ($e, $reason): void {
            DB::table('calendar_events')->where('id', $e->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit->record('event.cancelled', 'calendar_event', (string) $e->id, ['status' => $e->status], ['status' => 'cancelled'], $reason);
            $this->outbox->record(DomainEventTypes::COMPANY_EVENT_CANCELLED, 'calendar_event', (string) $e->id, ['calendar_event_id' => (string) $e->id, 'reason' => $reason]);
        });

        return $this->show($id, $userId, true);
    }

    /** Aviso a los inscritos de un evento cancelado (suscriptor). */
    public function notifyCancelled(string $eventId, string $reason): int
    {
        $e = DB::table('calendar_events')->where('id', $eventId)->first();
        if ($e === null) {
            return 0;
        }
        $users = DB::table('event_registrations')->where('calendar_event_id', $eventId)->where('status', 'registered')->pluck('user_id')->map(fn ($v): string => (string) $v)->all();

        return $users === [] ? 0 : app(Notifier::class)->notify('announcements.event_cancelled', $users, ['title' => (string) $e->title, 'reason' => $reason], 'calendar_event', $eventId);
    }

    /** Eventos con publicación vigente del segmento (o todos los de publicaciones para quien gestiona eventos). */
    private function base(string $userId, bool $manager): Builder
    {
        $q = DB::table('calendar_events as ce')->join('posts as p', 'p.id', '=', 'ce.post_id')->whereNull('ce.deleted_at')->whereNull('p.deleted_at')
            ->where('ce.kind', 'company_event');
        if ($manager) {
            return $q;
        }

        return $q->where('p.status', 'published')->whereIn('p.id', $this->audience->visiblePostIds($userId));
    }

    private function assertOpen(\stdClass $e): void
    {
        if ($e->status === 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('communications.events.cancelled'));
        }
        if (! $e->registration_required) {
            throw new AyniException('invalid_transition', 409, (string) trans('communications.events.no_registration'));
        }
        $limit = $e->registration_closes_at ?? $e->starts_at;
        if (CarbonImmutable::parse((string) $limit)->isPast()) {
            throw new AyniException('registration_closed', 409, (string) trans('communications.events.closed'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $e, string $userId): array
    {
        $count = DB::table('event_registrations')->where('calendar_event_id', $e->id)->whereIn('status', ['registered', 'attended'])->count();
        $mine = DB::table('event_registrations')->where('calendar_event_id', $e->id)->where('user_id', $userId)->value('status');
        $iso = fn ($v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
        $open = $e->status === 'scheduled' && (bool) $e->registration_required
            && CarbonImmutable::parse((string) ($e->registration_closes_at ?? $e->starts_at))->isFuture()
            && ($e->capacity === null || $count < (int) $e->capacity);

        return [
            'id' => (string) $e->id, 'title' => (string) $e->title, 'post_id' => $e->post_id, 'starts_at' => $iso($e->starts_at), 'ends_at' => $iso($e->ends_at),
            'all_day' => (bool) $e->all_day, 'location_text' => $e->location_text, 'status' => (string) $e->status,
            'registration_required' => (bool) $e->registration_required, 'capacity' => $e->capacity === null ? null : (int) $e->capacity,
            'registration_closes_at' => $iso($e->registration_closes_at), 'registered_count' => $count,
            'my_registration_status' => $mine === null ? null : (string) $mine, 'can_register' => $open && $mine !== 'registered',
            'created_at' => $iso($e->created_at), 'updated_at' => $iso($e->updated_at),
        ];
    }

    private function date(mixed $v, string $field, bool $required): ?CarbonImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v);
        } catch (\Throwable) {
            throw Posts::invalid($field, (string) trans('communications.posts.date_invalid'));
        }
    }
}
