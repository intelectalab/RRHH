<?php

namespace App\Modules\Alerts\Http\Controllers;

use App\Modules\Alerts\Application\AlertEngine;
use App\Modules\Alerts\Application\AlertInbox;
use App\Modules\Alerts\Application\AlertRules;
use App\Modules\Alerts\Application\TurnoverRisk;
use App\Modules\Alerts\Domain\AlertCatalog;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * ALE-1 a ALE-4 · Reglas de alerta, bandeja de alertas por alcance con su gestión y riesgo de rotación explicable.
 */
final class AlertsController
{
    public function __construct(
        private readonly AlertRules $rules,
        private readonly AlertInbox $inbox,
        private readonly AlertEngine $engine,
        private readonly TurnoverRisk $risk,
        private readonly PermissionResolver $resolver,
    ) {}

    public function rulesIndex(Request $request): JsonResponse
    {
        $filter = $this->validate((array) ($request->query('filter') ?? []), ['status' => ['sometimes', Rule::in(['active', 'paused'])]]);
        $status = $filter['status'] ?? null;
        $rows = $this->rules->list(is_string($status) ? $status : null);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows)]]);
    }

    public function rulesShow(string $id): JsonResponse
    {
        return response()->json(['data' => $this->rules->get($id)]);
    }

    public function rulesStore(Request $request): JsonResponse
    {
        $data = $this->validate($request->all(), [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'evaluator' => ['required', Rule::in(array_keys(AlertCatalog::RULES))],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'critical'])],
            'threshold' => ['sometimes'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        /** @var array{name: string, evaluator: string, severity?: string, threshold?: mixed, description?: string|null} $data */
        return response()->json(['data' => $this->rules->create($data, $this->userId($request))], 201);
    }

    public function rulesUpdate(Request $request, string $id): JsonResponse
    {
        $this->rules->row($id);
        $data = $this->validate($request->all(), [
            'name' => ['sometimes', 'string', 'min:3', 'max:120'],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'critical'])],
            'threshold' => ['sometimes'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        /** @var array{name?: string, severity?: string, threshold?: mixed, description?: string|null} $data */
        return response()->json(['data' => $this->rules->update($id, $data, $this->userId($request))]);
    }

    public function rulesPause(string $id): JsonResponse
    {
        return response()->json(['data' => $this->rules->setActive($id, false)]);
    }

    public function rulesResume(string $id): JsonResponse
    {
        return response()->json(['data' => $this->rules->setActive($id, true)]);
    }

    public function evaluate(): JsonResponse
    {
        return response()->json(['data' => $this->engine->evaluate()]);
    }

    public function index(Request $request): JsonResponse
    {
        $filter = $this->validate((array) ($request->query('filter') ?? []), [
            'status' => ['sometimes', Rule::in(['open', 'acknowledged', 'snoozed', 'resolved', 'dismissed', 'expired'])],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'critical'])],
            'rule_id' => ['sometimes', 'uuid'],
            'assigned_to_me' => ['sometimes', Rule::in(['0', '1', 'true', 'false'])],
        ]);
        $page = max(1, (int) $request->query('page', '1'));
        $result = $this->inbox->list($this->userId($request), $this->permissions($request), [
            'status' => isset($filter['status']) ? (string) $filter['status'] : null,
            'severity' => isset($filter['severity']) ? (string) $filter['severity'] : null,
            'rule_id' => isset($filter['rule_id']) ? (string) $filter['rule_id'] : null,
            'assigned_to_me' => in_array($filter['assigned_to_me'] ?? null, ['1', 'true'], true),
        ], $page);

        return response()->json(['data' => $result['data'], 'meta' => ['total' => $result['total'], 'page' => $page]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->inbox->show($id, $this->userId($request), $this->permissions($request))]);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $this->inbox->show($id, $this->userId($request), $this->permissions($request));
        $data = $this->validate($request->all(), ['user_id' => ['required', 'uuid']]);

        return response()->json(['data' => $this->inbox->assign($id, (string) $data['user_id'], $this->userId($request), $this->permissions($request))]);
    }

    public function snooze(Request $request, string $id): JsonResponse
    {
        $this->inbox->show($id, $this->userId($request), $this->permissions($request));
        $data = $this->validate($request->all(), ['days' => ['required', 'integer', 'min:1', 'max:90']]);

        return response()->json(['data' => $this->inbox->snooze($id, (int) $data['days'], $this->userId($request), $this->permissions($request))]);
    }

    public function dismiss(Request $request, string $id): JsonResponse
    {
        $this->inbox->show($id, $this->userId($request), $this->permissions($request));
        $data = $this->validate($request->all(), ['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return response()->json(['data' => $this->inbox->dismiss($id, trim((string) $data['reason']), $this->userId($request), $this->permissions($request))]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $this->inbox->show($id, $this->userId($request), $this->permissions($request));
        $data = $this->validate($request->all(), ['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $note = $data['note'] ?? null;

        return response()->json(['data' => $this->inbox->resolve($id, is_string($note) ? trim($note) : null, $this->userId($request), $this->permissions($request))]);
    }

    public function feedback(Request $request, string $id): JsonResponse
    {
        $this->inbox->show($id, $this->userId($request), $this->permissions($request));
        $data = $this->validate($request->all(), ['useful' => ['required', 'boolean'], 'comment' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $comment = $data['comment'] ?? null;

        return response()->json(['data' => $this->inbox->feedback($id, (bool) $data['useful'], is_string($comment) ? $comment : null, $this->userId($request), $this->permissions($request))]);
    }

    public function turnoverRisk(Request $request): JsonResponse
    {
        $filter = $this->validate((array) ($request->query('filter') ?? []), [
            'org_unit_id' => ['sometimes', 'uuid'], 'employment_id' => ['sometimes', 'uuid'], 'risk_level' => ['sometimes', Rule::in(['low', 'medium', 'high'])],
        ]);
        /** @var array{org_unit_id?: string|null, employment_id?: string|null, risk_level?: string|null} $filter */
        $result = $this->risk->list($this->userId($request), $filter);

        return response()->json($result);
    }

    /**
     * @param  array<mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validate(array $input, array $rules): array
    {
        /** @var array<string, mixed> */
        return Validator::make($input, $rules)->validate();
    }

    private function userId(Request $request): string
    {
        $user = $request->user('ayni');
        abort_if($user === null, 401);

        return (string) $user->getAuthIdentifier();
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : $this->resolver->for($this->userId($request));
    }
}
