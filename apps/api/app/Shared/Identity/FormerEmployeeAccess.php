<?php

namespace App\Shared\Identity;

/**
 * OFF-4 · RN-OFF-02 · Puerto con el que la salida desactiva el acceso de quien cesa sin tocar las capas internas de
 * Identity. Lo implementa el módulo Identity.
 *
 * - Una persona con otra relación laboral vigente conserva su acceso (caso borde de M-OFF §13).
 * - Si no, su usuario pasa a «ex colaborador» (alumni): pierde sus roles (se cierran con vigencia), sus sesiones,
 *   dispositivos y tokens personales, y solo puede entrar a descargar sus boletas y documentos de cese hasta
 *   $accessUntil.
 */
interface FormerEmployeeAccess
{
    /**
     * @return array{user_id: string|null, outcome: 'revoked'|'kept_other_employment'|'no_user'|'already_revoked'}
     */
    public function revoke(string $personId, string $accessUntil, ?string $reason): array;

    /** Fecha hasta la que el usuario (alumni) conserva el acceso de ex colaborador, o null si no es ex colaborador. */
    public function accessUntil(string $userId): ?string;
}
