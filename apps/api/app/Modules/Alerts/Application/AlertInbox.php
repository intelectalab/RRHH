<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Alerts\Domain\AlertStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ALE-1 · ALE-3 · Bandeja de alertas por alcance y su gestión.
 *  - Cada usuario ve solo las alertas cuyos registros afectados puede ver; de cada alerta, solo esos registros
 *    (RN-ALE-02). Si la regla exige un permiso adicional (p. ej. variación de neto), sin él la alerta no aparece.
 *  - Ninguna alerta se muestra sin su explicación ni sin enlace a sus registros (RN-ALE-01).
 *  - Asignar, posponer (con tope por parámetro, RN-ALE-04), resolver y descartar (con motivo obligatorio) son acciones
 *    auditadas; descartar y resolver emiten su evento. Ninguna acción toca a la persona afectada (RN-ALE-08).
 */
final class AlertInbox
{
    private const MAX_SCAN = 1000;

    private const PAGE = 50;

    public function __construct(
        private readonly DataScope $scope,
        private readonly AlertStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ParameterResolver $parameters,
        private readonly PermissionResolver $resolver,
        private readonly AlertEngine $engine,
    ) {}

    /**
     * @param  array{status?: string|null, severity?: string|null, rule_id?: string|null, assigned_to_me?: bool}  $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(string $userId, EffectivePermissions $permissions, array $filters, int $page = 1): array
    {
        $this->engine->wake();
        $q = DB::table('alerts as a')->join('alert_rules as r', 'r.id', '=', 'a.alert_rule_id')
            ->select(['a.*', 'r.code as rule_code', 'r.explanation_template']);
        $status = $filters['status'] ?? null;
        $status === null ? $q->whereIn('a.status', ['open', 'acknowledged', 'snoozed']) : $q->where('a.status', $status);
        foreach (['severity' => 'a.severity', 'rule_id' => 'a.alert_rule_id'] as $key => $col) {
            if (($filters[$key] ?? null) !== null) {
                $q->where($col, $filters[$key]);
            }
        }
        if (($filters['assigned_to_me'] ?? false) === true) {
            $q->where('a.assigned_to_user_id', $userId);
        }
        $rows = $q->orderByRaw("CASE a.severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")->orderByDesc('a.created_at')
            ->limit(self::MAX_SCAN)->get()->all();
        $visible = $this->visible($rows, $userId, $permissions);
        $total = count($visible);

        return ['data' => array_slice($visible, (max(1, $page) - 1) * self::PAGE, self::PAGE), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId, EffectivePermissions $permissions): array
    {
        $this->engine->wake();

        return $this->visibleOne($id, $userId, $permissions)[1];
    }

    /**
     * @return array<string, mixed>
     */
    public function assign(string $id, string $assigneeId, string $userId, EffectivePermissions $permissions): array
    {
        [$row, $before] = $this->visibleOne($id, $userId, $permissions);
        $next = $this->machine->getNextState((string) $row->status, AlertStateMachine::ASSIGN);
        $assignee = Str::isUuid($assigneeId) ? DB::table('users')->where('id', $assigneeId)->whereNull('deleted_at')->first(['id', 'status']) : null;
        if ($assignee === null || ! $this->resolver->for($assigneeId)->has('alerts.alerts.view')) {
            throw new AyniException('validation_failed', 422, (string) trans('errors.validation_failed'),
                [['field' => 'user_id', 'rule' => 'exists', 'message' => (string) trans('alerts.inbox.assignee_invalid')]]);
        }
        DB::table('alerts')->where('id', $id)->update([
            'status' => $next, 'assigned_to_user_id' => $assigneeId, 'acknowledged_by_user_id' => $userId, 'acknowledged_at' => now(),
            'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
        ]);
        $after = $this->show($id, $userId, $permissions);
        $this->audit->record('alerts.alerts.assign', 'alert', $id, $this->audited($before), $this->audited($after));

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function snooze(string $id, int $days, string $userId, EffectivePermissions $permissions): array
    {
        [$row, $before] = $this->visibleOne($id, $userId, $permissions);
        $next = $this->machine->getNextState((string) $row->status, AlertStateMachine::SNOOZE);
        $max = (int) ($this->parameters->value('alertas.max_posposiciones') ?? 0);
        if ((int) $row->snooze_count >= $max) {
            throw new AyniException('snooze_limit_reached', 409, (string) trans('alerts.inbox.snooze_limit', ['max' => $max]), [], ['max_snoozes' => $max]);
        }
        DB::table('alerts')->where('id', $id)->update([
            'status' => $next, 'snoozed_until' => now()->addDays($days)->startOfDay(), 'snooze_count' => (int) $row->snooze_count + 1,
            'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
        ]);
        $after = $this->show($id, $userId, $permissions);
        $this->audit->record('alerts.alerts.snooze', 'alert', $id, $this->audited($before), $this->audited($after));

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function dismiss(string $id, string $reason, string $userId, EffectivePermissions $permissions): array
    {
        [$row, $before] = $this->visibleOne($id, $userId, $permissions);
        $next = $this->machine->getNextState((string) $row->status, AlertStateMachine::DISMISS);
        DB::transaction(function () use ($id, $row, $next, $reason, $userId): void {
            DB::table('alerts')->where('id', $id)->update([
                'status' => $next, 'dismiss_reason' => $reason, 'dismissed_by_user_id' => $userId, 'dismissed_at' => now(), 'snoozed_until' => null,
                'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
            ]);
            $this->outbox->record(DomainEventTypes::ALERT_DISMISSED, 'alert', $id, ['alert_id' => $id, 'rule_key' => (string) $row->rule_code]);
        });
        $after = $this->presentClosed($id, $userId, $permissions);
        $this->audit->record('alerts.alerts.dismiss', 'alert', $id, $this->audited($before), $this->audited($after), $reason);

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(string $id, ?string $note, string $userId, EffectivePermissions $permissions): array
    {
        [$row, $before] = $this->visibleOne($id, $userId, $permissions);
        $next = $this->machine->getNextState((string) $row->status, AlertStateMachine::RESOLVE);
        DB::transaction(function () use ($id, $row, $next, $note): void {
            $data = is_string($row->data) ? (array) json_decode($row->data, true) : [];
            $data['resolution'] = 'manual';
            if ($note !== null) {
                $data['resolution_note'] = $note;
            }
            DB::table('alerts')->where('id', $id)->update([
                'status' => $next, 'resolved_at' => now(), 'snoozed_until' => null, 'data' => json_encode($data),
                'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
            ]);
            $this->outbox->record(DomainEventTypes::ALERT_RESOLVED, 'alert', $id, ['alert_id' => $id, 'rule_key' => (string) $row->rule_code, 'automatic' => false]);
        });
        $after = $this->presentClosed($id, $userId, $permissions);
        $this->audit->record('alerts.alerts.resolve', 'alert', $id, $this->audited($before), $this->audited($after), $note);

        return $after;
    }

    /**
     * ALE-3 · Retroalimentación de quien recibe la alerta (útil o no, con comentario): ajusta reglas y umbrales.
     *
     * @return array<string, mixed>
     */
    public function feedback(string $id, bool $useful, ?string $comment, string $userId, EffectivePermissions $permissions): array
    {
        $this->visibleOne($id, $userId, $permissions, true);
        DB::table('alerts')->where('id', $id)->update([
            'feedback_useful' => $useful, 'feedback_comment' => $comment, 'feedback_by_user_id' => $userId, 'updated_at' => now(),
        ]);

        return $this->presentClosed($id, $userId, $permissions);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentClosed(string $id, string $userId, EffectivePermissions $permissions): array
    {
        return $this->visibleOne($id, $userId, $permissions, true)[1];
    }

    /**
     * @return array{0: \stdClass, 1: array<string, mixed>}
     */
    private function visibleOne(string $id, string $userId, EffectivePermissions $permissions, bool $anyStatus = true): array
    {
        $row = Str::isUuid($id) ? DB::table('alerts as a')->join('alert_rules as r', 'r.id', '=', 'a.alert_rule_id')
            ->select(['a.*', 'r.code as rule_code', 'r.explanation_template'])->where('a.id', $id)->first() : null;
        $presented = $row === null ? [] : $this->visible([$row], $userId, $permissions);
        if ($row === null || $presented === []) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return [$row, $presented[0]];
    }

    /**
     * Filtra por alcance: de cada alerta quedan solo los registros visibles; sin ninguno, la alerta no se muestra.
     *
     * @param  array<int, \stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function visible(array $rows, string $userId, EffectivePermissions $permissions): array
    {
        $decoded = [];
        $employmentIds = [];
        foreach ($rows as $r) {
            $data = is_string($r->data) ? (array) json_decode($r->data, true) : [];
            $records = is_array($data['records'] ?? null) ? $data['records'] : [];
            $decoded[] = [$r, $data, $records];
            foreach ($records as $rec) {
                if (is_array($rec) && is_string($rec['employment_id'] ?? null)) {
                    $employmentIds[$rec['employment_id']] = true;
                }
            }
        }
        $scope = $this->scope->employmentScope($userId, 'alerts.alerts.view');
        $allowed = null;
        if ($scope !== null) {
            $ids = array_keys($employmentIds);
            $allowed = $ids === [] ? [] : array_fill_keys(DB::table('employments')->whereIn('id', $ids)->whereRaw("id IN ({$scope[0]})", $scope[1])
                ->pluck('id')->map(fn (mixed $v): string => (string) $v)->all(), true);
        }
        $out = [];
        foreach ($decoded as [$r, $data, $records]) {
            $extra = $data['required_permission'] ?? null;
            if (is_string($extra) && ! $permissions->has($extra)) {
                continue;
            }
            $visibleRecords = array_values(array_filter($records, fn (mixed $rec): bool => is_array($rec)
                && ($allowed === null || ! is_string($rec['employment_id'] ?? null) || isset($allowed[$rec['employment_id']]))));
            $explanation = $this->explanation($r, $data);
            if ($visibleRecords === [] || $explanation === '') {
                continue; // RN-ALE-01 · RN-ALE-02.
            }
            $out[] = $this->present($r, $data, $visibleRecords, $explanation, count($records) !== count($visibleRecords));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function explanation(\stdClass $r, array $data): string
    {
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        $text = trim((string) trans((string) $r->explanation_template, $params));

        return $text === '' || $text === $r->explanation_template ? trim((string) $r->explanation) : $text;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<mixed>  $records
     * @return array<string, mixed>
     */
    private function present(\stdClass $r, array $data, array $records, string $explanation, bool $partial): array
    {
        $evaluator = (string) ($data['evaluator'] ?? '');
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        $title = (string) trans("alerts.titles.{$evaluator}", $params);
        $assignee = $r->assigned_to_user_id === null ? null : DB::table('users')->where('id', $r->assigned_to_user_id)->value('display_name');
        $status = (string) $r->status;

        return [
            'id' => (string) $r->id,
            'rule_id' => (string) $r->alert_rule_id,
            'rule_key' => (string) $r->rule_code,
            'title' => $title === "alerts.titles.{$evaluator}" ? (string) $r->title : $title,
            'explanation' => $explanation,
            'factors' => ['items' => is_array($data['factors'] ?? null) ? $data['factors'] : [], 'is_estimate' => (bool) $r->is_estimate],
            'records' => $records,
            'records_partial' => $partial,
            'subject_type' => $r->subject_type,
            'subject_id' => $r->subject_id,
            'severity' => (string) $r->severity,
            'is_estimate' => (bool) $r->is_estimate,
            'assigned_to_user_id' => $r->assigned_to_user_id,
            'assigned_to_name' => is_string($assignee) ? $assignee : null,
            'snoozed_until' => $r->snoozed_until === null ? null : now()->parse((string) $r->snoozed_until)->toIso8601String(),
            'snooze_count' => (int) $r->snooze_count,
            'dismiss_reason' => $r->dismiss_reason,
            'resolution' => $data['resolution'] ?? null,
            'feedback_useful' => $r->feedback_useful === null ? null : (bool) $r->feedback_useful,
            'raised_at' => now()->parse((string) $r->created_at)->toIso8601String(),
            'status' => $status,
            'allowed_actions' => $this->machine->userActions($status),
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    private function audited(array $a): array
    {
        return array_intersect_key($a, array_flip(['status', 'assigned_to_user_id', 'snoozed_until', 'snooze_count', 'dismiss_reason', 'resolution']));
    }
}
