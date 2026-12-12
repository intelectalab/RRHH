<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Alerts\Domain\AlertCatalog;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ALE-1 · ALE-2 · Reglas de alerta de la organización. Las del catálogo se registran solas la primera vez que se
 * consultan (una por código, activas); la organización puede pausarlas, reanudarlas, cambiar su severidad y su umbral,
 * y crear reglas propias a partir de un evaluador del catálogo con un umbral propio.
 *  - El umbral de una regla del catálogo es su parámetro con vigencia (RN-ALE-07): cambiarlo cierra el valor vigente
 *    y abre otro desde hoy, con auditoría (ParameterResolver).
 *  - El umbral de una regla propia vive en su condición (condition.threshold).
 */
final class AlertRules
{
    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
    ) {}

    public function ensureSeeded(): void
    {
        $tenant = TenancyScope::requireTenant();
        $existing = DB::table('alert_rules')->whereIn('code', array_keys(AlertCatalog::RULES))->pluck('code')->all();
        foreach (AlertCatalog::RULES as $code => $def) {
            if (in_array($code, $existing, true)) {
                continue;
            }
            DB::table('alert_rules')->insertOrIgnore([
                'tenant_id' => $tenant, 'code' => $code, 'name' => (string) trans("alerts.rules.{$code}.name", [], 'es'),
                'module_code' => $def['module'], 'description' => (string) trans("alerts.rules.{$code}.description", [], 'es'),
                'condition' => json_encode(['evaluator' => $code]), 'threshold_parameter_code' => $def['threshold'],
                'severity' => $def['severity'], 'audience' => json_encode(['permission' => 'alerts.alerts.view', 'extra_permission' => $def['permission']]),
                'is_system' => true, 'is_active' => true, 'explanation_template' => "alerts.explanations.{$code}",
                'is_estimate' => $def['estimate'], 'evaluator' => $code,
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $status = null): array
    {
        $this->ensureSeeded();
        $q = DB::table('alert_rules')->whereNull('deleted_at');
        if ($status !== null) {
            $q->where('is_active', $status === 'active');
        }

        return array_values(array_map(fn (\stdClass $r): array => $this->present($r), $q->orderByDesc('is_system')->orderBy('code')->get()->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        return $this->present($this->row($id));
    }

    /**
     * @param  array{name: string, evaluator: string, severity?: string, threshold?: mixed, description?: string|null}  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $actorId): array
    {
        $this->ensureSeeded();
        $def = AlertCatalog::RULES[$input['evaluator']];
        $threshold = array_key_exists('threshold', $input) ? $this->validThreshold($def['threshold'], $input['threshold'])
            : ($def['threshold'] === null ? null : $this->parameters->value($def['threshold']));
        $id = (string) DB::table('alert_rules')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'code' => 'custom_'.Str::lower(Str::random(10)), 'name' => $input['name'],
            'module_code' => $def['module'], 'description' => $input['description'] ?? null,
            'condition' => json_encode(['evaluator' => $input['evaluator'], 'threshold' => $threshold]), 'threshold_parameter_code' => null,
            'severity' => $input['severity'] ?? $def['severity'], 'audience' => json_encode(['permission' => 'alerts.alerts.view', 'extra_permission' => $def['permission']]),
            'is_system' => false, 'is_active' => true, 'explanation_template' => "alerts.explanations.{$input['evaluator']}",
            'is_estimate' => $def['estimate'], 'evaluator' => $input['evaluator'],
        ], 'id');
        $after = $this->get($id);
        $this->audit->record('alerts.rules.create', 'alert_rule', $id, null, $after);

        return $after;
    }

    /**
     * @param  array{name?: string, severity?: string, threshold?: mixed, description?: string|null}  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $actorId): array
    {
        $row = $this->row($id);
        $before = $this->present($row);
        $values = ['updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')];
        if (isset($input['severity'])) {
            $values['severity'] = $input['severity'];
        }
        if (! (bool) $row->is_system && isset($input['name'])) {
            $values['name'] = $input['name'];
        }
        if (! (bool) $row->is_system && array_key_exists('description', $input)) {
            $values['description'] = $input['description'];
        }
        DB::transaction(function () use ($row, $input, &$values): void {
            if (array_key_exists('threshold', $input)) {
                $evaluator = (string) ($row->evaluator ?? '');
                $code = AlertCatalog::RULES[$evaluator]['threshold'] ?? null;
                if ($code === null) {
                    throw ValidationException::withMessages(['threshold' => [(string) trans('alerts.rules_errors.no_threshold')]]);
                }
                $value = $this->validThreshold($code, $input['threshold']);
                if ((bool) $row->is_system) {
                    $this->parameters->set($code, $value, 'organization', null, null, (string) trans('alerts.rules_errors.threshold_reason', [], 'es'));
                } else {
                    $condition = $this->condition($row);
                    $condition['threshold'] = $value;
                    $values['condition'] = json_encode($condition);
                }
            }
            DB::table('alert_rules')->where('id', $row->id)->update($values);
        });
        $after = $this->get($id);
        $this->audit->record('alerts.rules.update', 'alert_rule', $id, $before, $after);

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function setActive(string $id, bool $active): array
    {
        $row = $this->row($id);
        if ((bool) $row->is_active === $active) {
            throw new InvalidTransitionException($active ? 'active' : 'paused', [$active ? 'pause' : 'resume']);
        }
        $before = $this->present($row);
        DB::table('alert_rules')->where('id', $id)->update(['is_active' => $active, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
        $after = $this->get($id);
        $this->audit->record($active ? 'alerts.rules.resume' : 'alerts.rules.pause', 'alert_rule', $id, $before, $after);

        return $after;
    }

    public function threshold(\stdClass $rule): mixed
    {
        $evaluator = (string) ($rule->evaluator ?? '');
        $code = AlertCatalog::RULES[$evaluator]['threshold'] ?? null;
        if ($code === null) {
            return null;
        }

        return (bool) $rule->is_system ? $this->parameters->value($code) : ($this->condition($rule)['threshold'] ?? $this->parameters->value($code));
    }

    public function row(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('alert_rules')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $r): array
    {
        $code = (string) $r->code;
        $evaluator = (string) ($r->evaluator ?? '');
        $system = (bool) $r->is_system;
        $active = (bool) $r->is_active;

        return [
            'id' => (string) $r->id,
            'key' => $code,
            'name' => $system ? (string) trans("alerts.rules.{$code}.name") : (string) $r->name,
            'description' => $system ? (string) trans("alerts.rules.{$code}.description") : $r->description,
            'evaluator' => $evaluator,
            'module_code' => $r->module_code,
            'severity' => (string) $r->severity,
            'threshold_parameter_code' => AlertCatalog::RULES[$evaluator]['threshold'] ?? null,
            'threshold' => ($t = $this->threshold($r)) === null ? null : ['value' => $t],
            'params' => $this->condition($r),
            'audience' => is_string($r->audience) ? (array) json_decode($r->audience, true) : [],
            'is_system' => $system,
            'is_estimate' => (bool) $r->is_estimate,
            'status' => $active ? 'active' : 'paused',
            'last_evaluated_at' => $r->last_evaluated_at === null ? null : now()->parse((string) $r->last_evaluated_at)->toIso8601String(),
            'allowed_actions' => [$active ? 'pause' : 'resume'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function condition(\stdClass $r): array
    {
        $c = is_string($r->condition) ? json_decode($r->condition, true) : null;

        return is_array($c) ? $c : [];
    }

    private function validThreshold(?string $parameterCode, mixed $value): mixed
    {
        if ($parameterCode === null) {
            throw ValidationException::withMessages(['threshold' => [(string) trans('alerts.rules_errors.no_threshold')]]);
        }
        $type = (string) DB::table('parameter_definitions')->where('code', $parameterCode)->value('data_type');
        $ok = match ($type) {
            'list' => is_array($value) && $value !== [] && count($value) <= 10 && array_filter($value, fn (mixed $v): bool => ! is_int($v) || $v < 1 || $v > 365) === [],
            'integer' => is_int($value) && $value >= 1 && $value <= 1000,
            default => is_numeric($value) && (float) $value > 0 && (float) $value <= 1000,
        };
        if (! $ok) {
            throw ValidationException::withMessages(['threshold' => [(string) trans('alerts.rules_errors.invalid_threshold')]]);
        }

        return $type === 'list' ? array_values(array_map('intval', (array) $value)) : $value;
    }
}
