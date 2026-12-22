<?php

namespace App\Modules\Partners\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Identity\DelegatedAccounts;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * EST-2 · Acceso del estudio visto desde la organización cliente: el administrador lo otorga a un estudio (por su
 * RUC) con un rol y, si quiere, solo sobre una empresa; ve quiénes del estudio entraron y cuándo; y lo revoca.
 * RN-EST-02: revocar termina el acceso de inmediato (cuentas desactivadas, sesiones y enlaces cerrados) y los datos
 * se quedan en el cliente. RN-EST-07: un estudio sin cupo no puede vincular otro cliente.
 */
final class PartnerAccess
{
    /** EST-5 · Rol predefinido de la empresa cliente del estudio (portal: novedades, aprobación y boletas). */
    public const CLIENT_ROLE = 'estudio_cliente';

    /** @var list<string> */
    public const CLIENT_ROLE_PERMISSIONS = [
        'payroll.periods.view', 'payroll.incidents.view', 'payroll.incidents.create', 'payroll.incidents.update',
        'payroll.payslips.view', 'payroll.payslips.bulk_download', 'partner.portal.approve_payroll',
    ];

    public function __construct(
        private readonly DelegatedAccounts $accounts,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_values(DB::table('partner_access_grants as g')->leftJoin('roles as r', 'r.id', '=', 'g.role_id')
            ->leftJoin('legal_entities as e', 'e.id', '=', 'g.legal_entity_id')
            ->orderByRaw('g.revoked_at IS NOT NULL')->orderByDesc('g.granted_at')
            ->get(['g.*', 'r.name as role_name', 'e.legal_name as legal_entity_name'])
            ->map(fn ($g): array => $this->present($g))->all());
    }

    /**
     * @param  array{firm_tax_id: string, role_id: string, legal_entity_id?: string|null}  $input
     * @return array<string, mixed>
     */
    public function grant(array $input, string $userId): array
    {
        if (! DB::table('roles')->where('id', $input['role_id'])->whereNull('deleted_at')->exists()) {
            throw $this->invalid('role_id', 'partners.unknown_role');
        }
        $entity = $input['legal_entity_id'] ?? null;
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw $this->invalid('legal_entity_id', 'partners.unknown_entity');
        }

        return DB::transaction(function () use ($input, $entity, $userId): array {
            try {
                $row = DB::selectOne('SELECT partner_link_firm(?, ?) AS firm', [$input['firm_tax_id'], LocalDate::string()]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'partner_client_limit')) {
                    throw new AyniException('partner_client_limit', 409, (string) trans('partners.client_limit'));
                }
                throw $e;
            }
            $firm = is_string($row?->firm) ? json_decode($row->firm, true) : null;
            if (! is_array($firm)) {
                throw $this->invalid('firm_tax_id', 'partners.unknown_firm');
            }
            $active = DB::table('partner_access_grants')->where('partner_firm_id', $firm['firm_id'])->whereNull('revoked_at')->exists();
            if ($active) {
                throw new AyniException('conflict', 409, (string) trans('partners.already_granted'));
            }
            $this->accounts->ensureRole(self::CLIENT_ROLE, (string) trans('partners.client_role.name'), (string) trans('partners.client_role.description'), self::CLIENT_ROLE_PERMISSIONS);
            $id = (string) DB::table('partner_access_grants')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'partner_firm_id' => $firm['firm_id'], 'role_id' => $input['role_id'],
                'legal_entity_id' => $entity, 'granted_by_user_id' => $userId, 'granted_at' => now(), 'firm_name' => mb_substr((string) $firm['name'], 0, 200),
            ]);
            $this->audit->record('partner.access_granted', 'partner_access_grant', $id, null, [
                'partner_firm_id' => $firm['firm_id'], 'firm_name' => $firm['name'], 'role_id' => $input['role_id'], 'legal_entity_id' => $entity,
            ]);
            $this->outbox->record(DomainEventTypes::PARTNER_CLIENT_LINKED, 'partner_access_grant', $id, ['partner_firm_id' => $firm['firm_id'], 'grant_id' => $id, 'role_id' => $input['role_id']]);

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(string $id, string $userId): array
    {
        $grant = DB::table('partner_access_grants')->where('id', $id)->first();
        if ($grant === null) {
            throw new AyniException('not_found', 404);
        }
        if ($grant->revoked_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('partners.already_revoked'));
        }

        return DB::transaction(function () use ($grant, $userId): array {
            DB::table('partner_access_grants')->where('id', $grant->id)->update(['revoked_at' => now(), 'revoked_by_user_id' => $userId, 'updated_at' => now()]);
            foreach (DB::table('partner_delegated_users')->where('partner_access_grant_id', $grant->id)->pluck('user_id') as $delegate) {
                $this->accounts->disable((string) $delegate);
            }
            DB::table('partner_sessions')->where('partner_access_grant_id', $grant->id)->whereIn('status', ['pending', 'active'])
                ->update(['status' => 'ended', 'entry_token_hash' => null, 'updated_at' => now()]);
            if (! DB::table('partner_access_grants')->where('partner_firm_id', $grant->partner_firm_id)->whereNull('revoked_at')->exists()) {
                DB::select('SELECT partner_unlink_firm(?, ?)', [$grant->partner_firm_id, LocalDate::string()]);
            }
            $this->audit->record('partner.access_revoked', 'partner_access_grant', (string) $grant->id, ['revoked_at' => null], ['revoked_at' => now()->toIso8601String(), 'firm_name' => $grant->firm_name]);
            $this->outbox->record(DomainEventTypes::PARTNER_DELEGATION_REVOKED, 'partner_access_grant', (string) $grant->id, ['partner_firm_id' => (string) $grant->partner_firm_id, 'grant_id' => (string) $grant->id]);

            return $this->show((string) $grant->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $g = DB::table('partner_access_grants as g')->leftJoin('roles as r', 'r.id', '=', 'g.role_id')
            ->leftJoin('legal_entities as e', 'e.id', '=', 'g.legal_entity_id')->where('g.id', $id)
            ->first(['g.*', 'r.name as role_name', 'e.legal_name as legal_entity_name']);
        if ($g === null) {
            throw new AyniException('not_found', 404);
        }

        return $this->present($g);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $g): array
    {
        $people = DB::table('partner_delegated_users as d')->where('d.partner_access_grant_id', $g->id)->orderBy('d.firm_user_name')
            ->get(['d.user_id', 'd.firm_user_name', 'd.firm_user_email'])
            ->map(fn ($d): array => [
                'user_id' => (string) $d->user_id, 'name' => (string) $d->firm_user_name, 'email' => $d->firm_user_email,
                'last_entry_at' => DB::table('partner_sessions')->where('partner_access_grant_id', $g->id)->where('user_id', $d->user_id)
                    ->whereNotNull('entry_used_at')->max('entry_used_at'),
            ])->all();

        return [
            'id' => (string) $g->id, 'partner_firm_id' => (string) $g->partner_firm_id, 'firm_name' => (string) $g->firm_name,
            'role_id' => (string) $g->role_id, 'role_name' => $g->role_name, 'legal_entity_id' => $g->legal_entity_id,
            'legal_entity_name' => $g->legal_entity_name, 'granted_by_user_id' => (string) $g->granted_by_user_id,
            'granted_at' => (string) $g->granted_at, 'revoked_at' => $g->revoked_at, 'status' => $g->revoked_at === null ? 'active' : 'revoked',
            'people' => $people,
        ];
    }

    private function invalid(string $field, string $key): AyniException
    {
        $message = (string) trans($key);

        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'exists', 'message' => $message]]);
    }
}
