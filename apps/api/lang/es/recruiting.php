<?php

return [
    'requisitions' => [
        'position_not_found' => 'La posición indicada no existe.',
        'position_has_requisition' => 'La posición ya tiene una vacante abierta.',
        'position_required' => 'Tu empresa exige abrir la vacante sobre una posición aprobada y libre.',
        'not_editable' => 'Solo se edita una vacante en borrador. Si la devolvieron, corrígela y vuelve a enviarla.',
        'reason_required' => 'Indica el motivo.',
        'managed_by_flow' => 'Esta vacante la decide el flujo de aprobación de tu organización.',
        'description_required' => 'Completa la descripción y los requisitos antes de enviar la vacante.',
        'invalid_amount' => 'Indica un monto válido, mayor o igual que cero y con hasta dos decimales.',
        'invalid_team' => 'El equipo de selección debe ser una lista de usuarios de la organización.',
        'invalid_range' => 'El máximo del rango salarial no puede ser menor que el mínimo.',
        'flow_rejected' => 'El flujo de aprobación rechazó la vacante.',
        'flow_cancelled' => 'Se canceló la aprobación de la vacante.',
    ],
    'postings' => [
        'closes_in_past' => 'La fecha de cierre ya pasó.',
        'closes_before_opens' => 'La fecha de cierre no puede ser anterior a la de apertura.',
        'boards_required' => 'Elige al menos una bolsa de empleo para publicar en bolsas externas.',
    ],
    'career_site' => [
        'invalid_branding' => 'La marca admite color principal (#RRGGBB), logo y portada.',
        'invalid_seo' => 'Los metadatos admiten título y descripción.',
    ],
];
