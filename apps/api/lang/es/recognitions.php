<?php

return [
    'catalog' => [
        'name_required' => 'Indica el nombre.',
        'sort_order_invalid' => 'El orden debe ser un número entero.',
        'value_required' => 'Elige un valor de la empresa activo.',
    ],
    'wall' => [
        'recipients_required' => 'Elige al menos a una persona para reconocer.',
        'recipient_invalid' => 'Una de las personas elegidas no tiene una relación laboral vigente.',
        'self_recognition' => 'No puedes reconocerte a ti mismo.',
        'value_required' => 'Elige un valor de la empresa activo.',
        'badge_invalid' => 'La insignia no está activa o no pertenece al valor elegido.',
        'message_required' => 'Escribe el mensaje del reconocimiento.',
        'visibility_invalid' => 'Elige si el reconocimiento es público, del equipo o privado.',
        'reaction_invalid' => 'Elige una reacción de la lista.',
        'comment_required' => 'Escribe el comentario.',
        'reason_required' => 'Indica el motivo para ocultar la publicación.',
        'hidden' => 'La publicación está oculta por moderación.',
    ],
    'report' => [
        'date_invalid' => 'Indica una fecha válida (AAAA-MM-DD).',
        'filter_invalid' => 'El filtro no es válido.',
        'range_invalid' => 'La fecha final no puede ser anterior a la inicial.',
        'sections' => [
            'value' => 'Por valor',
            'unit' => 'Por unidad',
            'receiver' => 'Reconocidos',
            'giver' => 'Quienes reconocen',
        ],
    ],
];
