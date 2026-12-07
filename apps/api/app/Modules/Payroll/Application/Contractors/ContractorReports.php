<?php

namespace App\Modules\Payroll\Application\Contractors;

use App\Modules\Payroll\Application\Declarations\DeclarationSources;
use App\Modules\Payroll\Domain\Declarations\FileSerializer;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LOC-4 · Declaración y reportes de locadores.
 *
 * - Cuarta categoría del mes: los recibos pagados en el mes (fecha de pago) con su retención, y los archivos de la
 *   PLAME para prestadores (.ps4 y .4ta) escritos con las estructuras del paquete de país (DEC-2, sin verificar: salen
 *   como borrador). El reporte comprueba que el archivo cuadra con los recibos pagados (cantidad y montos).
 * - Indicios de relación laboral (RN-LOC-05): exclusividad, horario fijo, continuidad y pagos mensuales seguidos, con
 *   reglas que configura cada organización (parámetros locadores.*). El reporte alerta con explicación; la decisión
 *   es humana.
 */
final class ContractorReports
{
    /** Estructuras de la PLAME para prestadores en el paquete de país (statutory_file_layouts). */
    public const PLAME_STRUCTURES = ['24', '25'];

    public function __construct(
        private readonly DeclarationSources $sources,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function fourthCategory(string $legalEntityId, string $period): array
    {
        [$from, $to] = $this->range($period);
        $rows = $this->paid($legalEntityId, $from, $to);
        $gross = BigDecimal::zero();
        $withheld = BigDecimal::zero();
        $net = BigDecimal::zero();
        $currency = (string) (DB::table('legal_entities')->where('id', $legalEntityId)->value('currency') ?? 'PEN');
        $lines = [];
        foreach ($rows as $r) {
            $gross = $gross->plus(BigDecimal::of((string) $r->gross_amount));
            $withheld = $withheld->plus(BigDecimal::of((string) $r->withholding_amount));
            $net = $net->plus(BigDecimal::of((string) $r->net_amount));
            $cur = trim((string) $r->currency);
            $lines[] = [
                'contractor_invoice_id' => (string) $r->id, 'contractor_id' => (string) $r->contractor_id, 'contractor_name' => (string) $r->business_name,
                'tax_id' => FieldCipher::decrypt((string) $r->tax_id_enc),
                'number' => $r->invoice_series === null ? (string) $r->invoice_number : $r->invoice_series.'-'.$r->invoice_number,
                'issued_on' => substr((string) $r->issued_on, 0, 10), 'paid_on' => substr((string) $r->paid_on, 0, 10), 'is_tax_resident' => (bool) $r->is_tax_resident,
                'gross' => ['amount' => (string) BigDecimal::of((string) $r->gross_amount)->toScale(2), 'currency' => $cur],
                'withholding' => ['amount' => (string) BigDecimal::of((string) $r->withholding_amount)->toScale(2), 'currency' => $cur],
                'net' => ['amount' => (string) BigDecimal::of((string) $r->net_amount)->toScale(2), 'currency' => $cur],
                'withheld' => BigDecimal::of((string) $r->withholding_amount)->isPositive(),
            ];
        }
        $files = $this->files($legalEntityId, $from, $to);
        $fileGross = $files['totals']['gross'];
        $matches = $files['totals']['count'] === count($lines) && BigDecimal::of($fileGross)->isEqualTo($gross);

        return [
            'legal_entity_id' => $legalEntityId, 'period' => $period, 'from' => $from, 'to' => $to,
            'lines' => $lines,
            'totals' => ['count' => count($lines), 'contractors' => count(array_unique(array_column($lines, 'contractor_id'))),
                'gross' => ['amount' => (string) $gross->toScale(2), 'currency' => $currency],
                'withholding' => ['amount' => (string) $withheld->toScale(2), 'currency' => $currency],
                'net' => ['amount' => (string) $net->toScale(2), 'currency' => $currency]],
            'file' => ['files' => array_map(fn (array $f): array => array_diff_key($f, ['content' => true]), $files['files']),
                'errors' => $files['errors'], 'draft_only' => $files['draft_only'],
                'totals' => ['count' => $files['totals']['count'], 'gross' => ['amount' => $fileGross, 'currency' => $currency]],
                'matches_paid' => $matches],
        ];
    }

    /**
     * Filas de las estructuras de la PLAME para prestadores (las usa también el generador de la declaración, DEC-2).
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public function plameRows(string $legalEntityId, string $from, string $to): array
    {
        $out = [24 => [], 25 => []];
        $seen = [];
        foreach ($this->paid($legalEntityId, $from, $to) as $r) {
            $base = [
                '_ref' => (string) $r->contractor_id,
                'document.type_code' => $this->sources->code('documento_tabla3', 'ruc'),
                'document.number' => FieldCipher::decrypt((string) $r->tax_id_enc),
            ];
            if (! isset($seen[$r->contractor_id])) {
                $seen[$r->contractor_id] = true;
                $out[24][] = $base + [
                    'person.paternal_surname' => $r->paternal_surname ?? $r->business_name, 'person.maternal_surname' => $r->maternal_surname,
                    'person.first_names' => $r->first_names ?? $r->business_name,
                    'contractor.is_tax_resident' => $this->sources->code('domiciliado', (bool) $r->is_tax_resident ? '1' : '0'),
                    'contractor.tax_treaty_code' => null,
                ];
            }
            $out[25][] = $base + [
                '_ref' => (string) $r->id,
                'invoice.kind_code' => $this->sources->code('comprobante_cuarta', 'receipt'),
                'invoice.series' => $r->invoice_series, 'invoice.number' => (string) $r->invoice_number,
                'invoice.gross' => (string) BigDecimal::of((string) $r->gross_amount)->toScale(2),
                'invoice.issued_on' => substr((string) $r->issued_on, 0, 10), 'invoice.paid_on' => substr((string) $r->paid_on, 0, 10),
                'invoice.withheld' => BigDecimal::of((string) $r->withholding_amount)->isPositive() ? '1' : '0',
            ];
        }

        return $out;
    }

    /**
     * @return array{files: list<array<string, mixed>>, errors: list<array<string, mixed>>, draft_only: bool, totals: array{count: int, gross: string}}
     */
    private function files(string $legalEntityId, string $from, string $to): array
    {
        $rows = $this->plameRows($legalEntityId, $from, $to);
        $ruc = (string) (DB::table('legal_entities')->where('id', $legalEntityId)->value('tax_id') ?? '');
        $out = ['files' => [], 'errors' => [], 'draft_only' => false, 'totals' => ['count' => 0, 'gross' => (string) BigDecimal::zero()->toScale(2)]];
        $gross = BigDecimal::zero();
        foreach ($rows[25] as $r) {
            $gross = $gross->plus(BigDecimal::of((string) $r['invoice.gross']));
        }
        $out['totals'] = ['count' => count($rows[25]), 'gross' => (string) $gross->toScale(2)];
        $layouts = DB::table('statutory_file_layouts')->where('country_code', 'PE')->where('filing_kind', 'plame')->whereIn('structure_code', self::PLAME_STRUCTURES)
            ->where('valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $to))->orderBy('structure_code')->orderByDesc('valid_from')->get();
        $done = [];
        foreach ($layouts as $layout) {
            $code = (string) $layout->structure_code;
            if (isset($done[$code]) || ($rows[(int) $code] ?? []) === []) {
                continue;
            }
            $done[$code] = true;
            /** @var list<array<string, mixed>> $fields */
            $fields = json_decode((string) $layout->fields, true);
            $written = FileSerializer::serialize(['field_separator' => $layout->field_separator === null ? null : (string) $layout->field_separator,
                'trailing_separator' => (bool) $layout->trailing_separator, 'line_ending' => (string) $layout->line_ending, 'encoding' => (string) $layout->encoding,
                'fields' => $fields], $rows[(int) $code]);
            foreach ($written['errors'] as $e) {
                $out['errors'][] = ['ref' => $e['ref'], 'structure' => $code, 'field' => $e['field'], 'rule' => $e['rule'], 'row' => $e['row']];
            }
            if (! (bool) $layout->verified) {
                $out['draft_only'] = true;
            }
            $out['files'][] = ['file_kind' => (string) ($layout->file_extension ?? $code), 'structure_code' => $code, 'layout_version' => (string) $layout->layout_version,
                'file_name' => FileSerializer::fileName((string) $layout->file_name_pattern, $ruc, str_replace('-', '', substr($from, 0, 7)), (string) ($layout->file_extension ?? 'txt')),
                'record_count' => $written['lines'], 'sha256' => hash('sha256', $written['content']), 'content' => $written['content']];
        }

        return $out;
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function paid(string $legalEntityId, string $from, string $to): Collection
    {
        return DB::table('contractor_invoices AS i')->join('contractors AS c', 'c.id', '=', 'i.contractor_id')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')
            ->where('c.legal_entity_id', $legalEntityId)->where('i.status', 'paid')->whereBetween('i.paid_on', [$from, $to])
            ->orderBy('c.business_name')->orderBy('i.paid_on')->orderBy('i.invoice_number')
            ->get(['i.*', 'c.business_name', 'c.tax_id_enc', 'c.is_tax_resident', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
    }

    /**
     * RN-LOC-05 · Indicios de relación laboral por prestador activo, con las reglas de la organización o la empresa.
     *
     * @param  array<int, string>|null  $legalEntityIds  alcance del usuario (null = toda la organización)
     * @return list<array<string, mixed>>
     */
    public function laborIndicators(?array $legalEntityIds, ?string $legalEntityId, string $asOf): array
    {
        $q = DB::table('contractors AS c')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')->where('c.status', 'active')->whereNull('c.deleted_at');
        if ($legalEntityId !== null) {
            $q->where('c.legal_entity_id', $legalEntityId);
        }
        if ($legalEntityIds !== null) {
            $q->whereIn('c.legal_entity_id', $legalEntityIds);
        }
        $out = [];
        foreach ($q->orderBy('c.business_name')->get(['c.id', 'c.legal_entity_id', 'c.business_name', 'p.first_names', 'p.paternal_surname']) as $c) {
            $entity = (string) $c->legal_entity_id;
            $rules = [
                'continuity_months' => (int) ($this->parameters->value('locadores.indicio_continuidad_meses', $entity, $asOf) ?? 0),
                'exclusivity' => (bool) ($this->parameters->value('locadores.indicio_exclusividad', $entity, $asOf) ?? false),
                'fixed_schedule' => (bool) ($this->parameters->value('locadores.indicio_horario_fijo', $entity, $asOf) ?? false),
                'consecutive_payments' => (int) ($this->parameters->value('locadores.indicio_pagos_mensuales_seguidos', $entity, $asOf) ?? 0),
                'threshold' => max(1, (int) ($this->parameters->value('locadores.indicios_para_alertar', $entity, $asOf) ?? 1)),
            ];
            $engagements = DB::table('contractor_engagements')->where('contractor_id', $c->id)->whereIn('status', ['active', 'ended'])->whereNull('deleted_at')
                ->orderBy('starts_on')->get(['id', 'starts_on', 'ends_on', 'status', 'is_exclusive', 'has_fixed_schedule', 'renewal_of_engagement_id']);
            $current = $engagements->filter(fn ($e) => (string) $e->status === 'active' && substr((string) $e->starts_on, 0, 10) <= $asOf
                && ($e->ends_on === null || substr((string) $e->ends_on, 0, 10) >= $asOf));
            $indicators = [];
            if ($rules['exclusivity']) {
                $met = $current->contains(fn ($e) => (bool) $e->is_exclusive);
                $indicators[] = ['code' => 'exclusivity', 'met' => $met, 'explanation' => (string) trans('contractors.indicators.exclusivity_'.($met ? 'met' : 'not_met'))];
            }
            if ($rules['fixed_schedule']) {
                $met = $current->contains(fn ($e) => (bool) $e->has_fixed_schedule);
                $indicators[] = ['code' => 'fixed_schedule', 'met' => $met, 'explanation' => (string) trans('contractors.indicators.fixed_schedule_'.($met ? 'met' : 'not_met'))];
            }
            if ($rules['continuity_months'] > 0) {
                $months = $this->continuousMonths($engagements, $asOf);
                $met = $months >= $rules['continuity_months'];
                $indicators[] = ['code' => 'continuity', 'met' => $met, 'value' => $months,
                    'explanation' => (string) trans('contractors.indicators.continuity', ['months' => $months, 'threshold' => $rules['continuity_months']])];
            }
            if ($rules['consecutive_payments'] > 0) {
                $streak = $this->paymentStreak((string) $c->id, $asOf);
                $met = $streak >= $rules['consecutive_payments'];
                $indicators[] = ['code' => 'consecutive_payments', 'met' => $met, 'value' => $streak,
                    'explanation' => (string) trans('contractors.indicators.consecutive_payments', ['months' => $streak, 'threshold' => $rules['consecutive_payments']])];
            }
            $count = count(array_filter($indicators, fn (array $i): bool => $i['met']));
            $alert = $count >= $rules['threshold'];
            $met = array_values(array_map(fn (array $i): string => $i['explanation'], array_filter($indicators, fn (array $i): bool => $i['met'])));
            $out[] = [
                'contractor_id' => (string) $c->id, 'legal_entity_id' => $entity,
                'contractor_name' => (string) ($c->business_name ?? trim(($c->first_names ?? '').' '.($c->paternal_surname ?? ''))),
                'indicators' => $indicators, 'met_count' => $count, 'threshold' => $rules['threshold'], 'alert' => $alert,
                'explanation' => $alert ? (string) trans('contractors.indicators.alert', ['count' => $count, 'threshold' => $rules['threshold'], 'reasons' => implode(' ', $met)])
                    : (string) trans('contractors.indicators.no_alert', ['count' => $count, 'threshold' => $rules['threshold']]),
            ];
        }

        return $out;
    }

    /**
     * Meses seguidos de servicio hasta la fecha: contratos encadenados sin interrupción (la renovación empieza al día
     * siguiente del fin del anterior).
     *
     * @param  Collection<int, \stdClass>  $engagements
     */
    private function continuousMonths(Collection $engagements, string $asOf): int
    {
        $start = null;
        $end = null;
        foreach ($engagements as $e) {
            $s = CarbonImmutable::parse((string) $e->starts_on);
            $f = $e->ends_on === null ? CarbonImmutable::parse($asOf) : CarbonImmutable::parse((string) $e->ends_on);
            if ($s->toDateString() > $asOf) {
                continue;
            }
            if ($start === null || $end === null || $s->greaterThan($end->addDay())) {
                $start = $s;
                $end = $f;
            } elseif ($f->greaterThan($end)) {
                $end = $f;
            }
        }
        if ($start === null || $end === null || $end->toDateString() < $asOf) {
            return 0;
        }

        return (int) $start->diffInMonths(CarbonImmutable::parse($asOf));
    }

    /** Meses seguidos (hasta el último mes con pago) con al menos un recibo pagado. */
    private function paymentStreak(string $contractorId, string $asOf): int
    {
        $months = DB::table('contractor_invoices')->where('contractor_id', $contractorId)->where('status', 'paid')->where('paid_on', '<=', $asOf)
            ->selectRaw("DISTINCT to_char(paid_on, 'YYYY-MM') AS m")->orderByDesc('m')->pluck('m')->map(fn ($v) => (string) $v)->all();
        if ($months === []) {
            return 0;
        }
        $streak = 1;
        $prev = CarbonImmutable::createFromFormat('Y-m-d', $months[0].'-01');
        for ($k = 1; $k < count($months); $k++) {
            $cur = CarbonImmutable::createFromFormat('Y-m-d', $months[$k].'-01');
            if ($prev === null || $cur === null || $cur->addMonthNoOverflow()->format('Y-m') !== $prev->format('Y-m')) {
                break;
            }
            $streak++;
            $prev = $cur;
        }

        return $streak;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(string $period): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d', $period.'-01') ?: CarbonImmutable::now()->startOfMonth();

        return [$start->startOfMonth()->toDateString(), $start->endOfMonth()->toDateString()];
    }
}
