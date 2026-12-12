<?php

// ANA-1 a ANA-6 · Analítica.
return [
    'errors' => [
        'future_period' => 'El periodo no puede terminar en un mes futuro.',
        'range' => 'El mes inicial no puede ser posterior al final.',
        'range_too_long' => 'El periodo no puede superar 36 meses.',
        'filter_invalid' => 'El filtro no es válido.',
        'group_invalid' => 'La segmentación no es válida.',
        'month_invalid' => 'Usa el formato AAAA-MM.',
        'drill_down_not_available' => 'Este indicador solo se muestra agregado: no tiene listado de personas.',
        'metrics_required' => 'Elige de 1 a 20 indicadores.',
        'metric_unavailable' => 'El indicador :metric no está disponible.',
        'name_required' => 'Escribe un nombre (hasta 120 caracteres).',
        'template_invalid' => 'La plantilla no existe.',
        'role_invalid' => 'El rol no existe.',
        'layout_invalid' => 'La distribución no es válida.',
        'boolean' => 'Debe ser verdadero o falso.',
        'too_many_widgets' => 'Un tablero admite hasta 30 widgets.',
        'widget_invalid' => 'El widget no es válido.',
        'widget_not_allowed' => 'No tienes el permiso para agregar el widget :metric.',
        'widget_source_required' => 'El widget necesita un indicador o un reporte.',
        'grid_invalid' => 'La posición o el tamaño del widget no son válidos.',
    ],
    'segment_others' => 'Otros (grupos pequeños)',
    'segment_unassigned' => 'Sin asignar',
    'widget_untitled' => 'Widget',
    'refresh_done' => 'Capa analítica recargada en :count organizaciones.',
    'templates' => [
        'rrhh' => 'Tablero de RRHH',
        'admin_empresa' => 'Tablero de dirección',
        'payroll' => 'Tablero de Payroll',
        'manager' => 'Tablero del manager',
        'general' => 'Tablero general',
    ],
    'metrics' => [
        'headcount' => [
            'name' => 'Dotación',
        ],
        'average_headcount' => [
            'name' => 'Dotación promedio',
        ],
        'hires' => [
            'name' => 'Altas',
        ],
        'terminations' => [
            'name' => 'Bajas',
        ],
        'turnover_rate' => [
            'name' => 'Rotación',
        ],
        'avg_tenure_years' => [
            'name' => 'Antigüedad promedio',
        ],
        'trainees_headcount' => [
            'name' => 'Practicantes',
        ],
        'promotions' => [
            'name' => 'Promociones',
        ],
        'transfers' => [
            'name' => 'Traslados',
        ],
        'internal_mobility_rate' => [
            'name' => 'Movilidad interna',
        ],
        'absence_days' => [
            'name' => 'Días de ausencia',
        ],
        'absence_days_per_employee' => [
            'name' => 'Ausentismo por persona',
        ],
        'late_days' => [
            'name' => 'Tardanzas',
        ],
        'overtime_hours' => [
            'name' => 'Horas extra',
        ],
        'labor_cost' => [
            'name' => 'Costo laboral',
        ],
        'salary_distribution' => [
            'name' => 'Distribución salarial',
        ],
        'training_completions' => [
            'name' => 'Capacitaciones completadas',
        ],
        'sst_accidents' => [
            'name' => 'Accidentes de trabajo',
        ],
        'open_requisitions' => [
            'name' => 'Vacantes abiertas',
        ],
        'requisitions_filled' => [
            'name' => 'Vacantes cubiertas',
        ],
        'time_to_fill_days' => [
            'name' => 'Tiempo de cobertura',
        ],
        'diversity_sex' => [
            'name' => 'Diversidad por sexo',
        ],
        'diversity_age' => [
            'name' => 'Diversidad por edad',
        ],
    ],
];
