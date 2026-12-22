<?php

namespace App\Modules\Privacy\Application;

use App\Shared\Notifications\Notifier;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRI-2 · PRI-4 · Avisos de plazo: solicitudes de derechos que vencen dentro de los días del parámetro
 * privacidad.aviso_vencimiento_dias y incidentes cuyo plazo de notificación vence dentro de las horas de
 * privacidad.incidente_aviso_horas. Cada solicitud o incidente se avisa una sola vez (due_alerted_at).
 */
final class Alerts
{
    public function __construct(
        private readonly PrivacyAccess $access,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
        private readonly Deadlines $deadlines,
    ) {}

    /** @return array{requests: int, incidents: int} */
    public function sweep(): array
    {
        $today = LocalDate::string();
        $sent = ['requests' => 0, 'incidents' => 0];
        $days = max(0, (int) $this->parameters->value('privacidad.aviso_vencimiento_dias'));
        $requests = DB::table('data_subject_requests')->whereIn('status', ['received', 'verifying_identity', 'in_progress'])->whereNull('due_alerted_at')->get();
        foreach ($requests as $r) {
            $left = $this->deadlines->businessDaysLeft($r->legal_entity_id, $today, substr((string) $r->due_on, 0, 10));
            if ($left > $days) {
                continue;
            }
            $users = $r->assignee_user_id !== null ? [(string) $r->assignee_user_id] : $this->access->usersWith('privacy.subject_requests.resolve');
            $this->notifier->notify('privacy.request_due', $users, ['kind' => (string) trans('privacy.kinds.'.$r->kind), 'due_on' => substr((string) $r->due_on, 0, 10),
                'days' => max(0, $left)], 'SubjectRequest', (string) $r->id);
            DB::table('data_subject_requests')->where('id', $r->id)->update(['due_alerted_at' => now()]);
            $sent['requests']++;
        }
        $hours = max(0, (int) $this->parameters->value('privacidad.incidente_aviso_horas'));
        $limit = CarbonImmutable::now()->addHours($hours);
        $incidents = DB::table('privacy_incidents')->whereNull('authority_notified_at')->where('status', '<>', 'closed')->whereNull('due_alerted_at')
            ->where('notification_due_at', '<=', $limit)->get();
        foreach ($incidents as $i) {
            $users = $i->owner_user_id !== null ? [(string) $i->owner_user_id] : $this->access->usersWith('privacy.incidents.mark_notified');
            $this->notifier->notify('privacy.incident_due', $users, ['incident' => (string) $i->title,
                'due_at' => CarbonImmutable::parse((string) $i->notification_due_at)->toIso8601String()], 'PrivacyIncident', (string) $i->id);
            DB::table('privacy_incidents')->where('id', $i->id)->update(['due_alerted_at' => now()]);
            $sent['incidents']++;
        }

        return $sent;
    }
}
