<?php

namespace App\Modules\Payroll\Application;

use App\Modules\Payroll\Infrastructure\Country\SpecialRegimeContext;
use App\Modules\Payroll\Infrastructure\PayrollParameters;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * NOM-12 · Régimen agrario (Ley 31110, docs/18 §4.4).
 *
 * - RN-PE-AGR-02 · La opción del trabajador (gratificación y CTS prorrateadas en la remuneración diaria o en las
 *   oportunidades del régimen general) se guarda con vigencia y con el documento de elección; el cambio rige desde
 *   el periodo siguiente (el primer día de un mes posterior al actual). Elegir es cerrar la opción vigente e
 *   insertar otra (regla 2).
 * - RN-PE-AGR-09 · Antes de cada temporada se lista a los extrabajadores de la razón social con al menos
 *   `agr_preferencia_contrataciones` contrataciones en el régimen y se genera la convocatoria; enviarla deja la
 *   constancia de cada aviso y sale por el outbox (regla 8). El plazo para convocar sale de
 *   `agr_preferencia_convocatoria_dias` (regla 4).
 */
final class AgrarianRegime
{
    public function __construct(
        private readonly LegalParameters $legal,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /** @return list<array<string, mixed>> */
    public function options(?string $employmentId): array
    {
        $q = DB::table('pe_agrarian_benefit_options')->orderBy('employment_id')->orderBy('valid_from');
        if ($employmentId !== null) {
            $q->where('employment_id', $employmentId);
        }

        return array_values($q->get()->map(fn ($r) => $this->presentOption($r))->all());
    }

    /** @return array<string, mixed> */
    public function option(string $id): array
    {
        $row = DB::table('pe_agrarian_benefit_options')->where('id', $id)->first();
        if ($row === null) {
            throw new AyniException('not_found', 404);
        }

        return $this->presentOption($row);
    }

    /**
     * @param  array{employment_id: string, benefit_payment: string, document_id?: string|null, valid_from: string, reason?: string|null}  $input
     * @return array<string, mixed>
     */
    public function choose(array $input, ?string $userId): array
    {
        $emp = DB::table('employments')->where('id', $input['employment_id'])->whereNull('deleted_at')->first(['id', 'hire_date']);
        if ($emp === null) {
            throw new AyniException('not_found', 404);
        }
        $from = $input['valid_from'];
        $nextPeriod = LocalDate::today()->startOfMonth()->addMonth()->toDateString();
        // RN-PE-AGR-02 · Rige desde el periodo siguiente: el primer día de un mes posterior al actual (o el ingreso).
        if (! ($from === substr((string) $emp->hire_date, 0, 10) || (CarbonImmutable::parse($from)->day === 1 && $from >= $nextPeriod))) {
            throw self::invalid('valid_from', 'next_period', (string) trans('payroll.agrarian.next_period', ['date' => $nextPeriod]));
        }
        $document = $input['document_id'] ?? null;
        if ($document === null && $from !== substr((string) $emp->hire_date, 0, 10)) {
            throw self::invalid('document_id', 'required', (string) trans('payroll.agrarian.document_required'));
        }
        if ($document !== null && ! DB::table('documents')->where('id', $document)->exists()) {
            throw self::invalid('document_id', 'exists', (string) trans('payroll.agrarian.document_unknown'));
        }
        if (DB::table('pe_agrarian_benefit_options')->where('employment_id', $input['employment_id'])->where('valid_from', '>=', $from)->exists()) {
            throw new AyniException('conflict', 409, (string) trans('payroll.agrarian.later_option'));
        }
        $id = DB::transaction(function () use ($input, $from, $document, $userId): string {
            $current = DB::table('pe_agrarian_benefit_options')->where('employment_id', $input['employment_id'])->whereNull('valid_to')->first();
            if ($current !== null) {
                DB::table('pe_agrarian_benefit_options')->where('id', $current->id)
                    ->update(['valid_to' => CarbonImmutable::parse($from)->subDay()->toDateString(), 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            }
            $values = ['tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $input['employment_id'], 'benefit_payment' => $input['benefit_payment'],
                'document_id' => $document, 'reason' => $input['reason'] ?? null, 'recorded_by_user_id' => $userId, 'valid_from' => $from];
            $id = (string) DB::table('pe_agrarian_benefit_options')->insertGetId($values);
            $this->audit->record('agrarian_benefit_option.chosen', 'agrarian_benefit_option', $id,
                $current === null ? null : ['option_id' => (string) $current->id, 'benefit_payment' => $current->benefit_payment],
                array_diff_key($values, ['tenant_id' => true]));

            return $id;
        });

        return $this->option($id);
    }

    /**
     * RN-PE-AGR-09 · Extrabajadores de la razón social (relaciones terminadas en el régimen agrario) con el mínimo de
     * contrataciones que da la preferencia, sin relación vigente a la fecha de inicio de la temporada.
     *
     * @return array{legal_entity_id: string, season_starts_on: string, minimum_hires: int|null, call_by: string|null, workers: list<array<string, mixed>>}
     */
    public function preferentialWorkers(string $legalEntityId, string $seasonStartsOn): array
    {
        $agrarian = SpecialRegimeContext::regimeFor((string) DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code'), SpecialRegimeContext::AGRARIAN);
        $regime = DB::table('legal_entity_regimes')->where('legal_entity_id', $legalEntityId)->where('valid_from', '<=', $seasonStartsOn)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $seasonStartsOn))->value('labor_regime_code');
        if ($agrarian === null || $regime !== $agrarian) {
            throw self::invalid('legal_entity_id', 'agrarian_regime', (string) trans('payroll.agrarian.not_agrarian'));
        }
        $params = $this->params($legalEntityId, $seasonStartsOn);
        $min = $params->resolve('agr_preferencia_contrataciones');
        $days = $params->resolve('agr_preferencia_convocatoria_dias');
        $minimum = $min === null || $min['value'] === null ? null : (int) $min['value'];
        $callBy = $days === null || $days['value'] === null ? null : CarbonImmutable::parse($seasonStartsOn)->subDays((int) $days['value'])->toDateString();
        $workers = [];
        if ($minimum !== null) {
            // Relaciones terminadas de la razón social agraria; RN-PE-AGR-10: el personal con régimen propio distinto
            // (administrativo, régimen general) no cuenta.
            $rows = DB::table('employments AS e')->join('people AS p', 'p.id', '=', 'e.person_id')
                ->where('e.legal_entity_id', $legalEntityId)->whereNull('e.deleted_at')->whereNotNull('e.termination_date')
                ->where('e.termination_date', '<', $seasonStartsOn)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('employment_labor_regimes AS r')->whereColumn('r.employment_id', 'e.id')
                    ->whereNull('r.deleted_at')->where('r.labor_regime_code', '<>', $agrarian))
                ->orderBy('p.paternal_surname')->orderBy('e.termination_date')
                ->get(['e.id', 'e.person_id', 'e.termination_date', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
            $byPerson = [];
            foreach ($rows as $r) {
                $pid = (string) $r->person_id;
                $byPerson[$pid] ??= ['person_id' => $pid, 'full_name' => trim($r->first_names.' '.$r->paternal_surname.' '.($r->maternal_surname ?? '')),
                    'previous_hires' => 0, 'last_employment_id' => null, 'last_termination_date' => null];
                $byPerson[$pid]['previous_hires']++;
                $byPerson[$pid]['last_employment_id'] = (string) $r->id;
                $byPerson[$pid]['last_termination_date'] = substr((string) $r->termination_date, 0, 10);
            }
            $active = DB::table('employments')->where('legal_entity_id', $legalEntityId)->whereNull('deleted_at')
                ->where('hire_date', '<=', $seasonStartsOn)->where(fn ($q) => $q->whereNull('termination_date')->orWhere('termination_date', '>=', $seasonStartsOn))
                ->pluck('person_id')->map(fn ($v) => (string) $v)->all();
            foreach ($byPerson as $pid => $w) {
                if ($w['previous_hires'] >= $minimum && ! in_array($pid, $active, true)) {
                    $workers[] = $w;
                }
            }
        }

        return ['legal_entity_id' => $legalEntityId, 'season_starts_on' => $seasonStartsOn, 'minimum_hires' => $minimum, 'call_by' => $callBy, 'workers' => $workers];
    }

    /** @return list<array<string, mixed>> */
    public function calls(?string $legalEntityId): array
    {
        $q = DB::table('pe_agrarian_season_calls')->whereNull('deleted_at')->orderByDesc('season_starts_on');
        if ($legalEntityId !== null) {
            $q->where('legal_entity_id', $legalEntityId);
        }

        return array_values($q->get()->map(fn ($r) => $this->presentCall($r))->all());
    }

    /** @return array<string, mixed> */
    public function call(string $id): array
    {
        return $this->presentCall($this->callRow($id));
    }

    /**
     * @param  array{legal_entity_id: string, season_name: string, season_starts_on: string}  $input
     * @return array<string, mixed>
     */
    public function createCall(array $input, ?string $userId): array
    {
        $list = $this->preferentialWorkers($input['legal_entity_id'], $input['season_starts_on']);
        if ($list['minimum_hires'] === null) {
            throw self::invalid('legal_entity_id', 'parameter_missing', (string) trans('payroll.agrarian.parameter_missing', ['parameter' => 'agr_preferencia_contrataciones']));
        }
        $id = DB::transaction(function () use ($input, $list, $userId): string {
            $tenant = TenancyScope::requireTenant();
            $id = (string) DB::table('pe_agrarian_season_calls')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $input['legal_entity_id'],
                'season_name' => $input['season_name'], 'season_starts_on' => $input['season_starts_on'], 'call_deadline' => $list['call_by'],
                'created_by_user_id' => $userId]);
            foreach ($list['workers'] as $w) {
                DB::table('pe_agrarian_season_call_invitees')->insert(['tenant_id' => $tenant, 'season_call_id' => $id, 'person_id' => $w['person_id'],
                    'previous_hires' => $w['previous_hires'], 'last_employment_id' => $w['last_employment_id']]);
            }
            $this->audit->record('agrarian_season_call.created', 'agrarian_season_call', $id, null,
                ['legal_entity_id' => $input['legal_entity_id'], 'season_name' => $input['season_name'], 'season_starts_on' => $input['season_starts_on'], 'invitees' => count($list['workers'])]);

            return $id;
        });

        return $this->call($id);
    }

    /**
     * Envía la convocatoria: constancia de aviso por invitado y evento al outbox (el canal lo entrega NOT).
     *
     * @return array<string, mixed>
     */
    public function send(string $id, ?string $userId): array
    {
        $call = $this->callRow($id);
        if ($call->status !== 'draft') {
            throw new AyniException('invalid_transition', 409, (string) trans('payroll.agrarian.not_draft'));
        }
        DB::transaction(function () use ($id, $call, $userId): void {
            $now = now();
            DB::table('pe_agrarian_season_call_invitees')->where('season_call_id', $id)->update(['notified_at' => $now, 'notification_channel' => 'notification',
                'updated_at' => $now, 'lock_version' => DB::raw('lock_version + 1')]);
            DB::table('pe_agrarian_season_calls')->where('id', $id)->update(['status' => 'sent', 'sent_at' => $now, 'sent_by_user_id' => $userId,
                'updated_at' => $now, 'lock_version' => DB::raw('lock_version + 1')]);
            $invitees = DB::table('pe_agrarian_season_call_invitees')->where('season_call_id', $id)->pluck('person_id')->map(fn ($v) => (string) $v)->all();
            $this->outbox->record(DomainEventTypes::AGRARIAN_SEASON_CALL_SENT, 'agrarian_season_call', $id,
                ['season_call_id' => $id, 'legal_entity_id' => (string) $call->legal_entity_id, 'invitees' => $invitees, 'season_starts_on' => substr((string) $call->season_starts_on, 0, 10)]);
            $this->audit->record('agrarian_season_call.sent', 'agrarian_season_call', $id, ['status' => 'draft'], ['status' => 'sent', 'invitees' => count($invitees)]);
        });

        return $this->call($id);
    }

    /** @return array<string, mixed> */
    public function close(string $id, ?string $reason): array
    {
        $call = $this->callRow($id);
        if ($call->status !== 'sent') {
            throw new AyniException('invalid_transition', 409, (string) trans('payroll.agrarian.not_sent'));
        }
        DB::transaction(function () use ($id, $reason): void {
            DB::table('pe_agrarian_season_calls')->where('id', $id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('agrarian_season_call.closed', 'agrarian_season_call', $id, ['status' => 'sent'], ['status' => 'closed', 'reason' => $reason]);
        });

        return $this->call($id);
    }

    private function params(string $legalEntityId, string $date): PayrollParameters
    {
        $country = (string) DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code');

        return new PayrollParameters($this->legal, $country, SpecialRegimeContext::regimeFor($country, SpecialRegimeContext::AGRARIAN), $legalEntityId, $date);
    }

    private function callRow(string $id): \stdClass
    {
        $row = DB::table('pe_agrarian_season_calls')->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function presentOption(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'employment_id' => (string) $r->employment_id, 'benefit_payment' => (string) $r->benefit_payment,
            'document_id' => $r->document_id === null ? null : (string) $r->document_id, 'reason' => $r->reason,
            'valid_from' => substr((string) $r->valid_from, 0, 10), 'valid_to' => $r->valid_to === null ? null : substr((string) $r->valid_to, 0, 10),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601ZuluString(),
            'updated_at' => CarbonImmutable::parse((string) $r->updated_at)->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentCall(\stdClass $r): array
    {
        $invitees = DB::table('pe_agrarian_season_call_invitees AS i')->join('people AS p', 'p.id', '=', 'i.person_id')
            ->where('i.season_call_id', $r->id)->orderBy('p.paternal_surname')
            ->get(['i.person_id', 'i.previous_hires', 'i.last_employment_id', 'i.notified_at', 'i.notification_channel', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return [
            'id' => (string) $r->id, 'legal_entity_id' => (string) $r->legal_entity_id, 'season_name' => (string) $r->season_name,
            'season_starts_on' => substr((string) $r->season_starts_on, 0, 10),
            'call_deadline' => $r->call_deadline === null ? null : substr((string) $r->call_deadline, 0, 10),
            'status' => (string) $r->status,
            'sent_at' => $r->sent_at === null ? null : CarbonImmutable::parse((string) $r->sent_at)->toIso8601ZuluString(),
            'invitees' => array_values($invitees->map(fn ($i) => [
                'person_id' => (string) $i->person_id, 'full_name' => trim($i->first_names.' '.$i->paternal_surname.' '.($i->maternal_surname ?? '')),
                'previous_hires' => (int) $i->previous_hires, 'last_employment_id' => $i->last_employment_id === null ? null : (string) $i->last_employment_id,
                'notified_at' => $i->notified_at === null ? null : CarbonImmutable::parse((string) $i->notified_at)->toIso8601ZuluString(),
            ])->all()),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601ZuluString(),
            'updated_at' => CarbonImmutable::parse((string) $r->updated_at)->toIso8601ZuluString(),
        ];
    }

    private static function invalid(string $field, string $rule, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => $rule, 'message' => $message]]);
    }
}
