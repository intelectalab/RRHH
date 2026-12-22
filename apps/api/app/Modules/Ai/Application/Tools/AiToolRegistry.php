<?php

namespace App\Modules\Ai\Application\Tools;

/**
 * IAR-3 · IAR-6 · IAR-8 · IAR-12 · Catálogo cerrado de herramientas que la IA puede usar. Todas son de solo lectura y
 * tipadas: devuelven una cifra con su definición y sus filtros; ninguna escribe, aprueba ni dispara un flujo.
 *  - group «query»: indicadores para la consulta en lenguaje natural (IAR-6), con el alcance del usuario.
 *  - group «personal»: datos del propio usuario para el asistente de ayuda (IAR-12); nunca reciben un sujeto ajeno.
 *  - permission: permiso del recurso que exige la herramienta; field_permission: permiso por campo sensible.
 * RN-IAR-03 · Las acciones de alto impacto (contratar, cesar, sancionar, promover, cambiar sueldo) no existen aquí ni
 * pueden agregarse: assertSafe() falla si una herramienta las nombra o usa un permiso que no sea de lectura.
 */
final class AiToolRegistry
{
    /** Acciones que la IA nunca puede ejecutar (RN-IAR-03, IAR-8). */
    public const FORBIDDEN_ACTIONS = ['hire', 'terminate', 'sanction', 'promote', 'change_salary'];

    /** Fragmentos que delatan una acción con efecto en el nombre o el permiso de una herramienta. */
    private const FORBIDDEN_FRAGMENTS = ['hire', 'terminat', 'sanction', 'disciplin', 'promot', 'salary.update', 'salary.edit', 'compensation', 'create', 'update',
        'delete', 'approve', 'reject', 'execute', 'cancel', 'dismiss', 'grievance', 'health', 'medical'];

    /**
     * @var array<string, array{group: string, permission: string, field_permission: string|null, keywords: list<string>, read_only: bool}>
     */
    public const TOOLS = [
        'headcount' => ['group' => 'query', 'permission' => 'analytics.metrics.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['dotación', 'headcount', 'cuántas personas trabajan', 'cuántos colaboradores', 'colaboradores activos', 'plantilla', 'how many employees', 'quantos colaboradores', 'quadro de pessoal']],
        'joiners' => ['group' => 'query', 'permission' => 'analytics.metrics.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['ingresaron', 'ingresos', 'ingreso', 'contratados', 'altas', 'nuevos colaboradores', 'hires', 'hired', 'joined', 'admissões', 'admitidos', 'entraram']],
        'leavers' => ['group' => 'query', 'permission' => 'analytics.metrics.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['salieron', 'salidas', 'ceses', 'bajas', 'renuncias', 'exits', 'left', 'terminations', 'desligamentos', 'saíram', 'saidas']],
        'turnover_rate' => ['group' => 'query', 'permission' => 'analytics.metrics.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['rotación', 'tasa de rotación', 'turnover', 'rotatividade']],
        'average_salary' => ['group' => 'query', 'permission' => 'analytics.metrics.view', 'field_permission' => 'people.employments.salary.view', 'read_only' => true,
            'keywords' => ['sueldo promedio', 'salario promedio', 'sueldos', 'salarios', 'remuneración', 'cuánto gana', 'average salary', 'salary', 'salaries', 'salário médio', 'salários']],
        'expiring_contracts' => ['group' => 'query', 'permission' => 'contracts.contracts.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['contratos por vencer', 'contratos que vencen', 'vencen contratos', 'vencimiento de contratos', 'expiring contracts', 'contratos a vencer']],
        'my_pending_approvals' => ['group' => 'query', 'permission' => 'workflow.approval_requests.view', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['por aprobar', 'aprobaciones pendientes', 'pendientes de aprobar', 'pending approvals', 'aprovações pendentes']],
        'my_vacation_balance' => ['group' => 'personal', 'permission' => 'ai.help_assistant.use_personal_data', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['vacaciones', 'saldo de vacaciones', 'días de vacaciones', 'vacation', 'holiday', 'férias']],
        'my_last_payslip' => ['group' => 'personal', 'permission' => 'ai.help_assistant.use_personal_data', 'field_permission' => null, 'read_only' => true,
            'keywords' => ['boleta', 'última boleta', 'mi pago', 'neto', 'payslip', 'pay slip', 'holerite', 'contracheque']],
    ];

    /**
     * @return list<array{name: string, description: string, keywords: list<string>}>
     */
    public function offered(string $group, string $locale): array
    {
        $out = [];
        foreach (self::TOOLS as $name => $t) {
            if ($t['group'] === $group) {
                $out[] = ['name' => $name, 'description' => (string) trans("ai.tools.{$name}.definition", [], $locale), 'keywords' => $t['keywords']];
            }
        }

        return $out;
    }

    /**
     * @return array{group: string, permission: string, field_permission: string|null, keywords: list<string>, read_only: bool}|null
     */
    public function get(string $name): ?array
    {
        return self::TOOLS[$name] ?? null;
    }

    /**
     * IAR-8 · Comprueba por diseño que ninguna herramienta ejecuta acciones de alto impacto.
     *
     * @param  array<string, array{permission: string, read_only: bool}>|null  $tools  por defecto, el catálogo
     * @return list<string> problemas encontrados (vacía si todo está en orden)
     */
    public static function violations(?array $tools = null): array
    {
        $problems = [];
        foreach ($tools ?? self::TOOLS as $name => $t) {
            if (! $t['read_only']) {
                $problems[] = "{$name}: no es de solo lectura";
            }
            $permissionAction = substr($t['permission'], (int) strrpos($t['permission'], '.') + 1);
            if (! in_array($permissionAction, ['view', 'use_personal_data'], true)) {
                $problems[] = "{$name}: usa un permiso que no es de lectura ({$t['permission']})";
            }
            foreach (array_merge(self::FORBIDDEN_ACTIONS, self::FORBIDDEN_FRAGMENTS) as $fragment) {
                if (str_contains(strtolower($name), $fragment) || str_contains(strtolower($t['permission']), $fragment)) {
                    $problems[] = "{$name}: nombra una acción prohibida ({$fragment})";
                }
            }
        }

        return $problems;
    }
}
