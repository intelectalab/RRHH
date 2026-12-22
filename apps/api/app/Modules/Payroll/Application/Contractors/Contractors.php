<?php

namespace App\Modules\Payroll\Application\Contractors;

use App\Modules\Payroll\Domain\ContractorEngagementStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Security\BlindIndex;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * LOC-1 · Registro de prestadores de servicios (locadores, E-18), separado de la planilla (RN-LOC-01).
 *
 * - El prestador es una persona (people) con un vínculo de locación por empresa: su RUC va cifrado con huella para
 *   buscarlo y no se repite en la misma empresa; la cuenta donde se le paga también va cifrada.
 * - La misma persona puede tener relaciones laborales (employments) y vínculos de locación: son tablas distintas y
 *   ninguna consulta de planilla, dotación o declaraciones laborales mira contractors.
 * - El contrato de servicios (contractor_engagements) tiene su vigencia: lo económico solo se edita en borrador;
 *   activo se renueva con otro contrato enlazado y se termina cerrando su fecha de fin con motivo (regla 2).
 * - La suspensión de retenciones (LOC-3) es una constancia con vigencia por ejercicio, sin solapes por prestador.
 */
final class Contractors
{
    public function __construct(
        private readonly ContractorEngagementStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    // ---------- Prestador ----------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $errors = [];
        $entity = is_string($input['legal_entity_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $input['legal_entity_id']) === 1
            ? DB::table('legal_entities')->where('id', $input['legal_entity_id'])->first(['id', 'currency']) : null;
        if ($entity === null) {
            $errors['legal_entity_id'] = [(string) trans('validation.exists', ['attribute' => 'legal_entity_id'])];
        }
        $taxId = is_string($input['tax_id'] ?? null) ? preg_replace('/\s+/', '', $input['tax_id']) : null;
        if ($taxId === null || preg_match('/^\d{11}$/', $taxId) !== 1) {
            $errors['tax_id'] = [(string) trans('contractors.invalid_tax_id')];
        }
        $personId = null;
        $newPerson = null;
        if (is_string($input['person_id'] ?? null) && $input['person_id'] !== '') {
            if (preg_match('/^[0-9a-f-]{36}$/i', $input['person_id']) !== 1 || ! DB::table('people')->where('id', $input['person_id'])->whereNull('deleted_at')->exists()) {
                $errors['person_id'] = [(string) trans('validation.exists', ['attribute' => 'person_id'])];
            } else {
                $personId = $input['person_id'];
            }
        } elseif (is_array($input['person'] ?? null)) {
            $p = $input['person'];
            $first = is_string($p['first_names'] ?? null) ? trim($p['first_names']) : '';
            $last = is_string($p['paternal_surname'] ?? null) ? trim($p['paternal_surname']) : '';
            if ($first === '' || $last === '' || mb_strlen($first) > 120 || mb_strlen($last) > 120) {
                $errors['person'] = [(string) trans('contractors.person_required')];
            } else {
                $newPerson = ['first_names' => $first, 'paternal_surname' => $last,
                    'maternal_surname' => is_string($p['maternal_surname'] ?? null) && trim($p['maternal_surname']) !== '' ? trim($p['maternal_surname']) : null];
            }
        } else {
            $errors['person_id'] = [(string) trans('contractors.person_required')];
        }
        $data = $this->validateProfile($input, true, $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $hash = BlindIndex::for('tax_id', (string) $taxId);

        return DB::transaction(function () use ($input, $userId, $entity, $taxId, $hash, $personId, $newPerson, $data): array {
            if (DB::table('contractors')->where('legal_entity_id', $input['legal_entity_id'])->where('tax_id_hash', $hash)->whereNull('deleted_at')->exists()) {
                throw new AyniException('contractor_exists', 409, (string) trans('contractors.exists'));
            }
            $tenant = TenancyScope::requireTenant();
            if ($newPerson !== null) {
                $personId = (string) DB::table('people')->insertGetId(['tenant_id' => $tenant] + $newPerson);
                $this->audit->record('person.created', 'person', $personId, null, ['origin' => 'contractor']);
            }
            try {
                $id = (string) DB::table('contractors')->insertGetId(['tenant_id' => $tenant, 'person_id' => $personId, 'legal_entity_id' => $input['legal_entity_id'],
                    'tax_id_enc' => FieldCipher::encrypt((string) $taxId), 'tax_id_hash' => $hash, 'status' => 'active', 'created_by_user_id' => $userId,
                    'bank_currency' => $data['bank_currency'] ?? ($entity === null ? null : $entity->currency)] + $data);
            } catch (UniqueConstraintViolationException) {
                throw new AyniException('contractor_exists', 409, (string) trans('contractors.exists'));
            }
            $this->audit->record('contractor.created', 'contractor', $id, null, ['legal_entity_id' => $input['legal_entity_id'], 'person_id' => $personId,
                'business_name' => $data['business_name'] ?? null, 'is_tax_resident' => $data['is_tax_resident'] ?? true]);
            $this->outbox->record(DomainEventTypes::CONTRACTOR_CREATED, 'contractor', $id, ['contractor_id' => $id, 'legal_entity_id' => (string) $input['legal_entity_id']]);

            return $this->show($id, true);
        });
    }

    /**
     * Datos del prestador que se pueden editar (el RUC, la persona y la empresa no cambian: se registra otro vínculo).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $errors = [];
        $data = $this->validateProfile($input, false, $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($id, $data): array {
            $c = $this->lock($id);
            if ((string) $c->status !== 'active') {
                throw new InvalidTransitionException((string) $c->status, []);
            }
            if ($data !== []) {
                DB::table('contractors')->where('id', $id)->update($data);
                $before = array_intersect_key((array) $c, $data);
                foreach (['bank_account_number_enc', 'bank_interbank_code_enc'] as $k) {
                    unset($before[$k]);
                    if (array_key_exists($k, $data)) {
                        $data[$k] = '***';
                    }
                }
                $this->audit->record('contractor.updated', 'contractor', $id, $before, $data);
            }

            return $this->show($id, true);
        });
    }

    /**
     * Fin del vínculo: el prestador queda inactivo y sus contratos activos terminan a esa fecha.
     *
     * @return array<string, mixed>
     */
    public function end(string $id, ?string $endedOn, ?string $reason): array
    {
        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => [(string) trans('contractors.reason_required')]]);
        }
        $on = $endedOn ?? LocalDate::string();

        return DB::transaction(function () use ($id, $on, $reason): array {
            $c = $this->lock($id);
            if ((string) $c->status !== 'active') {
                throw new InvalidTransitionException((string) $c->status, []);
            }
            foreach (DB::table('contractor_engagements')->where('contractor_id', $id)->where('status', 'active')->whereNull('deleted_at')->get() as $e) {
                $this->closeEngagement($e, $on, $reason, 'end');
            }
            DB::table('contractor_engagements')->where('contractor_id', $id)->where('status', 'draft')->whereNull('deleted_at')
                ->update(['status' => 'cancelled', 'end_reason' => $reason]);
            DB::table('contractors')->where('id', $id)->update(['status' => 'inactive', 'ended_on' => $on, 'end_reason' => trim($reason)]);
            $this->audit->record('contractor.ended', 'contractor', $id, ['status' => (string) $c->status], ['status' => 'inactive', 'ended_on' => $on], $reason);

            return $this->show($id, true);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>
     */
    private function validateProfile(array $input, bool $creating, array &$errors): array
    {
        $out = [];
        if (array_key_exists('business_name', $input) || $creating) {
            $v = is_string($input['business_name'] ?? null) ? trim($input['business_name']) : '';
            if ($v === '' || mb_strlen($v) > 200) {
                $errors['business_name'] = [(string) trans('validation.required', ['attribute' => 'business_name'])];
            } else {
                $out['business_name'] = $v;
            }
        }
        if (array_key_exists('service_description', $input)) {
            $out['service_description'] = is_string($input['service_description']) ? mb_substr(trim($input['service_description']), 0, 1000) : null;
        }
        if (array_key_exists('is_tax_resident', $input)) {
            if (! is_bool($input['is_tax_resident'])) {
                $errors['is_tax_resident'] = [(string) trans('validation.boolean', ['attribute' => 'is_tax_resident'])];
            } else {
                $out['is_tax_resident'] = $input['is_tax_resident'];
            }
        }
        if (array_key_exists('bank_code', $input)) {
            $out['bank_code'] = is_string($input['bank_code']) && trim($input['bank_code']) !== '' ? mb_substr(trim($input['bank_code']), 0, 20) : null;
        }
        if (array_key_exists('bank_account_type', $input)) {
            if ($input['bank_account_type'] !== null && ! in_array($input['bank_account_type'], ['savings', 'checking'], true)) {
                $errors['bank_account_type'] = [(string) trans('validation.in', ['attribute' => 'bank_account_type'])];
            } else {
                $out['bank_account_type'] = $input['bank_account_type'];
            }
        }
        foreach (['bank_account_number' => 'bank_account_number_enc', 'bank_interbank_code' => 'bank_interbank_code_enc'] as $field => $column) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $v = $input[$field];
            if ($v === null || $v === '') {
                $out[$column] = null;
            } elseif (! is_string($v) || preg_match('/^[0-9-]{6,30}$/', $v) !== 1) {
                $errors[$field] = [(string) trans('contractors.invalid_account')];
            } else {
                $out[$column] = FieldCipher::encrypt($v);
            }
        }
        if (array_key_exists('bank_currency', $input)) {
            if ($input['bank_currency'] !== null && (! is_string($input['bank_currency']) || preg_match('/^[A-Z]{3}$/', $input['bank_currency']) !== 1)) {
                $errors['bank_currency'] = [(string) trans('validation.size.string', ['attribute' => 'bank_currency', 'size' => 3])];
            } else {
                $out['bank_currency'] = $input['bank_currency'];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, bool $fees): array
    {
        $c = DB::table('contractors AS c')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')->leftJoin('legal_entities AS le', 'le.id', '=', 'c.legal_entity_id')
            ->where('c.id', $id)->whereNull('c.deleted_at')->first(['c.*', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname', 'le.legal_name']);
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($c, $fees, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $c, bool $fees, bool $detail): array
    {
        $today = LocalDate::string();
        $taxId = FieldCipher::decrypt((string) $c->tax_id_enc);
        $account = $c->bank_account_number_enc === null ? null : FieldCipher::decrypt((string) $c->bank_account_number_enc);
        $engagements = DB::table('contractor_engagements AS e')->leftJoin('users AS u', 'u.id', '=', 'e.responsible_user_id')
            ->where('e.contractor_id', $c->id)->whereNull('e.deleted_at')->orderByDesc('e.starts_on')->get(['e.*', 'u.display_name AS responsible_name']);
        $active = $engagements->first(fn ($e) => (string) $e->status === 'active' && (string) $e->starts_on <= $today
            && ($e->ends_on === null || substr((string) $e->ends_on, 0, 10) >= $today))
            ?? $engagements->first(fn ($e) => (string) $e->status === 'active');
        $suspension = DB::table('contractor_withholding_suspensions')->where('contractor_id', $c->id)->where('status', 'active')
            ->where('valid_from', '<=', $today)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->first();
        $out = [
            'id' => (string) $c->id, 'person_id' => $c->person_id === null ? null : (string) $c->person_id,
            'person_name' => trim(($c->first_names ?? '').' '.($c->paternal_surname ?? '').' '.($c->maternal_surname ?? '')),
            'legal_entity_id' => (string) $c->legal_entity_id, 'legal_entity_name' => $c->legal_name ?? null,
            'business_name' => $c->business_name === null ? null : (string) $c->business_name,
            'tax_id_masked' => str_repeat('•', max(0, strlen($taxId) - 3)).substr($taxId, -3),
            'service_description' => $c->service_description, 'is_tax_resident' => (bool) $c->is_tax_resident,
            'bank_code' => $c->bank_code, 'bank_account_type' => $c->bank_account_type, 'bank_currency' => $c->bank_currency === null ? null : trim((string) $c->bank_currency),
            'bank_account_masked' => $account === null ? null : '•••'.substr($account, -4),
            'status' => (string) $c->status, 'ended_on' => $c->ended_on === null ? null : substr((string) $c->ended_on, 0, 10), 'end_reason' => $c->end_reason,
            'active_engagement' => $active === null ? null : $this->presentEngagement($active, $fees),
            'has_active_suspension' => $suspension !== null,
            'allowed_actions' => (string) $c->status === 'active' ? ['end'] : [],
        ];
        if ($active !== null && $active->fee_amount !== null) {
            $out['fee'] = ['amount' => (string) BigDecimal::of((string) $active->fee_amount)->toScale(2), 'currency' => trim((string) $active->currency)];
        }
        if ($detail) {
            $out['engagements'] = array_values($engagements->map(fn ($e) => $this->presentEngagement($e, $fees))->all());
            $out['suspensions'] = array_values(DB::table('contractor_withholding_suspensions AS s')->leftJoin('documents AS d', 'd.id', '=', 's.document_id')
                ->where('s.contractor_id', $c->id)->orderByDesc('s.valid_from')->get(['s.*', 'd.title AS document_title'])
                ->map(fn ($s) => $this->presentSuspension($s))->all());
            // La misma persona puede tener historia como trabajador: se muestra aparte, sin mezclarse.
            $out['employment_ids'] = $c->person_id === null ? [] : DB::table('employments')->where('person_id', $c->person_id)->whereNull('deleted_at')
                ->orderBy('hire_date')->pluck('id')->map(fn ($v) => (string) $v)->all();
        }

        return $out;
    }

    // ---------- Contrato de servicios ----------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createEngagement(string $contractorId, array $input): array
    {
        $data = $this->validateEngagement($input, true);

        return DB::transaction(function () use ($contractorId, $data): array {
            $c = $this->lock($contractorId);
            if ((string) $c->status !== 'active') {
                throw new InvalidTransitionException((string) $c->status, []);
            }
            $data['currency'] ??= (string) (DB::table('legal_entities')->where('id', $c->legal_entity_id)->value('currency') ?? 'PEN');
            $id = (string) DB::table('contractor_engagements')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'contractor_id' => $contractorId, 'status' => 'draft'] + $data);
            $this->audit->record('contractor_engagement.created', 'contractor_engagement', $id, null, $this->auditable($data));

            return $this->engagement($id, true);
        });
    }

    /**
     * Solo en borrador: lo económico de un contrato activo no se sobrescribe (se renueva).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateEngagement(string $id, array $input): array
    {
        $data = $this->validateEngagement($input, false);

        return DB::transaction(function () use ($id, $data): array {
            $e = $this->lockEngagement($id);
            $status = (string) $e->status;
            // Activo: solo responsable e indicadores (no cambian lo pactado).
            $editable = $status === 'draft' ? $data : array_intersect_key($data, array_flip(['responsible_user_id', 'is_exclusive', 'has_fixed_schedule', 'description', 'document_id']));
            if ($status !== 'draft' && ($status !== 'active' || count($editable) !== count($data))) {
                throw new InvalidTransitionException($status, $this->machine->allowedActions($status));
            }
            if (isset($editable['starts_on']) || isset($editable['ends_on'])) {
                $this->assertDates((string) ($editable['starts_on'] ?? substr((string) $e->starts_on, 0, 10)), $editable['ends_on'] ?? ($e->ends_on === null ? null : substr((string) $e->ends_on, 0, 10)));
            }
            DB::table('contractor_engagements')->where('id', $id)->update($editable);
            $this->audit->record('contractor_engagement.updated', 'contractor_engagement', $id, $this->auditable(array_intersect_key((array) $e, $editable)), $this->auditable($editable));

            return $this->engagement($id, true);
        });
    }

    /**
     * Activar, terminar o anular un contrato de servicios.
     *
     * @return array<string, mixed>
     */
    public function engagementAction(string $id, string $action, ?string $endedOn, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $action, $endedOn, $reason): array {
            $e = $this->lockEngagement($id);
            $status = (string) $e->status;
            if (! $this->machine->can($status, $action)) {
                throw new InvalidTransitionException($status, $this->machine->allowedActions($status));
            }
            if ($action === 'activate') {
                if (DB::table('contractors')->where('id', $e->contractor_id)->value('status') !== 'active') {
                    throw new AyniException('business_rule_violated', 422, (string) trans('contractors.contractor_inactive'), [], ['rule' => 'contractor_inactive']);
                }
                if ($e->fee_amount === null) {
                    throw ValidationException::withMessages(['fee' => [(string) trans('contractors.fee_required')]]);
                }
                DB::table('contractor_engagements')->where('id', $id)->update(['status' => 'active', 'activated_at' => now()]);
                $this->audit->record('contractor_engagement.activate', 'contractor_engagement', $id, ['status' => $status], ['status' => 'active']);
            } elseif ($action === 'end') {
                if ($reason === null || trim($reason) === '') {
                    throw ValidationException::withMessages(['reason' => [(string) trans('contractors.reason_required')]]);
                }
                $this->closeEngagement($e, $endedOn ?? LocalDate::string(), $reason, 'end');
            } else {
                DB::table('contractor_engagements')->where('id', $id)->update(['status' => 'cancelled', 'end_reason' => $reason]);
                $this->audit->record('contractor_engagement.cancel', 'contractor_engagement', $id, ['status' => $status], ['status' => 'cancelled'], $reason);
            }

            return $this->engagement($id, true);
        });
    }

    /**
     * Renovación: crea un contrato activo enlazado al anterior y termina el anterior el día previo (regla 2).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function renew(string $id, array $input): array
    {
        $data = $this->validateEngagement($input, false);

        return DB::transaction(function () use ($id, $data): array {
            $e = $this->lockEngagement($id);
            $status = (string) $e->status;
            if (! $this->machine->can($status, 'renew')) {
                throw new InvalidTransitionException($status, $this->machine->allowedActions($status));
            }
            $prevEnd = $e->ends_on === null ? null : CarbonImmutable::parse((string) $e->ends_on);
            $starts = (string) ($data['starts_on'] ?? ($prevEnd?->addDay()->toDateString() ?? LocalDate::string()));
            if ($starts <= substr((string) $e->starts_on, 0, 10)) {
                throw ValidationException::withMessages(['starts_on' => [(string) trans('contractors.renewal_starts_after')]]);
            }
            $this->assertDates($starts, $data['ends_on'] ?? null);
            $new = array_merge([
                'title' => $e->title, 'description' => $e->description, 'fee_amount' => $e->fee_amount, 'currency' => $e->currency, 'fee_basis' => $e->fee_basis,
                'org_unit_id' => $e->org_unit_id, 'cost_center_id' => $e->cost_center_id, 'responsible_user_id' => $e->responsible_user_id,
                'is_exclusive' => $e->is_exclusive, 'has_fixed_schedule' => $e->has_fixed_schedule, 'document_id' => null,
            ], $data, ['starts_on' => $starts]);
            $this->closeEngagement($e, CarbonImmutable::parse($starts)->subDay()->toDateString(), (string) trans('contractors.renewed_reason'), 'renew');
            $newId = (string) DB::table('contractor_engagements')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'contractor_id' => $e->contractor_id,
                'status' => 'active', 'activated_at' => now(), 'renewal_of_engagement_id' => $id] + $new);
            $this->audit->record('contractor_engagement.created_by_renewal', 'contractor_engagement', $newId, null, $this->auditable($new + ['renewal_of_engagement_id' => $id]));

            return $this->engagement($newId, true);
        });
    }

    private function closeEngagement(\stdClass $e, string $on, string $reason, string $action): void
    {
        if ($on < substr((string) $e->starts_on, 0, 10)) {
            throw ValidationException::withMessages(['ended_on' => [(string) trans('contractors.end_before_start')]]);
        }
        $ends = $e->ends_on === null || substr((string) $e->ends_on, 0, 10) > $on ? $on : substr((string) $e->ends_on, 0, 10);
        DB::table('contractor_engagements')->where('id', $e->id)->update(['status' => 'ended', 'ends_on' => $ends, 'end_reason' => trim($reason), 'ended_at' => now()]);
        $this->audit->record('contractor_engagement.'.$action, 'contractor_engagement', (string) $e->id,
            ['status' => (string) $e->status, 'ends_on' => $e->ends_on === null ? null : substr((string) $e->ends_on, 0, 10)], ['status' => 'ended', 'ends_on' => $ends], $reason);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateEngagement(array $input, bool $creating): array
    {
        $errors = [];
        $out = [];
        if (array_key_exists('title', $input) || $creating) {
            $v = is_string($input['title'] ?? null) ? trim($input['title']) : '';
            if ($v === '' || mb_strlen($v) > 200) {
                $errors['title'] = [(string) trans('validation.required', ['attribute' => 'title'])];
            } else {
                $out['title'] = $v;
            }
        }
        if (array_key_exists('description', $input)) {
            $out['description'] = is_string($input['description']) ? mb_substr(trim($input['description']), 0, 2000) : null;
        }
        foreach (['starts_on' => $creating, 'ends_on' => false] as $field => $required) {
            if (! array_key_exists($field, $input) && ! $required) {
                continue;
            }
            $d = $input[$field] ?? null;
            if ($d === null && ! $required) {
                $out[$field] = null;
            } elseif (! is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || CarbonImmutable::createFromFormat('Y-m-d', $d) === null) {
                $errors[$field] = [(string) trans('validation.date', ['attribute' => $field])];
            } else {
                $out[$field] = $d;
            }
        }
        if (isset($out['starts_on'], $out['ends_on']) && $out['ends_on'] < $out['starts_on']) {
            $errors['ends_on'] = [(string) trans('contractors.end_before_start')];
        }
        $fee = $input['fee'] ?? $input['fee_amount'] ?? null;
        if (is_array($fee)) {
            if (is_string($fee['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $fee['currency']) === 1) {
                $out['currency'] = $fee['currency'];
            }
            $fee = $fee['amount'] ?? null;
        }
        if ($fee !== null) {
            if (! is_numeric($fee) || BigDecimal::of((string) $fee)->isLessThanOrEqualTo(0) || BigDecimal::of((string) $fee)->getScale() > 2) {
                $errors['fee'] = [(string) trans('contractors.invalid_amount')];
            } else {
                $out['fee_amount'] = (string) BigDecimal::of((string) $fee)->toScale(2);
            }
        }
        if (array_key_exists('fee_basis', $input)) {
            if (! in_array($input['fee_basis'], ['monthly', 'per_deliverable', 'hourly', 'fixed'], true)) {
                $errors['fee_basis'] = [(string) trans('validation.in', ['attribute' => 'fee_basis'])];
            } else {
                $out['fee_basis'] = $input['fee_basis'];
            }
        }
        foreach (['is_exclusive', 'has_fixed_schedule'] as $flag) {
            if (array_key_exists($flag, $input)) {
                if (! is_bool($input[$flag])) {
                    $errors[$flag] = [(string) trans('validation.boolean', ['attribute' => $flag])];
                } else {
                    $out[$flag] = $input[$flag];
                }
            }
        }
        foreach (['responsible_user_id' => 'users', 'org_unit_id' => 'org_units', 'cost_center_id' => 'cost_centers', 'document_id' => 'documents'] as $field => $table) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $v = $input[$field];
            if ($v === null || $v === '') {
                $out[$field] = null;
            } elseif (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1 || ! DB::table($table)->where('id', $v)->exists()) {
                $errors[$field] = [(string) trans('validation.exists', ['attribute' => $field])];
            } else {
                $out[$field] = $v;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private function assertDates(string $starts, ?string $ends): void
    {
        if ($ends !== null && $ends < $starts) {
            throw ValidationException::withMessages(['ends_on' => [(string) trans('contractors.end_before_start')]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function engagement(string $id, bool $fees): array
    {
        $e = DB::table('contractor_engagements AS e')->leftJoin('users AS u', 'u.id', '=', 'e.responsible_user_id')
            ->where('e.id', $id)->whereNull('e.deleted_at')->first(['e.*', 'u.display_name AS responsible_name']);
        if ($e === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->presentEngagement($e, $fees);
    }

    /**
     * @return array<string, mixed>
     */
    public function presentEngagement(\stdClass $e, bool $fees): array
    {
        $out = [
            'id' => (string) $e->id, 'contractor_id' => (string) $e->contractor_id, 'title' => (string) $e->title, 'description' => $e->description,
            'starts_on' => substr((string) $e->starts_on, 0, 10), 'ends_on' => $e->ends_on === null ? null : substr((string) $e->ends_on, 0, 10),
            'fee_basis' => (string) $e->fee_basis, 'currency' => $e->currency === null ? null : trim((string) $e->currency),
            'responsible_user_id' => $e->responsible_user_id === null ? null : (string) $e->responsible_user_id, 'responsible_name' => $e->responsible_name ?? null,
            'org_unit_id' => $e->org_unit_id === null ? null : (string) $e->org_unit_id, 'cost_center_id' => $e->cost_center_id === null ? null : (string) $e->cost_center_id,
            'document_id' => $e->document_id === null ? null : (string) $e->document_id,
            'is_exclusive' => (bool) $e->is_exclusive, 'has_fixed_schedule' => (bool) $e->has_fixed_schedule,
            'renewal_of_engagement_id' => $e->renewal_of_engagement_id === null ? null : (string) $e->renewal_of_engagement_id,
            'status' => (string) $e->status, 'end_reason' => $e->end_reason, 'allowed_actions' => $this->machine->allowedActions((string) $e->status),
        ];
        if ($fees && $e->fee_amount !== null) {
            $out['fee'] = ['amount' => (string) BigDecimal::of((string) $e->fee_amount)->toScale(2), 'currency' => trim((string) $e->currency)];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        // El honorario es sensible: en la auditoría va con el nombre del campo del contrato (fee) y se guarda cifrado.
        if (array_key_exists('fee_amount', $data)) {
            $data['fee'] = $data['fee_amount'];
            unset($data['fee_amount']);
        }

        return $data;
    }

    // ---------- Suspensión de retenciones (LOC-3) ----------

    /**
     * Registra la constancia de suspensión de retenciones del ejercicio (vigencia sin solapes por prestador).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addSuspension(string $contractorId, array $input, ?string $userId): array
    {
        $errors = [];
        $year = $input['fiscal_year'] ?? null;
        if (! is_int($year) || $year < 2000 || $year > 2100) {
            $errors['fiscal_year'] = [(string) trans('validation.integer', ['attribute' => 'fiscal_year'])];
        }
        $reference = is_string($input['reference'] ?? null) ? trim($input['reference']) : '';
        if ($reference === '' || mb_strlen($reference) > 120) {
            $errors['reference'] = [(string) trans('validation.required', ['attribute' => 'reference'])];
        }
        $from = $input['valid_from'] ?? null;
        if (! is_string($from) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
            $errors['valid_from'] = [(string) trans('validation.date', ['attribute' => 'valid_from'])];
        }
        $to = $input['valid_to'] ?? (is_int($year) ? sprintf('%04d-12-31', $year) : null);
        if (! is_string($to) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1 || (is_string($from) && $to < $from)) {
            $errors['valid_to'] = [(string) trans('validation.date', ['attribute' => 'valid_to'])];
        }
        $doc = $input['document_id'] ?? null;
        if ($doc !== null && (! is_string($doc) || preg_match('/^[0-9a-f-]{36}$/i', $doc) !== 1 || ! DB::table('documents')->where('id', $doc)->exists())) {
            $errors['document_id'] = [(string) trans('validation.exists', ['attribute' => 'document_id'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($contractorId, $year, $reference, $from, $to, $doc, $userId): array {
            $c = $this->lock($contractorId);
            if ((bool) $c->is_tax_resident === false) {
                throw new AyniException('business_rule_violated', 422, (string) trans('contractors.suspension_non_resident'), [], ['rule' => 'non_resident']);
            }
            $overlap = DB::table('contractor_withholding_suspensions')->where('contractor_id', $contractorId)->where('status', 'active')
                ->where('valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->exists();
            if ($overlap) {
                throw new AyniException('suspension_overlap', 409, (string) trans('contractors.suspension_overlap'));
            }
            $id = (string) DB::table('contractor_withholding_suspensions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'contractor_id' => $contractorId,
                'fiscal_year' => $year, 'reference' => $reference, 'document_id' => $doc, 'valid_from' => $from, 'valid_to' => $to, 'status' => 'active', 'registered_by_user_id' => $userId]);
            $this->audit->record('contractor.suspension_registered', 'contractor', $contractorId, null, ['suspension_id' => $id, 'fiscal_year' => $year, 'valid_from' => $from, 'valid_to' => $to, 'reference' => $reference]);

            return $this->suspension($id);
        });
    }

    /**
     * Revocar cierra el efecto de la constancia con motivo (la fila se conserva).
     *
     * @return array<string, mixed>
     */
    public function revokeSuspension(string $id, ?string $reason): array
    {
        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => [(string) trans('contractors.reason_required')]]);
        }

        return DB::transaction(function () use ($id, $reason): array {
            $s = DB::table('contractor_withholding_suspensions')->where('id', $id)->lockForUpdate()->first();
            if ($s === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if ((string) $s->status !== 'active') {
                throw new InvalidTransitionException((string) $s->status, []);
            }
            DB::table('contractor_withholding_suspensions')->where('id', $id)->update(['status' => 'revoked', 'revoked_reason' => trim($reason), 'revoked_at' => now()]);
            $this->audit->record('contractor.suspension_revoked', 'contractor', (string) $s->contractor_id, ['suspension_id' => $id, 'status' => 'active'], ['status' => 'revoked'], $reason);

            return $this->suspension($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function suspension(string $id): array
    {
        $s = DB::table('contractor_withholding_suspensions AS s')->leftJoin('documents AS d', 'd.id', '=', 's.document_id')->where('s.id', $id)->first(['s.*', 'd.title AS document_title']);
        if ($s === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->presentSuspension($s);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSuspension(\stdClass $s): array
    {
        return ['id' => (string) $s->id, 'contractor_id' => (string) $s->contractor_id, 'fiscal_year' => (int) $s->fiscal_year, 'reference' => (string) $s->reference,
            'valid_from' => substr((string) $s->valid_from, 0, 10), 'valid_to' => $s->valid_to === null ? null : substr((string) $s->valid_to, 0, 10),
            'document_id' => $s->document_id === null ? null : (string) $s->document_id, 'document_title' => $s->document_title ?? null,
            'status' => (string) $s->status, 'revoked_reason' => $s->revoked_reason, 'allowed_actions' => (string) $s->status === 'active' ? ['revoke'] : []];
    }

    // ---------- Ayudantes ----------

    private function lock(string $id): \stdClass
    {
        $c = DB::table('contractors')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $c;
    }

    private function lockEngagement(string $id): \stdClass
    {
        $e = DB::table('contractor_engagements')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($e === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $e;
    }
}
