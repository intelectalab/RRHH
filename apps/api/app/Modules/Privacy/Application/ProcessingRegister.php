<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Modules\Privacy\Domain\DataBankStateMachine as Banks;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PRI-3 · Registro de tratamientos: bancos de datos personales (con su inscripción ante la autoridad), encargados de
 * tratamiento y transferencias, y oficial de datos personales. El inventario reúne todo para inscribir y actualizar
 * los bancos y avisa de cada integración con datos personales que no figura como encargado o transferencia.
 */
final class ProcessingRegister
{
    public function __construct(private readonly AuditLogger $audit, private readonly Banks $banks) {}

    // ---------- Bancos de datos ----------

    /** @return list<array<string, mixed>> */
    public function banks(): array
    {
        return array_values($this->bankBase()->orderBy('b.name')->get()->map(fn (\stdClass $b): array => $this->presentBank($b))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createBank(array $input): array
    {
        $values = $this->bankValues($input);
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('data_banks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft'] + $values);
            $this->audit->record('privacy.data_bank_created', 'DataBank', $id, null, $values);

            return $id;
        });

        return $this->bank($id);
    }

    /**
     * Editar un banco inscrito lo deja «por actualizar» ante la autoridad.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateBank(string $id, array $input): array
    {
        $b = $this->findBank($id);
        $next = $this->banks->getNextState((string) $b->status, Banks::UPDATE);
        $merged = array_merge(['legal_entity_id' => $b->legal_entity_id, 'name' => $b->name, 'purpose' => $b->purpose,
            'data_categories' => S::fromPg($b->data_categories), 'contains_sensitive' => (bool) $b->contains_sensitive, 'hosting_country' => $b->hosting_country,
            'cross_border_transfer' => (bool) $b->cross_border_transfer, 'security_measures' => $b->security_measures], $input);
        $values = $this->bankValues($merged) + ['status' => $next];
        DB::transaction(function () use ($id, $b, $values): void {
            DB::table('data_banks')->where('id', $id)->update($values);
            $this->audit->record('privacy.data_bank_updated', 'DataBank', $id, ['status' => $b->status, 'name' => $b->name], $values);
        });

        return $this->bank($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function registerBank(string $id, array $input): array
    {
        $b = $this->findBank($id);
        $next = $this->banks->getNextState((string) $b->status, Banks::REGISTER);
        $code = S::text($input, 'registry_code', $b->registry_code === null, 60) ?? $b->registry_code;
        $on = S::dateInput($input, 'registered_on') ?? LocalDate::string();
        DB::transaction(function () use ($id, $b, $next, $code, $on): void {
            DB::table('data_banks')->where('id', $id)->update(['status' => $next, 'registry_code' => $code, 'registered_on' => $on]);
            $this->audit->record('privacy.data_bank_registered', 'DataBank', $id, ['status' => $b->status], ['status' => $next, 'registry_code' => $code, 'registered_on' => $on]);
        });

        return $this->bank($id);
    }

    /** @return array<string, mixed> */
    public function cancelBank(string $id, ?string $reason): array
    {
        $b = $this->findBank($id);
        $next = $this->banks->getNextState((string) $b->status, Banks::CANCEL);
        DB::transaction(function () use ($id, $b, $next, $reason): void {
            DB::table('data_banks')->where('id', $id)->update(['status' => $next]);
            $this->audit->record('privacy.data_bank_cancelled', 'DataBank', $id, ['status' => $b->status], ['status' => $next], $reason);
        });

        return $this->bank($id);
    }

    // ---------- Encargados y transferencias ----------

    /** @return list<array<string, mixed>> */
    public function processors(): array
    {
        return array_values(DB::table('data_processors')->whereNull('deleted_at')->orderBy('name')->get()->map(fn (\stdClass $p): array => $this->presentProcessor($p))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createProcessor(array $input): array
    {
        $values = $this->processorValues($input);
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('data_processors')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $values);
            $this->audit->record('privacy.processor_created', 'DataProcessor', $id, null, $values);

            return $id;
        });

        return $this->presentProcessor($this->findProcessor($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateProcessor(string $id, array $input): array
    {
        $p = $this->findProcessor($id);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.processor_ended'));
        }
        $merged = array_merge(['legal_entity_id' => $p->legal_entity_id, 'name' => $p->name, 'kind' => $p->kind, 'country_code' => $p->country_code,
            'integration_code' => $p->integration_code, 'data_bank_id' => $p->data_bank_id, 'data_categories' => S::fromPg($p->data_categories),
            'guarantees' => $p->guarantees, 'contract_document_id' => $p->contract_document_id], $input);
        $values = $this->processorValues($merged);
        DB::transaction(function () use ($id, $p, $values): void {
            DB::table('data_processors')->where('id', $id)->update($values);
            $this->audit->record('privacy.processor_updated', 'DataProcessor', $id, ['name' => $p->name, 'kind' => $p->kind], $values);
        });

        return $this->presentProcessor($this->findProcessor($id));
    }

    /** @return array<string, mixed> */
    public function endProcessor(string $id): array
    {
        $p = $this->findProcessor($id);
        if ($p->status !== 'active') {
            throw new InvalidTransitionException((string) $p->status, [], (string) trans('privacy.errors.processor_ended'));
        }
        DB::transaction(function () use ($id): void {
            DB::table('data_processors')->where('id', $id)->update(['status' => 'ended']);
            $this->audit->record('privacy.processor_ended', 'DataProcessor', $id, ['status' => 'active'], ['status' => 'ended']);
        });

        return $this->presentProcessor($this->findProcessor($id));
    }

    // ---------- Oficial de datos personales ----------

    /** @return list<array<string, mixed>> */
    public function officers(): array
    {
        return array_values(DB::table('privacy_officers')->whereNull('deleted_at')->orderByRaw('ended_on IS NULL DESC')->orderByDesc('appointed_on')->get()
            ->map(fn (\stdClass $o): array => $this->presentOfficer($o))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function appointOfficer(array $input): array
    {
        $entity = $this->entityInput($input);
        $user = S::uuid($input, 'user_id');
        $u = $user === null ? null : DB::table('users')->where('id', $user)->whereNull('deleted_at')->first();
        if ($user !== null && $u === null) {
            throw Access::invalid('user_id', (string) trans('privacy.errors.user'));
        }
        $email = S::text($input, 'email', $u === null, 200) ?? (string) $u?->email;
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw Access::invalid('email', (string) trans('privacy.errors.invalid', ['field' => 'email']));
        }
        $values = ['legal_entity_id' => $entity, 'user_id' => $user, 'full_name' => (string) S::text($input, 'full_name', true, 200), 'email' => $email,
            'appointed_on' => S::dateInput($input, 'appointed_on') ?? LocalDate::string()];
        $id = DB::transaction(function () use ($values, $entity): string {
            // Una sola designación vigente por ámbito: la anterior termina el día de la nueva.
            $q = DB::table('privacy_officers')->whereNull('deleted_at')->whereNull('ended_on');
            $entity === null ? $q->whereNull('legal_entity_id') : $q->where('legal_entity_id', $entity);
            $q->update(['ended_on' => $values['appointed_on']]);
            $id = (string) DB::table('privacy_officers')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $values);
            $this->audit->record('privacy.officer_appointed', 'PrivacyOfficer', $id, null, $values);

            return $id;
        });

        return $this->presentOfficer($this->findOfficer($id));
    }

    /** @return array<string, mixed> */
    public function endOfficer(string $id, ?string $on): array
    {
        $o = $this->findOfficer($id);
        if ($o->ended_on !== null) {
            throw new InvalidTransitionException('ended', [], (string) trans('privacy.errors.officer_ended'));
        }
        $date = $on ?? LocalDate::string();
        DB::transaction(function () use ($id, $date): void {
            DB::table('privacy_officers')->where('id', $id)->update(['ended_on' => $date]);
            $this->audit->record('privacy.officer_ended', 'PrivacyOfficer', $id, null, ['ended_on' => $date]);
        });

        return $this->presentOfficer($this->findOfficer($id));
    }

    // ---------- Inventario ----------

    /** @return array<string, mixed> */
    public function inventory(): array
    {
        $purposes = DB::table('processing_purposes')->whereNull('deleted_at')->orderBy('name')->get();
        $processors = DB::table('data_processors')->whereNull('deleted_at')->where('status', 'active')->get();
        $banks = array_map(function (array $b) use ($purposes, $processors): array {
            $b['purposes'] = array_values($purposes->where('data_bank_id', $b['id'])->map(fn (\stdClass $p): array => ['code' => $p->code, 'name' => $p->name,
                'legal_basis' => $p->legal_basis, 'data_categories' => S::fromPg($p->data_categories)])->all());
            $b['processors'] = array_values($processors->where('data_bank_id', $b['id'])->map(fn (\stdClass $p): array => ['name' => $p->name, 'kind' => $p->kind,
                'country_code' => $p->country_code])->all());

            return $b;
        }, $this->banks());
        $covered = $processors->pluck('integration_code')->filter()->map(fn ($c): string => (string) $c)->all();
        $warnings = [];
        foreach (DB::table('integrations')->whereNull('deleted_at')->whereIn('status', ['active', 'error', 'paused'])->get(['id', 'connector_code', 'name']) as $i) {
            if (! in_array((string) $i->connector_code, $covered, true)) {
                $warnings[] = ['code' => 'integration_without_processor', 'integration_id' => (string) $i->id, 'connector_code' => $i->connector_code,
                    'name' => $i->name, 'message' => (string) trans('privacy.inventory.integration_without_processor', ['name' => $i->name])];
            }
        }
        foreach ($purposes->whereNull('data_bank_id') as $p) {
            $warnings[] = ['code' => 'purpose_without_bank', 'purpose_code' => $p->code, 'name' => $p->name,
                'message' => (string) trans('privacy.inventory.purpose_without_bank', ['name' => $p->name])];
        }

        return ['generated_at' => now()->toIso8601String(), 'data_banks' => $banks, 'processors' => $this->processors(), 'officers' => $this->officers(),
            'pending_registration' => count(array_filter($banks, fn (array $b): bool => in_array($b['status'], ['draft', 'updated'], true))),
            'warnings' => $warnings];
    }

    // ---------- Internos ----------

    /** @return array<string, mixed> */
    private function bank(string $id): array
    {
        $b = $this->bankBase()->where('b.id', $id)->first();
        if ($b === null) {
            throw Access::notFound();
        }

        return $this->presentBank($b);
    }

    private function bankBase(): Builder
    {
        return DB::table('data_banks AS b')->join('legal_entities AS l', 'l.id', '=', 'b.legal_entity_id')->whereNull('b.deleted_at')
            ->select('b.*', 'l.legal_name');
    }

    private function findBank(string $id): \stdClass
    {
        $b = DB::table('data_banks')->where('id', $id)->whereNull('deleted_at')->first();
        if ($b === null) {
            throw Access::notFound();
        }

        return $b;
    }

    private function findProcessor(string $id): \stdClass
    {
        $p = DB::table('data_processors')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw Access::notFound();
        }

        return $p;
    }

    private function findOfficer(string $id): \stdClass
    {
        $o = DB::table('privacy_officers')->where('id', $id)->whereNull('deleted_at')->first();
        if ($o === null) {
            throw Access::notFound();
        }

        return $o;
    }

    /** @param  array<string, mixed>  $input */
    private function entityInput(array $input, bool $required = false): ?string
    {
        $entity = S::uuid($input, 'legal_entity_id', $required);
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('legal_entity_id', (string) trans('privacy.errors.legal_entity'));
        }

        return $entity;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function bankValues(array $input): array
    {
        return ['legal_entity_id' => $this->entityInput($input, true), 'name' => (string) S::text($input, 'name', true, 200),
            'purpose' => S::text($input, 'purpose', false, 2000), 'data_categories' => S::pgArray(S::list($input, 'data_categories')),
            'contains_sensitive' => S::bool($input, 'contains_sensitive', false), 'hosting_country' => S::text($input, 'hosting_country', false, 2),
            'cross_border_transfer' => S::bool($input, 'cross_border_transfer', false), 'security_measures' => S::text($input, 'security_measures', false, 5000)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function processorValues(array $input): array
    {
        $bank = S::uuid($input, 'data_bank_id');
        if ($bank !== null && ! DB::table('data_banks')->where('id', $bank)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('data_bank_id', (string) trans('privacy.errors.data_bank'));
        }
        $doc = S::uuid($input, 'contract_document_id');
        if ($doc !== null && ! DB::table('documents')->where('id', $doc)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('contract_document_id', (string) trans('privacy.errors.document'));
        }
        $country = S::text($input, 'country_code', false, 2);
        if ($country !== null && ! preg_match('/^[A-Z]{2}$/', $country)) {
            throw Access::invalid('country_code', (string) trans('privacy.errors.invalid', ['field' => 'country_code']));
        }

        return ['legal_entity_id' => $this->entityInput($input), 'name' => (string) S::text($input, 'name', true, 200),
            'kind' => (string) S::choice($input, 'kind', ['processor', 'transfer'], true), 'country_code' => $country,
            'integration_code' => S::text($input, 'integration_code', false, 60), 'data_bank_id' => $bank,
            'data_categories' => S::pgArray(S::list($input, 'data_categories')), 'guarantees' => S::text($input, 'guarantees', false, 2000),
            'contract_document_id' => $doc];
    }

    /** @return array<string, mixed> */
    private function presentBank(\stdClass $b): array
    {
        return ['id' => (string) $b->id, 'legal_entity_id' => (string) $b->legal_entity_id, 'legal_entity_name' => $b->legal_name, 'name' => $b->name,
            'registry_code' => $b->registry_code, 'purpose' => $b->purpose, 'data_categories' => S::fromPg($b->data_categories),
            'contains_sensitive' => (bool) $b->contains_sensitive, 'hosting_country' => $b->hosting_country, 'cross_border_transfer' => (bool) $b->cross_border_transfer,
            'security_measures' => $b->security_measures, 'registered_on' => S::date($b->registered_on), 'status' => $b->status,
            'allowed_actions' => array_values(array_diff($this->banks->allowedActions((string) $b->status), [Banks::UPDATE])),
            'created_at' => S::iso($b->created_at), 'updated_at' => S::iso($b->updated_at)];
    }

    /** @return array<string, mixed> */
    private function presentProcessor(\stdClass $p): array
    {
        return ['id' => (string) $p->id, 'legal_entity_id' => $p->legal_entity_id === null ? null : (string) $p->legal_entity_id, 'name' => $p->name,
            'kind' => $p->kind, 'country_code' => $p->country_code, 'integration_code' => $p->integration_code,
            'data_bank_id' => $p->data_bank_id === null ? null : (string) $p->data_bank_id, 'data_categories' => S::fromPg($p->data_categories),
            'guarantees' => $p->guarantees, 'contract_document_id' => $p->contract_document_id === null ? null : (string) $p->contract_document_id,
            'status' => $p->status, 'allowed_actions' => $p->status === 'active' ? ['end'] : [],
            'created_at' => S::iso($p->created_at), 'updated_at' => S::iso($p->updated_at)];
    }

    /** @return array<string, mixed> */
    private function presentOfficer(\stdClass $o): array
    {
        return ['id' => (string) $o->id, 'legal_entity_id' => $o->legal_entity_id === null ? null : (string) $o->legal_entity_id,
            'user_id' => $o->user_id === null ? null : (string) $o->user_id, 'full_name' => $o->full_name, 'email' => $o->email,
            'appointed_on' => S::date($o->appointed_on), 'ended_on' => S::date($o->ended_on), 'current' => $o->ended_on === null,
            'allowed_actions' => $o->ended_on === null ? ['end'] : [], 'created_at' => S::iso($o->created_at), 'updated_at' => S::iso($o->updated_at)];
    }
}
