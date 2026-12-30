<?php

namespace App\Modules\Partners\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Partners\ClientApprovalGate;
use App\Shared\Security\PartnerContext;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * EST-5 · Portal de la empresa cliente del estudio: ve sus periodos de planilla con el estado de su aprobación y
 * aprueba o devuelve la planilla que preparó el estudio. La aprobación queda registrada (solo inserción) y, con el
 * parámetro estudio.aprobacion_cliente_obligatoria, el periodo no se cierra sin ella. RN-EST-04: aprueba una persona
 * distinta de quien calculó, y nunca una cuenta del estudio.
 */
final class ClientPortal implements ClientApprovalGate
{
    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly PartnerContext $partners,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function periods(): array
    {
        return array_values(DB::table('payroll_periods as p')->join('payroll_groups as g', 'g.id', '=', 'p.payroll_group_id')
            ->whereNull('g.deleted_at')->orderByDesc('p.period_year')->orderByDesc('p.period_number')->limit(24)
            ->get(['p.id', 'p.period_year', 'p.period_number', 'p.kind', 'p.status', 'p.starts_on', 'p.ends_on', 'p.payment_date', 'g.name as group_name'])
            ->map(fn ($p): array => [
                'id' => (string) $p->id, 'period' => sprintf('%04d-%02d', $p->period_year, $p->period_number), 'kind' => (string) $p->kind,
                'status' => (string) $p->status, 'group_name' => (string) $p->group_name, 'starts_on' => (string) $p->starts_on,
                'ends_on' => (string) $p->ends_on, 'payment_date' => $p->payment_date, 'approval' => $this->latest((string) $p->id),
            ])->all());
    }

    /** P-23 · ¿Hay hoy un estudio con acceso vigente que prepare la planilla? */
    public function hasActiveFirm(): bool
    {
        return DB::table('partner_access_grants')->whereNull('revoked_at')->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function decide(string $periodId, string $decision, ?string $comment, string $userId): array
    {
        $period = DB::table('payroll_periods')->where('id', $periodId)->first(['id', 'status']);
        if ($period === null) {
            throw new AyniException('not_found', 404);
        }
        if (! in_array($period->status, ['calculated', 'in_review', 'approved'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('partners.portal.not_ready'));
        }
        if ($this->partners->isDelegate($userId) || $this->calculatedBy($periodId) === $userId) {
            throw new AyniException('segregation_of_duties', 409, (string) trans('partners.portal.segregation'));
        }
        if ($decision === 'rejected' && ($comment === null || trim($comment) === '')) {
            throw new AyniException('validation_failed', 422, (string) trans('partners.portal.comment_required'),
                [['field' => 'comment', 'rule' => 'required', 'message' => (string) trans('partners.portal.comment_required')]]);
        }
        $id = DB::transaction(function () use ($periodId, $decision, $comment, $userId): string {
            $id = (string) DB::table('partner_payroll_approvals')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'payroll_period_id' => $periodId, 'decision' => $decision,
                'decided_by_user_id' => $userId, 'comment' => $comment, 'decided_at' => now(),
            ]);
            $this->audit->record('partner.payroll_'.$decision, 'payroll_period', $periodId, null, ['decision' => $decision, 'comment' => $comment, 'approval_id' => $id]);

            return $id;
        });

        return ['id' => $id, 'payroll_period_id' => $periodId] + (array) $this->latest($periodId);
    }

    /** El periodo existe en la organización activa (si no, 404 antes de validar el cuerpo). */
    public function exists(string $periodId): bool
    {
        return DB::table('payroll_periods')->where('id', $periodId)->exists();
    }

    public function blocksClose(string $payrollPeriodId): bool
    {
        if (! DB::table('partner_access_grants')->whereNull('revoked_at')->exists()) {
            return false;
        }
        if ($this->parameters->value('estudio.aprobacion_cliente_obligatoria') === false) {
            return false;
        }

        return ($this->latest($payrollPeriodId)['decision'] ?? null) !== 'approved';
    }

    /**
     * @return array{decision: string, comment: string|null, decided_by_user_id: string, decided_at: string}|null
     */
    private function latest(string $periodId): ?array
    {
        $a = DB::table('partner_payroll_approvals')->where('payroll_period_id', $periodId)->orderByDesc('decided_at')->orderByDesc('id')
            ->first(['decision', 'comment', 'decided_by_user_id', 'decided_at']);

        return $a === null ? null : ['decision' => (string) $a->decision, 'comment' => $a->comment, 'decided_by_user_id' => (string) $a->decided_by_user_id, 'decided_at' => (string) $a->decided_at];
    }

    private function calculatedBy(string $periodId): ?string
    {
        $by = DB::table('payroll_runs')->where('payroll_period_id', $periodId)->whereIn('kind', ['calculation', 'recalculation'])
            ->orderByDesc('run_number')->value('requested_by_user_id');

        return $by === null ? null : (string) $by;
    }
}
