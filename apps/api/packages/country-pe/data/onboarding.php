<?php

/**
 * PAI-2 · Paquete de país Perú · Tareas de cumplimiento que la plantilla de ingreso por defecto agrega en empresas
 * peruanas (ONB): reglamento interno, política salarial, inducción de SST, capacitación en hostigamiento, Vida Ley y
 * alta en el T-Registro. El título de cada una se traduce con onboarding.compliance.<code>.
 */
return [
    'tareas_cumplimiento' => [
        ['code' => 'reglamento_interno', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'document_signature'],
        ['code' => 'politica_salarial', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'document_signature'],
        ['code' => 'induccion_sst', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'course'],
        ['code' => 'capacitacion_hostigamiento', 'milestone' => 'day_30', 'assignee_kind' => 'hr', 'task_kind' => 'course'],
        ['code' => 'vida_ley', 'milestone' => 'week_1', 'assignee_kind' => 'new_hire', 'task_kind' => 'form'],
        ['code' => 't_registro', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'task'],
    ],
];
