<?php

namespace App\Shared\Labor;

use App\Shared\Exceptions\AyniException;
use Illuminate\Validation\ValidationException;

/**
 * ENT-6 · Del candidato con oferta aceptada al futuro colaborador. Reclutamiento pide aquí el pre-ingreso (ONB-1) con
 * los datos de la oferta como propuesta de alta, sin conocer las tablas de Onboarding ni de Core HR. El alta de la
 * relación laboral la confirma RRHH al validar el pre-ingreso (ONB-2, COL-2): así no hay dos caminos de alta.
 */
interface FutureHires
{
    /**
     * Persona ya registrada en la organización con ese documento (la ficha es única por documento), o null.
     */
    public function existingPerson(string $documentType, string $documentNumber): ?string;

    /**
     * Abre el pre-ingreso y envía el enlace personal al correo del futuro colaborador.
     *
     * @param  array{first_names: string, paternal_surname: string, maternal_surname?: string|null, document_type: string, document_number: string, personal_email: string, mobile_phone?: string|null}  $person
     * @param  array<string, mixed>  $hire  propuesta de alta (legal_entity_id, hire_date, contract_type_id, position_id, job_profile_id, base_salary…)
     * @return array{process_id: string}
     *
     * @throws ValidationException|AyniException
     */
    public function startPreboarding(array $person, array $hire, ?string $userId, string $origin): array;
}
