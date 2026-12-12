<?php

return [
    'access_revoked' => 'A empresa revogou o acesso do escritório.',
    'client_limit' => 'O escritório atingiu o número de clientes do seu plano e não pode vincular outro.',
    'client_setup_failed' => 'Não foi possível concluir o cadastro do cliente: falta o administrador ou o papel de folha.',
    'delegate_name' => ':name (:firm)',
    'unknown_role' => 'O papel não existe na organização.',
    'unknown_entity' => 'A empresa não existe na organização.',
    'unknown_firm' => 'Não há escritório contábil ativo com esse número fiscal.',
    'already_granted' => 'Esse escritório já tem acesso vigente. Revogue-o antes de conceder outro.',
    'already_revoked' => 'O acesso já estava revogado.',
    'client_role' => [
        'name' => 'Cliente do escritório',
        'description' => 'Empresa cliente de um escritório contábil: envia novidades do período, aprova a folha e baixa holerites.',
    ],
    'batch' => [
        'unknown_clients' => 'Há organizações que não são clientes ativos do escritório.',
        'step_failed' => 'Não foi possível concluir esta etapa.',
    ],
    'portal' => [
        'not_ready' => 'A folha deste período ainda não foi calculada ou já foi fechada.',
        'segregation' => 'Aprova uma pessoa da empresa diferente de quem calculou a folha, e não uma conta do escritório.',
        'comment_required' => 'Informe o motivo da devolução.',
    ],
];
