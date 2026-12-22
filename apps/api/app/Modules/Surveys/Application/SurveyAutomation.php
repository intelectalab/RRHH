<?php

namespace App\Modules\Surveys\Application;

use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ENC-3 · ENC-8 · Tareas automáticas de encuestas (comando diario y suscriptor de eventos). Todo es idempotente:
 * una persona se invita una sola vez por encuesta y cada paso deja la encuesta en un estado que no se repite.
 *
 *  - Programadas: se abren solas al llegar opens_at; abiertas con closes_at vencido: se cierran.
 *  - Recordatorios a quienes no respondieron, cada N días y con un máximo por invitado.
 *  - Hito de ingreso: una encuesta automática de onboarding invita a cada nuevo ingreso al cumplir el día configurado
 *    (trigger_day_offset) desde su fecha de ingreso, si lo cumple después de abierta la encuesta.
 *  - Salida: la encuesta automática de salida invita a la persona cuando el proceso de salida la pide
 *    (offboarding.exit_survey_requested, OFF-3).
 *  - Pulsos recurrentes: al cumplirse el periodo desde el lanzamiento de una medición recurrente ya cerrada, se crea
 *    su versión siguiente y se lanza con la misma duración.
 *  - RN-ENC-10: planes de acción vencidos sin avance.
 */
final class SurveyAutomation
{
    public function __construct(
        private readonly Surveys $surveys,
        private readonly ActionPlans $plans,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, int>
     */
    public function sweep(): array
    {
        $now = now();
        $out = ['opened' => 0, 'closed' => 0, 'reminded' => 0, 'invited' => 0, 'pulses' => 0, 'overdue_plans' => 0];
        foreach (DB::table('surveys')->whereNull('deleted_at')->where('status', 'scheduled')->where('opens_at', '<=', $now)->pluck('id') as $id) {
            $this->surveys->launch((string) $id, null);
            $out['opened']++;
        }
        foreach (DB::table('surveys')->whereNull('deleted_at')->where('status', 'open')->whereNotNull('closes_at')->where('closes_at', '<=', $now)->pluck('id') as $id) {
            $this->surveys->close((string) $id, null);
            $out['closed']++;
        }
        foreach (DB::table('surveys')->whereNull('deleted_at')->where('status', 'open')->get() as $s) {
            $out['reminded'] += $this->surveys->sendReminders($s, false);
        }
        $out['invited'] = $this->hireMilestones();
        $out['pulses'] = $this->recurringPulses();
        $out['overdue_plans'] = $this->plans->alertOverdue();

        return $out;
    }

    /**
     * ENC-8 · Invita a los nuevos ingresos que cumplen hoy (o cumplieron desde la apertura) el hito configurado.
     */
    public function hireMilestones(): int
    {
        $invited = 0;
        $today = CarbonImmutable::parse(LocalDate::string());
        foreach (DB::table('surveys')->whereNull('deleted_at')->where('status', 'open')->where('delivery', 'automatic')->where('trigger', 'hire_milestone')->get() as $s) {
            $offset = (int) $s->trigger_day_offset;
            $launched = CarbonImmutable::parse((string) ($s->launched_at ?? $s->opens_at ?? now()))->startOfDay();
            $from = $launched->subDays($offset)->toDateString();
            $to = $today->subDays($offset)->toDateString();
            $q = DB::table('employments')->where('status', 'active')->whereNull('deleted_at')->where('hire_date', '>=', $from)->where('hire_date', '<=', $to)
                ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('survey_participations as p')->whereColumn('p.employment_id', 'employments.id')->where('p.survey_id', $s->id));
            if ($s->legal_entity_id !== null) {
                $q->where('legal_entity_id', $s->legal_entity_id);
            }
            foreach ($q->pluck('id') as $employment) {
                $invited += $this->inviteOne($s, (string) $employment, 'hire_milestone') ? 1 : 0;
            }
        }

        return $invited;
    }

    /**
     * ENC-8 · Encuesta de salida: invita a la persona a la encuesta automática de salida abierta (la más reciente).
     */
    public function exitSurvey(string $employmentId): bool
    {
        $legal = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
        $s = DB::table('surveys')->whereNull('deleted_at')->where('status', 'open')->where('delivery', 'automatic')->where('trigger', 'exit')
            ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legal))->orderByDesc('launched_at')->first();

        return $s !== null && $this->inviteOne($s, $employmentId, 'exit');
    }

    private function inviteOne(\stdClass $s, string $employmentId, string $reason): bool
    {
        return DB::transaction(function () use ($s, $employmentId, $reason): bool {
            if (! $this->surveys->invite($s, $employmentId)) {
                return false;
            }
            $this->outbox->record(DomainEventTypes::SURVEY_INVITATION_SENT, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'employment_id' => $employmentId, 'reason' => $reason]);
            $this->surveys->notifyInvited((string) $s->id, 'surveys.invited', [$employmentId]);

            return true;
        });
    }

    /**
     * Pulsos: nueva medición de una encuesta recurrente cuando se cumple su periodo.
     */
    private function recurringPulses(): int
    {
        $created = 0;
        $now = CarbonImmutable::now();
        foreach (DB::table('surveys as s')->whereNull('s.deleted_at')->where('s.recurrence', '<>', 'none')->whereIn('s.status', ['closed', 'results_published'])
            ->whereNotNull('s.launched_at')
            ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('surveys as n')->whereColumn('n.previous_version_id', 's.id'))->get(['s.*']) as $s) {
            $launched = CarbonImmutable::parse((string) $s->launched_at);
            $due = match ($s->recurrence) {
                'weekly' => $launched->addWeek(),
                'monthly' => $launched->addMonthNoOverflow(),
                default => $launched->addMonthsNoOverflow(3),
            };
            if ($due->greaterThan($now)) {
                continue;
            }
            $duration = $s->closes_at !== null ? $launched->diffInSeconds(CarbonImmutable::parse((string) $s->closes_at)) : 7 * 86400;
            $next = $this->surveys->newVersion((string) $s->id, $s->created_by_user_id === null ? null : (string) $s->created_by_user_id);
            DB::table('surveys')->where('id', $next['id'])->update(['opens_at' => $now->toDateTimeString(), 'closes_at' => $now->addSeconds((int) $duration)->toDateTimeString()]);
            $this->surveys->launch((string) $next['id'], null);
            $created++;
        }

        return $created;
    }
}
