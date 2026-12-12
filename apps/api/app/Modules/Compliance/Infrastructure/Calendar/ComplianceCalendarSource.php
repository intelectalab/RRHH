<?php

namespace App\Modules\Compliance\Infrastructure\Calendar;

use App\Modules\Compliance\Application\Obligations;
use App\Shared\Calendar\CalendarSource;
use App\Shared\Permissions\EffectivePermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * CUM-3 · Calendario de cumplimiento en el calendario central: vencimientos y revisiones de obligaciones, evidencias
 * por vencer y plazos de la casilla electrónica, con el alcance de quien consulta.
 */
final class ComplianceCalendarSource implements CalendarSource
{
    public function __construct(private readonly Obligations $obligations) {}

    public function key(): string
    {
        return 'compliance';
    }

    public function permission(): string
    {
        return 'compliance.obligations.view';
    }

    public function items(CarbonImmutable $from, CarbonImmutable $to, Request $request, ?EffectivePermissions $permissions): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }

        $tones = ['compliant' => 'success', 'at_risk' => 'warning', 'non_compliant' => 'danger', 'overdue' => 'danger'];

        return array_map(fn (array $i): array => [
            'id' => $i['kind'].':'.$i['subject_id'].':'.$i['date'], 'title' => $i['title'], 'subtitle' => (string) trans('compliance.calendar.'.$i['kind']),
            'starts_on' => $i['date'], 'ends_on' => $i['date'],
            'link' => $i['kind'] === 'notice_due' ? '/cumplimiento/casilla?aviso='.$i['subject_id'] : '/cumplimiento?obligacion='.$i['subject_id'],
            'tone' => $tones[$i['status']] ?? null,
        ], $this->obligations->calendar((string) $user->getAuthIdentifier(), $from->toDateString(), $to->toDateString()));
    }
}
