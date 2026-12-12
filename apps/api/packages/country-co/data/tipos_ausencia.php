<?php

/**
 * PAI-3 · Paquete Colombia · Tipos de ausencia (esqueleto, por validar). Sin duración legal en número: cuando se
 * cargue, será un parámetro legal con vigencia del país.
 */
return [
    'types' => [
        [
            'code' => 'co_incapacidad', 'name' => 'Incapacidad médica', 'category' => 'medical_leave', 'is_confidential' => true, 'legal_duration' => null,
            'rules' => ['is_paid' => true, 'unit' => 'days', 'requires_document' => true, 'requestable_by' => 'employee'],
        ],
        [
            'code' => 'co_licencia_maternidad', 'name' => 'Licencia de maternidad', 'category' => 'maternity', 'is_confidential' => true, 'legal_duration' => null,
            'rules' => ['is_paid' => true, 'unit' => 'days', 'max_period' => 'event', 'requires_document' => true, 'requestable_by' => 'hr'],
        ],
        [
            'code' => 'co_licencia_paternidad', 'name' => 'Licencia de paternidad', 'category' => 'paternity', 'is_confidential' => false, 'legal_duration' => null,
            'rules' => ['is_paid' => true, 'unit' => 'days', 'max_period' => 'event', 'requires_document' => true, 'requestable_by' => 'employee'],
        ],
        [
            'code' => 'co_permiso_no_remunerado', 'name' => 'Permiso no remunerado', 'category' => 'unpaid', 'is_confidential' => false, 'legal_duration' => null,
            'rules' => ['is_paid' => false, 'unit' => 'days', 'requires_document' => false, 'requestable_by' => 'employee'],
        ],
    ],
];
