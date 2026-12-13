<?php

namespace App\Modules\PublicApi\Domain;

/**
 * API-4 · Catálogo de eventos publicables por webhook: nombre público estable → eventos internos del outbox que lo
 * originan, recurso que el receptor consulta por la API y campos del evento que viajan en el cuerpo.
 *
 * RN-API-04 · El cuerpo lleva el identificador del evento y solo identificadores y fechas: nunca nombres, motivos,
 * montos ni datos sensibles. El receptor pide el detalle por la API con su token (y sus permisos).
 */
final class PublicEvents
{
    /**
     * @var array<string, array{sources: list<string>, resource: string, fields: list<string>, permission: string}>
     */
    public const CATALOG = [
        'employee.created' => ['sources' => ['employee.hired.v1'], 'resource' => '/employments/{employee_id}', 'fields' => ['employee_id', 'hire_date'], 'permission' => 'people.employments.view'],
        'employee.updated' => ['sources' => ['employee.updated.v1'], 'resource' => '/employments/{employee_id}', 'fields' => ['employee_id', 'updated_fields'], 'permission' => 'people.employments.view'],
        'employee.terminated' => ['sources' => ['employee.terminated.v1'], 'resource' => '/employments/{employee_id}', 'fields' => ['employee_id', 'termination_date'], 'permission' => 'people.employments.view'],
        'leave.approved' => ['sources' => ['leave.approved.v1'], 'resource' => '/vacation-requests/{leave_id}', 'fields' => ['leave_id', 'employee_id'], 'permission' => 'time.vacation_requests.view'],
        'payroll.closed' => ['sources' => ['payroll.closed.v1'], 'resource' => '/payroll-periods/{period_id}', 'fields' => ['period_id', 'payroll_run_id', 'closed_at'], 'permission' => 'payroll.periods.view'],
        'candidate.hired' => ['sources' => ['candidate.hired.v1'], 'resource' => '/candidates/{candidate_id}', 'fields' => ['candidate_id', 'job_opening_id'], 'permission' => 'recruiting.candidates.view'],
    ];

    /** Evento de prueba que envía la acción «probar» de una suscripción. */
    public const TEST_EVENT = 'webhook.test';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::CATALOG);
    }

    /**
     * Eventos públicos que origina un evento interno.
     *
     * @return list<string>
     */
    public static function fromInternal(string $internalType): array
    {
        $out = [];
        foreach (self::CATALOG as $name => $def) {
            if (in_array($internalType, $def['sources'], true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function internalTypes(): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn (array $d): array => $d['sources'], self::CATALOG)))));
    }

    /**
     * Datos del evento que viajan en el cuerpo (solo los campos permitidos del catálogo).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function data(string $name, array $payload): array
    {
        $out = [];
        foreach (self::CATALOG[$name]['fields'] ?? [] as $field) {
            if (array_key_exists($field, $payload)) {
                $out[$field] = $payload[$field];
            }
        }

        return $out;
    }
}
