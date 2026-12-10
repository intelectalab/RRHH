<?php

return [
    'catalog' => [
        'name_required' => 'Informe o nome.',
        'sort_order_invalid' => 'A ordem deve ser um número inteiro.',
        'value_required' => 'Escolha um valor da empresa ativo.',
    ],
    'wall' => [
        'recipients_required' => 'Escolha pelo menos uma pessoa para reconhecer.',
        'recipient_invalid' => 'Uma das pessoas escolhidas não tem vínculo vigente.',
        'self_recognition' => 'Você não pode reconhecer a si mesmo.',
        'value_required' => 'Escolha um valor da empresa ativo.',
        'badge_invalid' => 'A insígnia não está ativa ou não pertence ao valor escolhido.',
        'message_required' => 'Escreva a mensagem do reconhecimento.',
        'visibility_invalid' => 'Escolha se o reconhecimento é público, da equipe ou privado.',
        'reaction_invalid' => 'Escolha uma reação da lista.',
        'comment_required' => 'Escreva o comentário.',
        'reason_required' => 'Informe o motivo para ocultar a publicação.',
        'hidden' => 'A publicação está oculta por moderação.',
    ],
    'report' => [
        'date_invalid' => 'Informe uma data válida (AAAA-MM-DD).',
        'filter_invalid' => 'O filtro não é válido.',
        'range_invalid' => 'A data final não pode ser anterior à inicial.',
        'sections' => [
            'value' => 'Por valor',
            'unit' => 'Por unidade',
            'receiver' => 'Reconhecidos',
            'giver' => 'Quem reconhece',
        ],
    ],
];
