<?php

return [
    'errors' => [
        'api_token_kind_invalid' => 'O tipo de token não é válido.',
        'api_token_expiry_past' => 'A data de vencimento deve ser futura.',
        'api_token_ip_invalid' => 'Cada endereço permitido deve ser um IP ou intervalo CIDR válido.',
        'api_token_scopes_required' => 'Escolha pelo menos um escopo para o token.',
        'api_token_scope_invalid' => 'O escopo «:scope» não tem um formato válido.',
        'api_token_scope_unknown' => 'O escopo «:scope» não corresponde a nenhuma permissão.',
        'api_token_scope_not_held' => 'Você não pode conceder o escopo «:scope» porque não tem essa permissão.',
        'webhook_url_invalid' => 'O endereço deve ser HTTPS e público (localhost e redes privadas não são aceitos).',
        'webhook_events_required' => 'Escolha pelo menos um evento.',
        'webhook_event_unknown' => 'O evento «:event» não está no catálogo.',
        'webhook_endpoint_deleted' => 'A assinatura desta entrega foi excluída.',
    ],
    'events' => [
        'employee.created' => 'Foi registrada a admissão de um colaborador.',
        'employee.updated' => 'Mudaram dados de trabalho de um colaborador (cargo, unidade, gestor ou outros).',
        'employee.terminated' => 'Foi registrado o desligamento de um colaborador.',
        'leave.approved' => 'Uma solicitação de férias foi aprovada.',
        'payroll.closed' => 'Um período da folha foi fechado.',
        'candidate.hired' => 'Um candidato foi contratado.',
    ],
    'mcp' => [
        'instructions' => 'Servidor MCP do GestiaHR. As ferramentas são somente leitura e respondem com as permissões do usuário que autorizou a conexão. Cada número traz sua definição e seus filtros.',
        'period' => 'Período do indicador: mês, trimestre ou ano em curso.',
        'errors' => [
            'parse_error' => 'O corpo não é um JSON válido.',
            'invalid_request' => 'A solicitação não é uma mensagem JSON-RPC 2.0 válida.',
            'method_not_found' => 'O método não existe neste servidor.',
            'unknown_tool' => 'A ferramenta não existe.',
            'invalid_arguments' => 'Os argumentos da ferramenta não são válidos.',
        ],
    ],
    'changelog' => [
        'v1_public_api' => ['title' => 'API pública v1', 'description' => 'Tokens por organização com escopos, vencimento, revogação, limite de uso por token e registro de chamadas.'],
        'v1_webhooks' => ['title' => 'Webhooks', 'description' => 'Assinaturas de seis eventos com assinatura HMAC-SHA256, identificador para deduplicar, novas tentativas com espera crescente e reenvio manual.'],
        'v1_mcp' => ['title' => 'Servidor MCP', 'description' => 'Assistentes de IA externos consultam indicadores com as permissões do usuário que os conecta; sem ações de alto impacto.'],
    ],
    'versioning_policy' => 'Mudanças compatíveis entram na versão vigente. Uma mudança incompatível sai em uma nova versão e a anterior é mantida por pelo menos :days dias após o anúncio da sua retirada; enquanto isso, suas respostas trazem os cabeçalhos Deprecation e Sunset.',
    'sandbox_description' => 'O ambiente de testes é uma organização de demonstração com dados fictícios. Os tokens criados ali só veem esses dados e nunca tocam uma organização real.',
    'deliveries_attempted' => 'Entregas de webhook tentadas: :count.',
];
