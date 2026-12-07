<?php

/**
 * Tipos de trámite que piden aprobación. Cada módulo registra el suyo al implementarse.
 *  - bulk_safe: se puede aprobar en masa desde el centro de aprobaciones (RN-WFL-12).
 * Un tipo que no figura aquí no admite aprobación masiva.
 */
return [
    'subject_types' => [
        'vacation_request' => ['bulk_safe' => true],
        'permission_request' => ['bulk_safe' => true],
        'overtime_request' => ['bulk_safe' => true],
        // TSH-3 · Hoja de tiempo semanal.
        'timesheet' => ['bulk_safe' => true],
        'expense_report' => ['bulk_safe' => false],
        'job_requisition' => ['bulk_safe' => false],
        'position_request' => ['bulk_safe' => false],
        'compensation_change' => ['bulk_safe' => false],
        // ESS-4 · Constancias que no se emiten solas (constancias.emision_automatica).
        'certificate_request' => ['bulk_safe' => true],
        // PER-8 · Aprobación del periodo de planilla (nunca en masa: se revisa el resumen y las anomalías).
        'payroll_period' => ['bulk_safe' => false],
        // TUR-6 · Intercambio de turnos entre compañeros (lo aprueba el jefe tras aceptar el compañero).
        'shift_swap' => ['bulk_safe' => true],
        // LOC-2 · Conformidad de los recibos por honorarios cuando la organización publica un flujo para ellos.
        'contractor_invoice' => ['bulk_safe' => true],
    ],
];
