<?php

/**
 * PAI-3 · Paquete Colombia · Tipos de contrato (esqueleto, por validar). Sin parámetros legales de duración ni de
 * periodo de prueba: se agregan como parámetros con vigencia cuando el paquete crezca.
 */
return [
    'source' => 'Código Sustantivo del Trabajo (por validar)',
    'types' => [
        ['code' => 'co_indefinido', 'name' => 'Término indefinido', 'category' => 'indefinite', 'modality_code' => null,
            'requires_end_date' => false, 'requires_objective_cause' => false, 'max_duration' => null, 'trial_period' => null],
        ['code' => 'co_fijo', 'name' => 'Término fijo', 'category' => 'fixed_term', 'modality_code' => null,
            'requires_end_date' => true, 'requires_objective_cause' => false, 'max_duration' => null, 'trial_period' => null],
        ['code' => 'co_obra_labor', 'name' => 'Obra o labor', 'category' => 'fixed_term', 'modality_code' => null,
            'requires_end_date' => false, 'requires_objective_cause' => true, 'max_duration' => null, 'trial_period' => null],
        ['code' => 'co_aprendizaje', 'name' => 'Contrato de aprendizaje', 'category' => 'internship', 'modality_code' => null,
            'requires_end_date' => true, 'requires_objective_cause' => false, 'max_duration' => null, 'trial_period' => null],
    ],
];
