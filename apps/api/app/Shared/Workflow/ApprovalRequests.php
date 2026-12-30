<?php

namespace App\Shared\Workflow;

/**
 * POS-3 · Puerto para que un módulo pida una aprobación al motor (WFL-2) sin importar sus clases:
 * el módulo de flujos lo implementa y lo registra en su ServiceProvider.
 *
 * El resultado vuelve al módulo por su ApprovalOutcomeHandler (en la misma transacción) y por el outbox.
 */
interface ApprovalRequests
{
    /**
     * Inicia la aprobación con el flujo publicado para el tipo de trámite. Lanza una regla de negocio
     * (RN-WFL-01) si no hay flujo activo para ese tipo.
     *
     * @param  array<string, mixed>  $context  datos para las condiciones del flujo (empresa, monto, fuera de presupuesto…)
     * @return string id de la solicitud de aprobación
     */
    public function start(string $subjectType, string $subjectId, string $requesterUserId, array $context = []): string;

    /** Anula los pasos pendientes (el solicitante canceló el trámite). No hace nada si ya terminó. */
    public function cancel(string $approvalRequestId, ?string $reason): void;

    /**
     * Estado y nivel actual de la aprobación para mostrarlos en el módulo de origen.
     *
     * @return array{id: string, status: string, level: int|null, level_name: string|null, pending_approvers: list<string>}|null
     */
    public function summary(string $approvalRequestId): ?array;

    /**
     * WHA-4 · Aprobaciones abiertas de un tipo de trámite con una tarea pendiente para el usuario (las mismas que ve en
     * su centro de aprobaciones).
     *
     * @return list<array{approval_request_id: string, subject_id: string}>
     */
    public function pendingFor(string $userId, string $subjectType): array;

    /** Tareas pendientes del usuario en su centro de aprobaciones, de cualquier tipo de trámite. */
    public function pendingCountFor(string $userId): int;

    /**
     * WHA-4 · Usuarios que hoy pueden decidir el paso en curso (asignados o con el rol asignado), para avisarles.
     *
     * @return list<string>
     */
    public function pendingApprovers(string $approvalRequestId): array;

    /**
     * WHA-4 · El usuario decide su tarea pendiente (approve | reject; rechazar exige motivo, RN-WFL-04) con las mismas
     * validaciones y auditoría que el centro de aprobaciones. Devuelve el estado resultante de la aprobación.
     */
    public function decide(string $approvalRequestId, string $userId, string $decision, ?string $comment): string;
}
