<?php

namespace App\Modules\Communications\Infrastructure\Calendar;

use App\Modules\Communications\Application\Audience;
use App\Shared\Calendar\CalendarSource;
use App\Shared\Permissions\EffectivePermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * CIN-4 · Los eventos de RRHH aparecen en el calendario central (CFG-8) cuando su publicación sale. Quien gestiona
 * eventos ve todos; el resto, los de su segmento (RN-CIN-01). Los cancelados no se muestran.
 */
final class CompanyEventCalendarSource implements CalendarSource
{
    public function __construct(private readonly Audience $audience) {}

    public function key(): string
    {
        return 'company_events';
    }

    public function permission(): string
    {
        return 'engagement.announcements.view';
    }

    public function items(CarbonImmutable $from, CarbonImmutable $to, Request $request, ?EffectivePermissions $permissions): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }
        $q = DB::table('calendar_events as ce')->join('posts as p', 'p.id', '=', 'ce.post_id')
            ->whereNull('ce.deleted_at')->whereNull('p.deleted_at')->where('ce.kind', 'company_event')->where('ce.status', 'scheduled')
            ->where('p.status', 'published')
            ->where('ce.starts_at', '<=', $to->endOfDay())->whereRaw('coalesce(ce.ends_at, ce.starts_at) >= ?', [$from->startOfDay()]);
        if ($permissions === null || ! $permissions->has('engagement.announcements.manage_events')) {
            $q->whereIn('p.id', $this->audience->visiblePostIds((string) $user->getAuthIdentifier()));
        }

        return $q->orderBy('ce.starts_at')->limit(300)->get(['ce.id', 'ce.title', 'ce.location_text', 'ce.starts_at', 'ce.ends_at'])
            ->map(fn (\stdClass $e): array => [
                'id' => (string) $e->id,
                'title' => (string) $e->title,
                'subtitle' => $e->location_text,
                'starts_on' => CarbonImmutable::parse((string) $e->starts_at)->toDateString(),
                'ends_on' => CarbonImmutable::parse((string) ($e->ends_at ?? $e->starts_at))->toDateString(),
                'link' => '/experiencia/comunicaciones?evento='.$e->id,
                'tone' => 'event',
            ])->all();
    }
}
