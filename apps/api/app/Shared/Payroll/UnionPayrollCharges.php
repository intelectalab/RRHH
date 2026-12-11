<?php

namespace App\Shared\Payroll;

/**
 * SIN-2 · SIN-4 · Puerto de lectura para la planilla: los cargos sindicales de una relación laboral en un rango (el
 * periodo). El módulo de relaciones sindicales lo implementa; el de nómina los programa como incidencias del periodo
 * abierto con su origen (source union):
 *  - cuota sindical (source_type union_membership): solo con afiliación vigente y autorización registrada (RN-SIN-01),
 *    proporcional a los días de afiliación dentro del rango (RN-SIN-02);
 *  - cláusulas económicas de convenio (source_type collective_agreement_clause): solo para la población del ámbito del
 *    convenio y dentro de su vigencia (RN-SIN-04).
 */
interface UnionPayrollCharges
{
    /**
     * @return list<array{source_type: 'union_membership'|'collective_agreement_clause', source_id: string, label: string, concept_id: string, amount: string, currency: string}>
     */
    public function charges(string $employmentId, string $from, string $to): array;
}
