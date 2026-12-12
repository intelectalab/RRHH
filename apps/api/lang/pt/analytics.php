<?php

// ANA-1 a ANA-6 · Analítica.
return [
    'errors' => [
        'future_period' => 'O período não pode terminar em um mês futuro.',
        'range' => 'O mês inicial não pode ser posterior ao final.',
        'range_too_long' => 'O período não pode passar de 36 meses.',
        'filter_invalid' => 'O filtro não é válido.',
        'group_invalid' => 'A segmentação não é válida.',
        'month_invalid' => 'Use o formato AAAA-MM.',
        'drill_down_not_available' => 'Este indicador só é mostrado de forma agregada: não tem lista de pessoas.',
        'metrics_required' => 'Escolha de 1 a 20 indicadores.',
        'metric_unavailable' => 'O indicador :metric não está disponível.',
        'name_required' => 'Digite um nome (até 120 caracteres).',
        'template_invalid' => 'O modelo não existe.',
        'role_invalid' => 'O perfil não existe.',
        'layout_invalid' => 'O layout não é válido.',
        'boolean' => 'Deve ser verdadeiro ou falso.',
        'too_many_widgets' => 'Um painel admite até 30 widgets.',
        'widget_invalid' => 'O widget não é válido.',
        'widget_not_allowed' => 'Você não tem permissão para adicionar o widget :metric.',
        'widget_source_required' => 'O widget precisa de um indicador ou de um relatório.',
        'grid_invalid' => 'A posição ou o tamanho do widget não são válidos.',
    ],
    'segment_others' => 'Outros (grupos pequenos)',
    'segment_unassigned' => 'Sem atribuição',
    'widget_untitled' => 'Widget',
    'refresh_done' => 'Camada analítica recarregada em :count organizações.',
    'templates' => [
        'rrhh' => 'Painel de RH',
        'admin_empresa' => 'Painel da diretoria',
        'payroll' => 'Painel de folha',
        'manager' => 'Painel do gestor',
        'general' => 'Painel geral',
    ],
    'metrics' => [
        'headcount' => [
            'name' => 'Quadro de pessoal',
        ],
        'average_headcount' => [
            'name' => 'Quadro médio',
        ],
        'hires' => [
            'name' => 'Admissões',
        ],
        'terminations' => [
            'name' => 'Desligamentos',
        ],
        'turnover_rate' => [
            'name' => 'Rotatividade',
        ],
        'avg_tenure_years' => [
            'name' => 'Tempo médio de casa',
        ],
        'trainees_headcount' => [
            'name' => 'Estagiários',
        ],
        'promotions' => [
            'name' => 'Promoções',
        ],
        'transfers' => [
            'name' => 'Transferências',
        ],
        'internal_mobility_rate' => [
            'name' => 'Mobilidade interna',
        ],
        'absence_days' => [
            'name' => 'Dias de ausência',
        ],
        'absence_days_per_employee' => [
            'name' => 'Absenteísmo por pessoa',
        ],
        'late_days' => [
            'name' => 'Atrasos',
        ],
        'overtime_hours' => [
            'name' => 'Horas extras',
        ],
        'labor_cost' => [
            'name' => 'Custo de pessoal',
        ],
        'salary_distribution' => [
            'name' => 'Distribuição salarial',
        ],
        'training_completions' => [
            'name' => 'Treinamentos concluídos',
        ],
        'sst_accidents' => [
            'name' => 'Acidentes de trabalho',
        ],
        'open_requisitions' => [
            'name' => 'Vagas abertas',
        ],
        'requisitions_filled' => [
            'name' => 'Vagas preenchidas',
        ],
        'time_to_fill_days' => [
            'name' => 'Tempo de preenchimento',
        ],
        'diversity_sex' => [
            'name' => 'Diversidade por sexo',
        ],
        'diversity_age' => [
            'name' => 'Diversidade por idade',
        ],
    ],
];
