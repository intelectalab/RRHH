<?php

return [
    'requisitions' => [
        'position_not_found' => 'A posição indicada não existe.',
        'position_has_requisition' => 'A posição já tem uma vaga aberta.',
        'position_required' => 'Sua empresa exige abrir a vaga sobre uma posição aprovada e livre.',
        'not_editable' => 'Só é possível editar uma vaga em rascunho. Se ela foi devolvida, corrija e envie de novo.',
        'reason_required' => 'Informe o motivo.',
        'managed_by_flow' => 'Esta vaga é decidida pelo fluxo de aprovação da sua organização.',
        'description_required' => 'Complete a descrição e os requisitos antes de enviar a vaga.',
        'invalid_amount' => 'Informe um valor válido, maior ou igual a zero, com até duas casas decimais.',
        'invalid_team' => 'A equipe de seleção deve ser uma lista de usuários da organização.',
        'invalid_range' => 'O máximo da faixa salarial não pode ser menor que o mínimo.',
        'flow_rejected' => 'O fluxo de aprovação recusou a vaga.',
        'flow_cancelled' => 'A aprovação da vaga foi cancelada.',
    ],
    'postings' => [
        'closes_in_past' => 'A data de encerramento já passou.',
        'closes_before_opens' => 'A data de encerramento não pode ser anterior à de abertura.',
        'boards_required' => 'Escolha pelo menos um site de vagas para publicar externamente.',
    ],
    'career_site' => [
        'invalid_branding' => 'A marca aceita cor principal (#RRGGBB), logotipo e capa.',
        'invalid_seo' => 'Os metadados aceitam título e descrição.',
    ],
];
