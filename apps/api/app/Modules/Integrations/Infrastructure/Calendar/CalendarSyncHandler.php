<?php

namespace App\Modules\Integrations\Infrastructure\Calendar;

use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;
use App\Shared\Security\BlindIndex;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * INT-6 · Sincronización programada del calendario: reuniones 1:1 y capacitaciones presenciales o en línea de los
 * próximos días van al calendario de cada participante que conectó el suyo con reuniones habilitadas; las canceladas
 * se retiran. La clave incluye el estado y la hora, así un cambio se reenvía y lo ya enviado no se duplica.
 */
final class CalendarSyncHandler implements SyncHandler
{
    private const DAYS_AHEAD = 60;

    public function categories(): array
    {
        return ['calendar'];
    }

    public function resources(): array
    {
        return ['meetings', 'training_sessions'];
    }

    public function direction(string $resource): string
    {
        return 'outbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        $from = CarbonImmutable::now()->subDay();
        $to = CarbonImmutable::now()->addDays(self::DAYS_AHEAD);
        $events = $resource === 'meetings' ? $this->meetings($from, $to) : $this->sessions($from, $to);
        $links = $this->links($context->integrationId);
        $upserts = [];
        $cancels = [];
        foreach ($events as $e) {
            foreach ($e['employments'] as $employmentId) {
                foreach ($this->usersOf($employmentId) as $userId) {
                    if (! isset($links[$userId])) {
                        continue;
                    }
                    $key = $resource.':'.$e['id'].':'.$userId;
                    if ($e['cancelled']) {
                        $cancels[] = ['key' => $key];
                    } else {
                        $upserts[] = ['key' => $key, 'calendar' => $links[$userId], 'title' => $e['title'], 'starts_at' => $e['starts_at'], 'ends_at' => $e['ends_at'],
                            'location' => $e['location'], 'meeting_url' => $e['meeting_url']];
                    }
                }
            }
        }
        $failed = 0;
        $log = [];
        foreach ([['calendar_events', $upserts], ['calendar_cancellations', $cancels]] as [$res, $records]) {
            if ($records === []) {
                continue;
            }
            foreach ($context->push($res, $records, $res.':'.hash('sha256', (string) json_encode($records))) as $r) {
                if (! $r['ok']) {
                    $failed++;
                    $log[] = ['key' => $r['key'], 'error' => $r['error']];
                }
            }
        }

        return ['total' => count($upserts) + count($cancels), 'failed' => $failed, 'log' => $log];
    }

    /** @return list<array{id: string, title: string, starts_at: string, ends_at: string, location: string|null, meeting_url: string|null, cancelled: bool, employments: list<string>}> */
    private function meetings(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(DB::table('one_on_one_meetings AS m')->join('one_on_one_series AS s', 's.id', '=', 'm.one_on_one_series_id')
            ->whereBetween('m.scheduled_at', [$from, $to])->whereIn('m.status', ['scheduled', 'cancelled'])
            ->get(['m.id', 'm.scheduled_at', 'm.status', 'm.updated_at', 's.manager_employment_id', 's.report_employment_id'])
            ->map(fn (\stdClass $m): array => ['id' => $m->id.'@'.CarbonImmutable::parse($m->scheduled_at)->timestamp, 'title' => (string) trans('integrations.calendar.one_on_one_title'),
                'starts_at' => CarbonImmutable::parse($m->scheduled_at)->toIso8601String(), 'ends_at' => CarbonImmutable::parse($m->scheduled_at)->addMinutes(30)->toIso8601String(),
                'location' => null, 'meeting_url' => null, 'cancelled' => $m->status === 'cancelled', 'employments' => [(string) $m->manager_employment_id, (string) $m->report_employment_id]])
            ->all());
    }

    /** @return list<array{id: string, title: string, starts_at: string, ends_at: string, location: string|null, meeting_url: string|null, cancelled: bool, employments: list<string>}> */
    private function sessions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(DB::table('training_sessions')->whereNull('deleted_at')->whereBetween('starts_at', [$from, $to])->whereIn('status', ['scheduled', 'cancelled'])
            ->get(['id', 'title', 'starts_at', 'ends_at', 'status', 'location_text', 'meeting_url'])
            ->map(fn (\stdClass $s): array => ['id' => $s->id.'@'.CarbonImmutable::parse($s->starts_at)->timestamp, 'title' => (string) $s->title,
                'starts_at' => CarbonImmutable::parse($s->starts_at)->toIso8601String(), 'ends_at' => CarbonImmutable::parse($s->ends_at)->toIso8601String(),
                'location' => $s->location_text, 'meeting_url' => $s->meeting_url, 'cancelled' => $s->status === 'cancelled',
                'employments' => array_values(DB::table('enrollments')->where('training_session_id', $s->id)->where('status', '<>', 'cancelled')->pluck('employment_id')->map(fn ($v): string => (string) $v)->all())])
            ->all());
    }

    /** @return array<string, string> user_id => cuenta de calendario (con reuniones habilitadas) */
    private function links(string $integrationId): array
    {
        $out = [];
        foreach (DB::table('calendar_links')->where('integration_id', $integrationId)->where('status', 'active')->where('sync_meetings', true)->get(['user_id', 'account_email_enc']) as $l) {
            $out[(string) $l->user_id] = $l->account_email_enc === null ? self::primaryEmail((string) $l->user_id) : FieldCipher::decrypt((string) $l->account_email_enc);
        }

        return $out;
    }

    /** @return list<string> */
    private function usersOf(string $employmentId): array
    {
        return array_values(DB::table('employments AS e')->join('users AS u', 'u.person_id', '=', 'e.person_id')->where('e.id', $employmentId)->whereNull('u.deleted_at')
            ->pluck('u.id')->map(fn ($v): string => (string) $v)->all());
    }

    public static function primaryEmail(string $userId): string
    {
        $enc = DB::table('user_identities')->where('user_id', $userId)->where('kind', 'email')->orderByDesc('is_primary')->value('identifier_enc');

        return $enc === null ? '' : FieldCipher::decrypt((string) $enc);
    }

    /** Usuario por correo (para quien conecta un calendario distinto de su correo de ingreso). */
    public static function userByEmail(string $email): ?string
    {
        $v = DB::table('user_identities')->where('kind', 'email')->where('identifier_hash', BlindIndex::for('email', $email))->value('user_id');

        return $v === null ? null : (string) $v;
    }
}
