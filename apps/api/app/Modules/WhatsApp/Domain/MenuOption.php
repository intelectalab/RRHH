<?php

namespace App\Modules\WhatsApp\Domain;

/**
 * WHA-2 · Opciones numeradas del menú guiado (funciona sin IA). El número de cada opción es fijo para que el
 * colaborador lo aprenda; las que la organización no habilitó o el usuario no puede usar no se muestran.
 * `action` es el trámite de whatsapp.acciones_permitidas que la habilita (null: consulta siempre disponible) y
 * `permission`, el mismo permiso que exige el portal.
 */
final class MenuOption
{
    public const BALANCE = '1';

    public const SCHEDULE = '2';

    public const REQUESTS = '3';

    public const PAYSLIP = '4';

    public const CERTIFICATES = '5';

    public const VACATION = '6';

    public const PUNCH = '7';

    public const APPROVALS = '8';

    public const HANDOFF = '9';

    /**
     * @return array<int, array{key: string, action: string|null, permission: string|null}>
     */
    public static function all(): array
    {
        return [
            self::BALANCE => ['key' => 'balance', 'action' => null, 'permission' => 'time.vacation_balances.view'],
            self::SCHEDULE => ['key' => 'schedule', 'action' => null, 'permission' => null],
            self::REQUESTS => ['key' => 'requests', 'action' => null, 'permission' => null],
            self::PAYSLIP => ['key' => 'payslip', 'action' => 'boleta', 'permission' => null],
            self::CERTIFICATES => ['key' => 'certificates', 'action' => 'constancia', 'permission' => 'people.certificates.request'],
            self::VACATION => ['key' => 'vacation', 'action' => 'vacaciones', 'permission' => 'time.vacation_requests.create'],
            self::PUNCH => ['key' => 'punch', 'action' => 'marcacion', 'permission' => 'time.punches.create'],
            self::APPROVALS => ['key' => 'approvals', 'action' => null, 'permission' => 'workflow.approval_requests.approve'],
            self::HANDOFF => ['key' => 'handoff', 'action' => null, 'permission' => null],
        ];
    }
}
