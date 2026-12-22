<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Alerts\Domain\AlertCatalog;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * ALE-1 · Motor de alertas. Evalúa cada regla activa (de un módulo contratado) y concilia sus casos con las alertas:
 *  - Una alerta por regla y sujeto (dedupe_key). Mientras siga activa, el motor la actualiza y no crea otra (RN-ALE-05);
 *    si la causa no cambió, no se toca.
 *  - Una alerta descartada o resuelta por una persona no se repite mientras su causa siga igual (ALE-1); si la causa
 *    cambia, se levanta una nueva.
 *  - Si un caso desaparece, su alerta pasa a resuelta automáticamente (RN-ALE-03).
 *  - Las pospuestas cuya fecha llegó vuelven a abiertas (RN-ALE-04).
 *  - La explicación se arma con la plantilla de la regla y sus datos, nunca con IA (ALE-3); sin explicación no hay
 *    alerta (RN-ALE-01, además de la restricción CHECK de la tabla).
 * Cada alerta nueva o resuelta emite su evento por el outbox en la misma transacción.
 */
final class AlertEngine
{
    public function __construct(
        private readonly AlertRules $rules,
        private readonly AlertEvaluators $evaluators,
        private readonly OutboxService $outbox,
        private readonly ModuleGate $modules,
    ) {}

    /**
     * @return array{rules: int, raised: int, updated: int, resolved: int, woken: int}
     */
    public function evaluate(?string $today = null): array
    {
        $today ??= LocalDate::string();
        $this->rules->ensureSeeded();
        $totals = ['rules' => 0, 'raised' => 0, 'updated' => 0, 'resolved' => 0, 'woken' => $this->wake()];
        $rules = DB::table('alert_rules')->whereNull('deleted_at')->where('is_active', true)->orderBy('code')->get();
        foreach ($rules as $rule) {
            $evaluator = (string) ($rule->evaluator ?? '');
            if (! AlertCatalog::has($evaluator) || ($rule->module_code !== null && ! $this->modules->isEnabled((string) $rule->module_code))) {
                continue;
            }
            $totals['rules']++;
            $candidates = $this->evaluators->run($evaluator, $this->rules->threshold($rule), $today);
            $counts = DB::transaction(fn (): array => $this->reconcile($rule, $evaluator, $candidates));
            foreach ($counts as $k => $n) {
                $totals[$k] += $n;
            }
            DB::table('alert_rules')->where('id', $rule->id)->update(['last_evaluated_at' => now()]);
        }

        return $totals;
    }

    /**
     * Las alertas pospuestas cuya fecha llegó vuelven a abiertas.
     */
    public function wake(): int
    {
        return DB::table('alerts')->where('status', 'snoozed')->where('snoozed_until', '<=', now())
            ->update(['status' => 'open', 'snoozed_until' => null, 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{raised: int, updated: int, resolved: int}
     */
    private function reconcile(\stdClass $rule, string $evaluator, array $candidates): array
    {
        $counts = ['raised' => 0, 'updated' => 0, 'resolved' => 0];
        $seen = [];
        $def = AlertCatalog::RULES[$evaluator];
        foreach ($candidates as $c) {
            $key = $rule->id.':'.$c['subject_type'].':'.$c['subject_id'];
            $seen[] = $key;
            $hash = hash('sha256', (string) $c['cause']);
            /** @var array<string, string|int> $params */
            $params = $c['params'];
            $explanation = trim((string) trans((string) $rule->explanation_template, $params, $this->locale()));
            if ($explanation === '' || $explanation === $rule->explanation_template) {
                continue; // RN-ALE-01: sin explicación no se levanta.
            }
            $title = (string) trans("alerts.titles.{$evaluator}", $params, $this->locale());
            $data = json_encode([
                'evaluator' => $evaluator, 'params' => $params, 'records' => $c['records'], 'factors' => $c['factors'],
                'required_permission' => $def['permission'],
            ]);
            $active = DB::table('alerts')->where('dedupe_key', $key)->whereIn('status', ['open', 'acknowledged', 'snoozed'])->first();
            if ($active !== null) {
                if ($active->cause_hash !== $hash) {
                    DB::table('alerts')->where('id', $active->id)->update([
                        'title' => $title, 'explanation' => $explanation, 'data' => $data, 'cause_hash' => $hash, 'severity' => $rule->severity,
                        'last_evaluated_at' => now(), 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
                    ]);
                    $counts['updated']++;
                } else {
                    DB::table('alerts')->where('id', $active->id)->update(['last_evaluated_at' => now()]);
                }

                continue;
            }
            $last = DB::table('alerts')->where('dedupe_key', $key)->orderByDesc('created_at')->first();
            if ($last !== null && $last->cause_hash === $hash && ($last->status === 'dismissed' || ($last->status === 'resolved' && ! $this->autoResolved($last)))) {
                continue; // Una persona ya la cerró y la causa sigue igual: no se repite.
            }
            $id = (string) DB::table('alerts')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'alert_rule_id' => $rule->id, 'title' => $title, 'explanation' => $explanation,
                'severity' => $rule->severity, 'subject_type' => $c['subject_type'], 'subject_id' => $c['subject_id'],
                'legal_entity_id' => $c['legal_entity_id'], 'org_unit_id' => $c['org_unit_id'], 'data' => $data, 'status' => 'open',
                'dedupe_key' => $key, 'cause_hash' => $hash, 'is_estimate' => (bool) $rule->is_estimate, 'last_evaluated_at' => now(),
            ], 'id');
            $this->outbox->record(DomainEventTypes::ALERT_RAISED, 'alert', $id, [
                'alert_id' => $id, 'rule_key' => (string) $rule->code, 'severity' => (string) $rule->severity, 'subject_type' => (string) $c['subject_type'],
            ]);
            $counts['raised']++;
        }

        $stale = DB::table('alerts')->where('alert_rule_id', $rule->id)->whereIn('status', ['open', 'acknowledged', 'snoozed'])
            ->when($seen !== [], fn ($q) => $q->whereNotIn('dedupe_key', $seen))->get(['id', 'data']);
        foreach ($stale as $s) {
            $data = is_string($s->data) ? (array) json_decode($s->data, true) : [];
            $data['resolution'] = 'automatic';
            DB::table('alerts')->where('id', $s->id)->update([
                'status' => 'resolved', 'resolved_at' => now(), 'snoozed_until' => null, 'data' => json_encode($data),
                'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
            ]);
            $this->outbox->record(DomainEventTypes::ALERT_RESOLVED, 'alert', (string) $s->id, ['alert_id' => (string) $s->id, 'rule_key' => (string) $rule->code, 'automatic' => true]);
            $counts['resolved']++;
        }

        return $counts;
    }

    private function autoResolved(\stdClass $alert): bool
    {
        $data = is_string($alert->data) ? (array) json_decode($alert->data, true) : [];

        return ($data['resolution'] ?? null) === 'automatic';
    }

    private function locale(): string
    {
        // El texto guardado es un respaldo; cada usuario lo lee en su idioma al consultar la alerta.
        $locale = (string) config('app.locale', 'es');

        return in_array($locale, ['es', 'en', 'pt'], true) ? $locale : 'es';
    }
}
