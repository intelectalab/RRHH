<?php

return [
    'errors' => [
        'api_token_kind_invalid' => 'El tipo de token no es válido.',
        'api_token_expiry_past' => 'La fecha de vencimiento debe ser futura.',
        'api_token_ip_invalid' => 'Cada dirección permitida debe ser una IP o un rango CIDR válido.',
        'api_token_scopes_required' => 'Elige al menos un alcance para el token.',
        'api_token_scope_invalid' => 'El alcance «:scope» no tiene un formato válido.',
        'api_token_scope_unknown' => 'El alcance «:scope» no corresponde a ningún permiso.',
        'api_token_scope_not_held' => 'No puedes conceder el alcance «:scope» porque no tienes ese permiso.',
        'webhook_url_invalid' => 'La dirección debe ser HTTPS y pública (no se admiten localhost ni redes privadas).',
        'webhook_events_required' => 'Elige al menos un evento.',
        'webhook_event_unknown' => 'El evento «:event» no está en el catálogo.',
        'webhook_endpoint_deleted' => 'La suscripción de esta entrega fue eliminada.',
    ],
    'events' => [
        'employee.created' => 'Se registró el ingreso de un colaborador.',
        'employee.updated' => 'Cambiaron datos laborales de un colaborador (puesto, unidad, jefe u otros).',
        'employee.terminated' => 'Se registró el cese de un colaborador.',
        'leave.approved' => 'Se aprobó una solicitud de vacaciones.',
        'payroll.closed' => 'Se cerró un periodo de planilla.',
        'candidate.hired' => 'Un candidato fue contratado.',
    ],
    'mcp' => [
        'instructions' => 'Servidor MCP de GestiaHR. Las herramientas son de solo consulta y responden con los permisos del usuario que autorizó la conexión. Cada cifra trae su definición y sus filtros.',
        'period' => 'Periodo del indicador: mes, trimestre o año en curso.',
        'errors' => [
            'parse_error' => 'El cuerpo no es JSON válido.',
            'invalid_request' => 'La solicitud no es un mensaje JSON-RPC 2.0 válido.',
            'method_not_found' => 'El método no existe en este servidor.',
            'unknown_tool' => 'La herramienta no existe.',
            'invalid_arguments' => 'Los argumentos de la herramienta no son válidos.',
        ],
    ],
    'changelog' => [
        'v1_public_api' => ['title' => 'API pública v1', 'description' => 'Tokens por organización con alcances, vencimiento, revocación, límite de uso por token y registro de llamadas.'],
        'v1_webhooks' => ['title' => 'Webhooks', 'description' => 'Suscripciones a seis eventos con firma HMAC-SHA256, identificador para deduplicar, reintentos con espera creciente y reenvío manual.'],
        'v1_mcp' => ['title' => 'Servidor MCP', 'description' => 'Asistentes de IA externos consultan indicadores con los permisos del usuario que los conecta; sin acciones de alto impacto.'],
    ],
    'versioning_policy' => 'Los cambios compatibles se agregan a la versión vigente. Un cambio incompatible sale en una versión nueva y la anterior se mantiene al menos :days días desde que se anuncia su retiro; mientras tanto, sus respuestas llevan las cabeceras Deprecation y Sunset.',
    'sandbox_description' => 'El entorno de pruebas es una organización de demostración con datos ficticios. Los tokens que se crean allí solo ven esos datos y nunca tocan los de una organización real.',
    'deliveries_attempted' => 'Entregas de webhook intentadas: :count.',
];
