<?php

namespace App\Modules\Grievances\Application;

use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Setup\CountryPackData;
use App\Shared\Time\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * DEN-6 · RN-DEN-06 · RN-DEN-07 · RN-DEN-16 · Plazos del procedimiento de hostigamiento sexual en compliance_deadlines.
 * Cada plazo guarda el parámetro legal y el valor con que se calculó, para que un cambio posterior del parámetro no
 * altere plazos ya iniciados. Se computan por día (la denuncia no guarda hora): los hábiles descuentan el descanso
 * semanal de la empresa y los feriados; los de calendario cuentan todos los días.
 */
final class LegalDeadlines
{
    /** Código del plazo => [parámetro legal, tipo de día]. */
    public const DEADLINES = [
        'care' => ['host_atencion_dias_habiles', 'business'],
        'protection_measures' => ['host_medidas_proteccion_dias_habiles', 'business'],
        'referral' => ['host_traslado_comite_dias_habiles', 'business'],
        'authority_complaint' => ['host_comunicacion_mtpe_queja_dias_habiles', 'business'],
        'committee_report' => ['host_informe_comite_dias_calendario', 'calendar'],
        'decision' => ['host_decision_dias_calendario', 'calendar'],
        'authority_decision' => ['host_comunicacion_mtpe_decision_dias_habiles', 'business'],
    ];

    public const SUBJECT = 'complaint';

    public function __construct(private readonly LegalParameters $legal, private readonly WorkingDays $days) {}

    /**
     * Abre el plazo desde la fecha indicada. Sin el parámetro vigente no se inventa el plazo: 422.
     */
    public function open(string $complaintId, string $legalEntityId, string $code, string $from, ?string $responsibleUserId = null): string
    {
        [$parameter, $kind] = self::DEADLINES[$code];
        $value = $this->legal->at($this->country($legalEntityId), $parameter, $from);
        if ($value === null || ! is_numeric($value['value'])) {
            throw Errors::invalid('legal_parameter', 'grievances.deadlines.parameter_missing', 'parameter_missing', 'legal_parameter_missing');
        }
        $n = (int) $value['value'];
        $due = $this->addDays($legalEntityId, $from, $n, $kind);
        $existing = DB::table('compliance_deadlines')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->where('deadline_code', $code)->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        return (string) DB::table('compliance_deadlines')->insertGetId([
            'tenant_id' => DB::table('complaints')->where('id', $complaintId)->value('tenant_id'),
            'legal_entity_id' => $legalEntityId, 'subject_type' => self::SUBJECT, 'subject_id' => $complaintId, 'deadline_code' => $code,
            'parameter_code' => $parameter, 'parameter_value' => $n, 'day_kind' => $kind,
            'starts_at' => $from.' 00:00:00+00', 'due_at' => $due.' 00:00:00+00', 'responsible_user_id' => $responsibleUserId, 'status' => 'running',
        ]);
    }

    /**
     * Da por cumplido el plazo en la fecha del acto: «cumplido» o «cumplido tarde» (RN-DEN-16).
     *
     * @return array{status: string, days_late: int}|null
     */
    public function meet(string $complaintId, string $code, string $on): ?array
    {
        $row = DB::table('compliance_deadlines')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->where('deadline_code', $code)
            ->whereIn('status', ['running', 'overdue'])->first();
        if ($row === null) {
            return null;
        }
        $due = substr((string) $row->due_at, 0, 10);
        $late = $on > $due ? (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($on)) : 0;
        $status = $late > 0 ? 'met_late' : 'met';
        DB::table('compliance_deadlines')->where('id', $row->id)->update(['met_at' => $on.' 00:00:00+00', 'status' => $status]);

        return ['status' => $status, 'days_late' => $late];
    }

    public function cancelOpen(string $complaintId): void
    {
        DB::table('compliance_deadlines')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->where('status', 'running')->update(['status' => 'cancelled']);
    }

    /**
     * Plazos del caso con lo que falta: días hábiles o de calendario según el plazo.
     *
     * @return list<array<string, mixed>>
     */
    public function forComplaint(string $complaintId, string $today): array
    {
        $order = array_keys(self::DEADLINES);

        return array_values(DB::table('compliance_deadlines')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->get()
            ->sortBy(fn ($r) => array_search($r->deadline_code, $order, true))
            ->map(function ($r) use ($today): array {
                $due = substr((string) $r->due_at, 0, 10);
                $remaining = null;
                $late = 0;
                if (in_array($r->status, ['running', 'overdue'], true)) {
                    if ($today <= $due) {
                        $remaining = $r->day_kind === 'business'
                            ? max(0, $this->countBusiness((string) $r->legal_entity_id, $today, $due) - 1)
                            : (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($due));
                    } else {
                        $late = (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($today));
                    }
                } elseif ($r->met_at !== null && substr((string) $r->met_at, 0, 10) > $due) {
                    $late = (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse(substr((string) $r->met_at, 0, 10)));
                }

                return ['code' => (string) $r->deadline_code, 'parameter_code' => (string) $r->parameter_code, 'parameter_value' => (int) $r->parameter_value,
                    'day_kind' => (string) $r->day_kind, 'starts_on' => substr((string) $r->starts_at, 0, 10), 'due_on' => $due,
                    'met_on' => $r->met_at === null ? null : substr((string) $r->met_at, 0, 10), 'status' => (string) $r->status,
                    'days_remaining' => $remaining, 'days_late' => $late];
            })->all());
    }

    /** Suma días hábiles (sin descanso semanal ni feriados) o de calendario a una fecha. */
    public function addDays(string $legalEntityId, string $from, int $n, string $kind): string
    {
        $d = CarbonImmutable::parse($from);
        if ($kind !== 'business') {
            return $d->addDays($n)->toDateString();
        }
        $rest = $this->days->restDays($legalEntityId);
        $holidays = $this->days->holidays(null, $from, $d->addDays($n * 3 + 30)->toDateString());
        $added = 0;
        while ($added < $n) {
            $d = $d->addDay();
            if (! in_array(WorkingDays::weekday($d), $rest, true) && ! in_array($d->toDateString(), $holidays, true)) {
                $added++;
            }
        }

        return $d->toDateString();
    }

    private function countBusiness(string $legalEntityId, string $from, string $to): int
    {
        return $this->days->count($legalEntityId, null, $from, $to)['working_days'];
    }

    private function country(string $legalEntityId): string
    {
        return (string) (DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code') ?? CountryPackData::tenantCountry());
    }
}
