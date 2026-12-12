<?php

return [
    'help' => [
        'explanation' => 'Respuesta armada solo con :count artículo(s) del centro de ayuda que puedes abrir; revisa las fuentes citadas. El asistente no ve tus datos ni ejecuta acciones.',
        'no_sources' => 'No encontré en la ayuda que puedes ver un artículo que responda tu pregunta. Puedes derivarla a RRHH.',
        'limit_reached' => 'Llegaste al límite de preguntas al asistente de ayuda para este periodo.',
    ],
    'settings' => [
        'unknown_role' => 'Uno de los roles no existe en tu organización.',
    ],
    'purged' => 'Contenido vencido vaciado en :count usos de IA.',
    'drafts' => [
        'explanation' => 'Borrador de IA armado con tus indicaciones y :count elemento(s) de contexto que puedes ver. Revísalo y edítalo: no se publica ni se aplica hasta que una persona lo acepte y lo use.',
        'fake' => [
            'variant' => 'Versión :n',
            'job_description' => "Descripción de puesto (borrador)\n\nPropósito del puesto: :instructions\n\nResponsabilidades principales, requisitos y competencias a completar por la persona responsable.\n\nContexto usado: :context",
            'announcement' => "Comunicado (borrador)\n\nHola equipo:\n\n:instructions\n\nGracias.\n\nContexto usado: :context",
            'interview_questions' => "Preguntas de entrevista (borrador)\n\n1. Cuéntanos una experiencia relacionada con: :instructions\n2. ¿Qué resultado lograste y cómo lo mediste?\n3. ¿Qué harías distinto hoy?\n\nContexto usado: :context",
            'feedback' => "Devolución (borrador)\n\nLo que valoramos: :instructions\n\nOportunidades de mejora y próximos pasos acordados a completar en la conversación.\n\nContexto usado: :context",
        ],
    ],
    'tools' => [
        'headcount' => ['name' => 'Dotación', 'definition' => 'Personas con relación laboral vigente a la fecha (activas, suspendidas o por cesar), dentro de tu alcance.', 'unit' => 'personas'],
        'joiners' => ['name' => 'Ingresos', 'definition' => 'Relaciones laborales con fecha de ingreso dentro del periodo, dentro de tu alcance.', 'unit' => 'personas'],
        'leavers' => ['name' => 'Salidas', 'definition' => 'Relaciones laborales con fecha de cese dentro del periodo, dentro de tu alcance.', 'unit' => 'personas'],
        'turnover_rate' => ['name' => 'Tasa de rotación', 'definition' => 'Salidas del periodo sobre la dotación promedio (inicio y fin del periodo), en porcentaje.', 'unit' => '%'],
        'average_salary' => ['name' => 'Sueldo base promedio', 'definition' => 'Promedio del sueldo base vigente por moneda de las personas activas de tu alcance. Dato sensible: exige permiso por campo.', 'unit' => ''],
        'my_vacation_balance' => ['name' => 'Mi saldo de vacaciones', 'definition' => 'Días de vacaciones disponibles de tu relación laboral a hoy, como en Mi espacio.', 'unit' => 'días'],
        'my_last_payslip' => ['name' => 'Mi última boleta', 'definition' => 'Neto de tu última boleta publicada, como en Mi espacio.', 'unit' => ''],
    ],
    'query' => [
        'no_tool' => 'No encontré un indicador para esa pregunta. Puedo responder sobre: :indicators.',
        'denied' => 'La pregunta sobre «:indicator» excede tus permisos, así que no puedo mostrar la cifra.',
        'fact' => 'Valor: :value :unit. Definición: :definition Filtros: :filters.',
        'explanation' => 'Respuesta con el indicador «:indicator» calculado con tus permisos y alcance. Filtros: :filters. La IA eligió el indicador; no generó consultas a la base.',
        'unknown_metric' => 'Ese indicador no se puede explicar.',
        'current_period' => 'Periodo actual',
        'previous_period' => 'Periodo anterior',
        'explain_question' => 'Explica la variación de :indicator entre el periodo anterior y el actual.',
        'variation' => ':indicator pasó de :previous a :current (variación: :variation %). Cifras calculadas con tus permisos y alcance.',
    ],
    'personal' => [
        'no_tool' => 'Puedo responder sobre tu saldo de vacaciones o tu última boleta. Para otros datos, revisa Mi espacio.',
        'fact' => 'Valor: :value. Definición: :definition',
        'explanation' => 'Respuesta con tu dato «:indicator», tal como lo ves en Mi espacio. El asistente no consulta datos de otras personas.',
    ],
    'summaries' => [
        'no_cv_text' => 'El candidato no tiene texto de CV para resumir.',
        'paragraph' => 'Párrafo :n del CV',
        'cv_question' => 'Resume la experiencia, formación y habilidades del CV sin evaluar ni comparar al candidato.',
        'cv_explanation' => 'Resumen de IA basado en :count párrafo(s) del CV citados. No puntúa, no descarta ni ordena candidatos: la evaluación es de una persona.',
        'below_threshold' => 'No hay suficientes respuestas con comentario para resumir sin poner en riesgo el anonimato (mínimo :min).',
        'comment' => 'Comentario :n',
        'survey_question' => 'Resume los temas recurrentes de los comentarios sin identificar a nadie.',
        'survey_explanation' => 'Resumen de IA de :count comentario(s); se generó porque se superó el umbral de anonimato (:min). Los comentarios no están vinculados a respuestas ni personas.',
    ],
];
