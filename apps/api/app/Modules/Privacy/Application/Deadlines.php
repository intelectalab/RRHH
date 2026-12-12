<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRI-2 · PRI-4 · Plazos de privacidad, siempre desde parámetros (regla 4):
 *  - solicitudes de derechos: plazo legal del tipo de derecho (arco_plazo_*) si está confirmado; si no, el plazo
 *    interno de la organización, en días hábiles de la empresa (días de descanso y feriados);
 *  - incidentes: horas para notificar a la autoridad (privacidad_notificacion_incidente_horas).
 */
final class Deadlines
{
    private const LEGAL_CODES = [
        'information' => 'arco_plazo_informacion_dias_habiles',
        'access' => 'arco_plazo_acceso_dias_habiles',
    ];

    private const LEGAL_OTHERS = 'arco_plazo_otros_dias_habiles';

    public function __construct(
        private readonly LegalParameters $legal,
        private readonly ParameterResolver $parameters,
        private readonly WorkingDays $days,
    ) {}

    /** @return array{due_on: string, basis: string, days: int} */
    public function forRequest(string $kind, string $receivedOn, ?string $legalEntityId): array
    {
        $p = $this->legal->at($this->country($legalEntityId), self::LEGAL_CODES[$kind] ?? self::LEGAL_OTHERS, $receivedOn);
        if ($p !== null && ! $p['pending_validation'] && is_numeric($p['value']) && (int) $p['value'] > 0) {
            [$days, $basis] = [(int) $p['value'], 'legal'];
        } else {
            [$days, $basis] = [max(1, (int) $this->parameters->value('privacidad.plazo_interno_dias_habiles', $legalEntityId)), 'internal'];
        }

        return ['due_on' => $this->addBusinessDays($legalEntityId, $receivedOn, $days), 'basis' => $basis, 'days' => $days];
    }

    public function incidentDue(CarbonImmutable $detectedAt, ?string $legalEntityId): CarbonImmutable
    {
        $p = $this->legal->at($this->country($legalEntityId), 'privacidad_notificacion_incidente_horas', $detectedAt);
        if ($p === null || ! is_numeric($p['value'])) {
            throw Access::invalid('detected_at', (string) trans('privacy.errors.incident_parameter'), 'legal_parameter_missing');
        }

        return $detectedAt->addHours((int) $p['value']);
    }

    /** Días hábiles entre hoy (excluido) y el vencimiento (incluido); negativo si ya pasó. */
    public function businessDaysLeft(?string $legalEntityId, string $today, string $due): int
    {
        if ($due < $today) {
            return -1 * $this->count($legalEntityId, CarbonImmutable::parse($due)->addDay()->toDateString(), $today);
        }
        if ($due === $today) {
            return 0;
        }

        return $this->count($legalEntityId, CarbonImmutable::parse($today)->addDay()->toDateString(), $due);
    }

    public function addBusinessDays(?string $legalEntityId, string $from, int $days): string
    {
        $d = CarbonImmutable::parse($from);
        for ($added = 0, $i = 0; $added < $days && $i < 400; $i++) {
            $d = $d->addDay();
            if ($this->count($legalEntityId, $d->toDateString(), $d->toDateString()) === 1) {
                $added++;
            }
        }

        return $d->toDateString();
    }

    private function count(?string $legalEntityId, string $from, string $to): int
    {
        $entity = $legalEntityId ?? $this->defaultEntity();
        if ($entity === null) {
            $n = 0;
            for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
                $n += $d->isWeekend() ? 0 : 1;
            }

            return $n;
        }

        return $this->days->count($entity, null, $from, $to)['working_days'];
    }

    private function defaultEntity(): ?string
    {
        $id = DB::table('legal_entities')->whereNull('deleted_at')->orderBy('created_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    private function country(?string $legalEntityId): string
    {
        $c = DB::table('legal_entities')->where('id', $legalEntityId ?? $this->defaultEntity())->value('country_code');

        return $c === null ? 'PE' : (string) $c;
    }
}
