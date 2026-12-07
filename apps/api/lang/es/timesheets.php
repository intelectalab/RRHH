<?php

return [
    'projects' => [
        'invalid_filter' => 'Filtro de estado no válido.',
        'code_taken' => 'Ya existe un proyecto con ese código.',
        'task_code_taken' => 'Ya existe una tarea con ese código en el proyecto.',
        'member_exists' => 'La persona ya es miembro del proyecto.',
        'employment_unknown' => 'La persona indicada no tiene una relación laboral activa.',
        'legal_entity_unknown' => 'La empresa indicada no existe.',
        'cost_center_unknown' => 'El centro de costo indicado no existe.',
        'invalid_dates' => 'La fecha de fin no puede ser anterior a la de inicio.',
        'closed' => 'El proyecto está cerrado: no admite cambios ni imputaciones nuevas.',
        'project_unknown' => 'El proyecto no existe.',
        'project_not_chargeable' => 'El proyecto no está activo en esa fecha: no admite imputaciones.',
        'not_project_member' => 'Solo los miembros del proyecto pueden imputarle tiempo.',
        'task_not_chargeable' => 'La tarea no está activa o no es de este proyecto.',
    ],
    'sheets' => [
        'exists' => 'Ya existe la hoja de tiempo de la semana del :date.',
        'not_editable' => 'La hoja ya fue enviada o aprobada: para cambiarla, el aprobador debe devolverla.',
        'outside_period' => 'La fecha está fuera de la semana de la hoja.',
        'hours_invalid' => 'Las horas deben ser mayores que cero y no más de 24.',
        'day_over_24' => 'El :date suma más de 24 horas.',
        'empty' => 'La hoja no tiene horas registradas.',
        'difference_unjustified' => 'Las horas imputadas difieren de las trabajadas según asistencia más de lo tolerado: agrega una justificación para enviar la hoja.',
        'reason_required' => 'Indica el motivo de la devolución.',
        'managed_by_flow' => 'La hoja se decide en el centro de aprobaciones.',
        'not_own' => 'No puedes aprobar ni devolver tu propia hoja de tiempo.',
        'not_approver' => 'Solo la aprueba el jefe, Recursos Humanos o el responsable de un proyecto de la hoja.',
        'invalid_filter' => 'Estado de hoja no válido.',
        'returned_by_flow' => 'Devuelta en el centro de aprobaciones.',
    ],
    'costs' => [
        'group_by_invalid' => 'Agrupa por proyecto, cliente, centro de costo o persona.',
        'range_too_long' => 'El costeo se consulta en tramos de hasta :days días.',
    ],
];
