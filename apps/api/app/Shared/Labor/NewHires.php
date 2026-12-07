<?php

namespace App\Shared\Labor;

use App\Shared\Exceptions\AyniException;
use Illuminate\Validation\ValidationException;

/**
 * ONB-2 · Alta confirmada desde el pre-ingreso. Onboarding valida lo que entregó el futuro colaborador y pide aquí
 * el alta de la relación laboral (COL-2) y que los datos aprobados entren a la ficha, sin conocer las tablas de
 * Core HR. La ficha sigue siendo la fuente única: Onboarding no guarda copia editable de esos datos.
 */
interface NewHires
{
    /**
     * Alta de la relación (COL-2 · ME-01) con las mismas reglas que el ingreso manual: persona única por documento,
     * sin dos relaciones abiertas con la misma empresa, límite del plan y posición. Emite employee.hired.
     *
     * @param  array<string, mixed>  $input  mismo contrato que POST /employments (person o person_id, legal_entity_id, hire_date…)
     * @return array{employment_id: string, person_id: string}
     *
     * @throws ValidationException|AyniException
     */
    public function hire(array $input, ?string $userId, bool $canSetSalary): array;

    /**
     * Datos aprobados del pre-ingreso a la ficha: dirección, contacto de emergencia y cuenta de pago (esta última
     * queda por aprobar si la organización exige la revisión de cuatro ojos, RN-COL-11).
     *
     * @param  array{address?: array<string, mixed>|null, emergency_contact?: array<string, mixed>|null, bank_account?: array<string, mixed>|null}  $data
     * @return list<string> secciones aplicadas
     */
    public function applyIntake(string $employmentId, array $data, string $userId): array;

    /** Usuario de la plataforma ligado a la persona de la relación (null si aún no tiene cuenta). */
    public function userOfEmployment(string $employmentId): ?string;
}
