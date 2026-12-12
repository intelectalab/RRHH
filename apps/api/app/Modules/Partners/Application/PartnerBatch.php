<?php

namespace App\Modules\Partners\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Partners\PartnerPayrollOperations;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * EST-3 · Procesos de planilla en lote del estudio: estado de la planilla de cada cliente y acciones sobre varios
 * clientes (abrir el periodo del mes, calcular, generar los archivos de declaración). RN-EST-03: cada cliente corre
 * por separado, en su propia organización y transacción; un fallo en uno no afecta a los demás.
 */
final class PartnerBatch
{
    public const ACTIONS = ['open_period', 'calculate', 'generate_files'];

    public function __construct(
        private readonly PartnerFirms $firms,
        private readonly ClientWorkspace $workspace,
        private readonly PartnerPayrollOperations $payroll,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Planilla de cada cliente activo por grupo: periodo, estado y fechas (sin montos, RN-EST-05).
     *
     * @return list<array<string, mixed>>
     */
    public function overview(): array
    {
        $firm = $this->firms->ensureFirm();
        $out = [];
        foreach ($this->firms->links() as $link) {
            if ($link['status'] !== 'active') {
                continue;
            }
            $groups = $this->workspace->read($link['tenant_id'], $firm, fn (): array => $this->payroll->overview());
            $out[] = ['tenant_id' => $link['tenant_id'], 'name' => $link['name'], 'access' => $groups === null ? 'revoked' : 'active', 'groups' => $groups ?? []];
        }

        return $out;
    }

    /**
     * @param  list<string>  $tenantIds
     * @param  array{id: string, name: string, email: string|null}  $firmUser
     * @return array<string, mixed>
     */
    public function run(string $action, array $tenantIds, string $month, array $firmUser): array
    {
        $firm = $this->firms->ensureFirm();
        $links = [];
        foreach ($this->firms->links() as $link) {
            if ($link['status'] === 'active') {
                $links[$link['tenant_id']] = $link;
            }
        }
        $unknown = array_values(array_diff($tenantIds, array_keys($links)));
        if ($unknown !== []) {
            throw new AyniException('validation_failed', 422, (string) trans('partners.batch.unknown_clients'),
                [['field' => 'tenant_ids', 'rule' => 'in', 'message' => (string) trans('partners.batch.unknown_clients')]]);
        }

        $results = [];
        foreach (array_values(array_unique($tenantIds)) as $tenantId) {
            $results[] = $this->runOne($action, $tenantId, $links[$tenantId]['name'], $month, $firm, $firmUser);
        }
        $ok = count(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = count($results) - $ok;

        $id = (string) DB::table('partner_batch_runs')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'action' => $action, 'requested_by_user_id' => $firmUser['id'],
            'params' => json_encode(['month' => $month, 'tenant_ids' => array_values(array_unique($tenantIds))], JSON_THROW_ON_ERROR),
            'results' => json_encode($results, JSON_THROW_ON_ERROR), 'succeeded' => $ok, 'failed' => $failed,
        ]);
        $this->audit->record('partner.batch_executed', 'partner_batch_run', $id, null, ['action' => $action, 'month' => $month, 'succeeded' => $ok, 'failed' => $failed]);
        $this->outbox->record(DomainEventTypes::PARTNER_BATCH_EXECUTED, 'partner_batch_run', $id, ['batch_run_id' => $id, 'action' => $action, 'succeeded' => $ok, 'failed' => $failed]);

        return $this->present((object) ['id' => $id, 'action' => $action, 'params' => ['month' => $month], 'results' => $results,
            'succeeded' => $ok, 'failed' => $failed, 'created_at' => now()->toIso8601String(), 'requested_by_user_id' => $firmUser['id']]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        return array_values(DB::table('partner_batch_runs')->orderByDesc('created_at')->limit(50)->get()
            ->map(fn ($r): array => $this->present($r))->all());
    }

    /**
     * @param  array{id: string, name: string, email: string|null}  $firmUser
     * @return array{tenant_id: string, name: string, ok: bool, done: int, skipped: int, messages: list<string>}
     */
    private function runOne(string $action, string $tenantId, string $name, string $month, string $firm, array $firmUser): array
    {
        try {
            $r = DB::transaction(fn (): array => $this->workspace->asDelegate($tenantId, $firm, $firmUser, fn (string $userId): array => match ($action) {
                'open_period' => $this->payroll->openMonth($month, $userId),
                'calculate' => $this->payroll->calculateMonth($month, $userId),
                default => $this->payroll->generateMonthFiles($month, $userId),
            }));

            return ['tenant_id' => $tenantId, 'name' => $name, 'ok' => $r['messages'] === [], 'done' => $r['done'], 'skipped' => $r['skipped'], 'messages' => $r['messages']];
        } catch (AyniException $e) {
            return ['tenant_id' => $tenantId, 'name' => $name, 'ok' => false, 'done' => 0, 'skipped' => 0, 'messages' => [$e->getMessage()]];
        } catch (Throwable $e) {
            report($e);

            return ['tenant_id' => $tenantId, 'name' => $name, 'ok' => false, 'done' => 0, 'skipped' => 0, 'messages' => [(string) trans('partners.batch.step_failed')]];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $decode = fn (mixed $v): mixed => is_string($v) ? json_decode($v, true) : $v;

        return ['id' => (string) $r->id, 'action' => (string) $r->action, 'params' => $decode($r->params), 'results' => $decode($r->results) ?? [],
            'succeeded' => (int) $r->succeeded, 'failed' => (int) $r->failed, 'requested_by_user_id' => (string) $r->requested_by_user_id,
            'created_at' => (string) $r->created_at];
    }
}
