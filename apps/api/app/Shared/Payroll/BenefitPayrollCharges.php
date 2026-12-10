<?php

namespace App\Shared\Payroll;

/**
 * BNF-5 · Puerto de lectura para la planilla: los cargos de los beneficios de una relación laboral en un rango (el
 * periodo). El módulo de beneficios lo implementa; el de nómina lo convierte en incidencias del periodo abierto con
 * su origen (source benefit). El copago va al concepto de descuento del beneficio; el aporte de la empresa, al de
 * ingreso con sus afectaciones (RN-BNF-05). Aquí no se calcula nada de la planilla: solo el monto mensual del
 * beneficio proporcional a los días de vigencia de la inscripción dentro del rango.
 */
interface BenefitPayrollCharges
{
    /**
     * @return list<array{enrollment_id: string, benefit_id: string, benefit_name: string, kind: 'employee'|'employer', concept_id: string, amount: string, currency: string}>
     */
    public function charges(string $employmentId, string $from, string $to): array;
}
