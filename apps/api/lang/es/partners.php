<?php

return [
    'access_revoked' => 'La empresa revocó el acceso del estudio.',
    'client_limit' => 'El estudio llegó al número de clientes de su plan y no puede vincular otro.',
    'client_setup_failed' => 'No se pudo completar el alta del cliente: falta el administrador o el rol de planilla.',
    'delegate_name' => ':name (:firm)',
    'unknown_role' => 'El rol no existe en la organización.',
    'unknown_entity' => 'La empresa no existe en la organización.',
    'unknown_firm' => 'No hay un estudio contable activo con ese RUC.',
    'already_granted' => 'Ese estudio ya tiene acceso vigente. Revócalo antes de otorgar otro.',
    'already_revoked' => 'El acceso ya estaba revocado.',
    'client_role' => [
        'name' => 'Cliente del estudio',
        'description' => 'Empresa cliente de un estudio contable: envía novedades del periodo, aprueba la planilla y descarga boletas.',
    ],
    'batch' => [
        'unknown_clients' => 'Hay organizaciones que no son clientes activos del estudio.',
        'step_failed' => 'No se pudo completar este paso.',
    ],
    'portal' => [
        'not_ready' => 'La planilla de este periodo aún no está calculada o ya se cerró.',
        'segregation' => 'Aprueba una persona de la empresa distinta de quien calculó la planilla, y no una cuenta del estudio.',
        'comment_required' => 'Indica el motivo de la devolución.',
    ],
];
