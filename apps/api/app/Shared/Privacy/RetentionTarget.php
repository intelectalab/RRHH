<?php

namespace App\Shared\Privacy;

use Carbon\CarbonImmutable;

/**
 * PRI-6 · Tipo de dato que admite una política de retención. Cada módulo dueño del dato declara qué registros vencieron
 * y cómo se anonimizan o borran; el módulo de privacidad simula, pide la aprobación, excluye las retenciones por
 * litigio y deja el informe. Ninguna implementación borra físicamente datos laborales: anonimiza o pasa a la papelera.
 */
interface RetentionTarget
{
    /** Clave estable del tipo (candidate, former_employee_contact…), igual a retention_policies.entity_type. */
    public function type(): string;

    /**
     * Acciones que admite (anonymize, delete, archive).
     *
     * @return list<string>
     */
    public function actions(): array;

    /** Evento desde el que corre el plazo por defecto (creation, termination, closing, last_activity). */
    public function startEvent(): string;

    /**
     * Registros cuyo plazo venció antes de $cutoff (inicio del plazo + años de la política) o cuyo plazo consentido ya
     * pasó a la fecha $today. Cada uno con la persona a la que pertenece (para las retenciones por litigio).
     *
     * @return list<array{id: string, person_id: string|null, label: string}>
     */
    public function due(CarbonImmutable $cutoff, CarbonImmutable $today, int $limit): array;

    /** Aplica la acción a un registro. Devuelve false si ya no procede (por ejemplo, ya estaba anonimizado). */
    public function apply(string $id, string $action, string $reason): bool;
}
