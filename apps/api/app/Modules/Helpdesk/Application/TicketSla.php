<?php

namespace App\Modules\Helpdesk\Application;

use App\Modules\Helpdesk\Domain\TicketStateMachine;
use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicy;
use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicyTarget;
use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Modules\Helpdesk\Infrastructure\Models\TicketCategory;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * HSD-3 · Reloj del SLA de una solicitud a RRHH.
 *
 * - RN-HSD-01: los plazos de primera respuesta y de resolución salen de la política de SLA de su tipo y de su
 *   prioridad (o de los plazos generales de la política; sin política, de los parámetros mesa_ayuda.sla_*), y se
 *   cuentan en horario hábil de la empresa (BusinessClock) salvo que la política diga «horario corrido».
 * - RN-HSD-02: en «esperando información» el reloj se detiene; al responder el solicitante, los plazos pendientes
 *   se corren lo que duró la pausa (en minutos hábiles) y la pausa se acumula.
 * - Cambiar el tipo o la prioridad recalcula los plazos desde la creación, descontando las pausas.
 */
final class TicketSla
{
    public function __construct(
        private readonly BusinessClock $clock,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * Plazos en horas para un tipo y una prioridad.
     *
     * @return array{policy_id: ?string, first_response_hours: int, resolution_hours: int, business_hours_only: bool, warn_before_pct: int}
     */
    public function targetsFor(TicketCategory $category, string $priority): array
    {
        $policy = $category->sla_policy_id === null ? null : SlaPolicy::query()->withTrashed()->find($category->sla_policy_id);
        $warn = (int) ($this->parameters->value('mesa_ayuda.aviso_sla_pct') ?? 80);
        if ($policy instanceof SlaPolicy && $policy->status === 'active') {
            $target = SlaPolicyTarget::query()->where('sla_policy_id', $policy->id)->where('priority', $priority)->first();

            return [
                'policy_id' => $policy->id,
                'first_response_hours' => $target instanceof SlaPolicyTarget ? $target->first_response_hours : (int) ($policy->first_response_hours ?? 0),
                'resolution_hours' => $target instanceof SlaPolicyTarget ? $target->resolution_hours : (int) ($policy->resolution_hours ?? 0),
                'business_hours_only' => $policy->business_hours_only,
                'warn_before_pct' => $policy->warn_before_pct > 0 ? $policy->warn_before_pct : $warn,
            ];
        }

        return [
            'policy_id' => null,
            'first_response_hours' => (int) ($this->parameters->value('mesa_ayuda.sla_respuesta_horas') ?? 0),
            'resolution_hours' => (int) ($this->parameters->value('mesa_ayuda.sla_resolucion_horas') ?? 0),
            'business_hours_only' => true, 'warn_before_pct' => $warn,
        ];
    }

    /** Fija los plazos de la solicitud desde su creación (sin guardar). */
    public function schedule(Ticket $t, TicketCategory $category): void
    {
        $targets = $this->targetsFor($category, $t->priority);
        $entity = $this->legalEntity($t);
        $start = CarbonImmutable::instance($t->created_at ?? now());
        $paused = $t->sla_paused_minutes;
        $t->sla_policy_id = $targets['policy_id'];
        $t->first_response_due_at = $targets['first_response_hours'] > 0
            ? Carbon::instance($this->clock->addMinutes($start, $targets['first_response_hours'] * 60 + $paused, $entity, $targets['business_hours_only'])) : null;
        $t->resolution_due_at = $targets['resolution_hours'] > 0
            ? Carbon::instance($this->clock->addMinutes($start, $targets['resolution_hours'] * 60 + $paused, $entity, $targets['business_hours_only'])) : null;
        $t->sla_warned_at = null;
    }

    /** RN-HSD-02 · Detiene el reloj (al pedir información). */
    public function pause(Ticket $t): void
    {
        $t->sla_paused_at ??= now();
    }

    /** RN-HSD-02 · Reanuda el reloj: los plazos pendientes se corren lo que duró la pausa. */
    public function resume(Ticket $t): void
    {
        if ($t->sla_paused_at === null) {
            return;
        }
        $category = TicketCategory::query()->withTrashed()->find($t->ticket_category_id);
        $business = $category instanceof TicketCategory ? $this->targetsFor($category, $t->priority)['business_hours_only'] : true;
        $entity = $this->legalEntity($t);
        $minutes = $this->clock->minutesBetween($t->sla_paused_at, now(), $entity, $business);
        if ($minutes > 0) {
            if ($t->first_responded_at === null && $t->first_response_due_at !== null) {
                $t->first_response_due_at = Carbon::instance($this->clock->addMinutes($t->first_response_due_at, $minutes, $entity, $business));
            }
            if ($t->resolution_due_at !== null) {
                $t->resolution_due_at = Carbon::instance($this->clock->addMinutes($t->resolution_due_at, $minutes, $entity, $business));
            }
        }
        $t->sla_paused_minutes += $minutes;
        $t->sla_paused_at = null;
    }

    /**
     * Estado del SLA para mostrar: paused, met, breached, at_risk, on_track o none.
     */
    public function state(Ticket $t): string
    {
        if ($t->first_response_due_at === null && $t->resolution_due_at === null) {
            return 'none';
        }
        if ($t->resolution_breached || $t->first_response_breached) {
            return 'breached';
        }
        if ($t->sla_paused_at !== null) {
            return 'paused';
        }
        if (in_array($t->status, [TicketStateMachine::RESOLVED, TicketStateMachine::CLOSED], true)) {
            return 'met';
        }
        $due = $this->nextDue($t);
        if ($due === null) {
            return 'on_track';
        }
        if ($due->isPast()) {
            return 'breached';
        }

        return $t->sla_warned_at !== null || $this->atRisk($t) ? 'at_risk' : 'on_track';
    }

    /** Próximo plazo vigente: la primera respuesta mientras no haya, si no la resolución. */
    public function nextDue(Ticket $t): ?CarbonImmutable
    {
        $due = $t->first_responded_at === null && $t->first_response_due_at !== null ? $t->first_response_due_at : $t->resolution_due_at;

        return $due === null ? null : CarbonImmutable::instance($due);
    }

    /** RN-HSD-04 · ¿Se consumió el porcentaje de aviso del plazo vigente? (en tiempo corrido entre la creación y el plazo). */
    public function atRisk(Ticket $t): bool
    {
        $due = $this->nextDue($t);
        if ($due === null || $t->created_at === null) {
            return false;
        }
        $category = TicketCategory::query()->withTrashed()->find($t->ticket_category_id);
        $pct = $category instanceof TicketCategory ? $this->targetsFor($category, $t->priority)['warn_before_pct'] : 80;
        $start = CarbonImmutable::instance($t->created_at);
        $total = max(1, (int) $start->diffInMinutes($due));
        $elapsed = (int) $start->diffInMinutes(now(), false) - $t->sla_paused_minutes;

        return $elapsed * 100 >= $total * $pct;
    }

    public function legalEntity(Ticket $t): ?string
    {
        if ($t->employment_id === null) {
            return null;
        }
        $id = DB::table('employments')->where('id', $t->employment_id)->value('legal_entity_id');

        return is_string($id) ? $id : null;
    }
}
