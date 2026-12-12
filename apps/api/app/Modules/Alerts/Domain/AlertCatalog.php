<?php

namespace App\Modules\Alerts\Domain;

/**
 * ALE-2 · Catálogo inicial de reglas de alerta. Cada regla trae su evaluador, el módulo que la origina, su severidad
 * por defecto y el parámetro con vigencia que fija su umbral (RN-ALE-07): ningún umbral vive en el código.
 *  - is_estimate: la regla proviene de una comparación estadística (anomalía) y se rotula como estimación (RN-ALE-06).
 *  - permission: permiso adicional para ver la alerta además de alerts.alerts.view (p. ej. variaciones de neto).
 * IAR-7 · Las tres anomalías operativas (planilla, ausentismo y gastos) son sugerencias de revisión para una persona.
 */
final class AlertCatalog
{
    /**
     * @var array<string, array{module: string, severity: string, threshold: string|null, estimate: bool, permission: string|null}>
     */
    public const RULES = [
        'contracts_expiring' => ['module' => 'core', 'severity' => 'warning', 'threshold' => 'contratos.alerta_vencimiento_dias', 'estimate' => false, 'permission' => null],
        'vacation_accumulated' => ['module' => 'time_off', 'severity' => 'warning', 'threshold' => 'vacaciones.alerta_acumulacion_dias', 'estimate' => false, 'permission' => null],
        'mandatory_courses_overdue' => ['module' => 'learning', 'severity' => 'warning', 'threshold' => null, 'estimate' => false, 'permission' => null],
        'documents_pending_signature' => ['module' => 'core', 'severity' => 'info', 'threshold' => 'alertas.firma_pendiente_dias', 'estimate' => false, 'permission' => null],
        'reviews_overdue' => ['module' => 'performance', 'severity' => 'warning', 'threshold' => null, 'estimate' => false, 'permission' => null],
        'turnover_increase' => ['module' => 'analytics', 'severity' => 'critical', 'threshold' => 'alertas.rotacion_aumento_pct', 'estimate' => false, 'permission' => null],
        'payroll_net_variation' => ['module' => 'payroll', 'severity' => 'warning', 'threshold' => 'nomina.variacion_neto_alerta_pct', 'estimate' => true, 'permission' => 'people.employments.salary.view'],
        'absence_spike' => ['module' => 'time_off', 'severity' => 'info', 'threshold' => 'alertas.ausentismo_aumento_pct', 'estimate' => true, 'permission' => null],
        'expense_spike' => ['module' => 'expenses', 'severity' => 'info', 'threshold' => 'alertas.gastos_aumento_pct', 'estimate' => true, 'permission' => null],
    ];

    public static function has(string $evaluator): bool
    {
        return isset(self::RULES[$evaluator]);
    }
}
