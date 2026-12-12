<?php

return [
    'help' => [
        'explanation' => 'Resposta montada apenas com :count artigo(s) da central de ajuda que você pode abrir; confira as fontes citadas. O assistente não vê seus dados nem executa ações.',
        'no_sources' => 'Não encontrei na ajuda que você pode ver um artigo que responda à sua pergunta. Você pode encaminhá-la ao RH.',
        'limit_reached' => 'Você atingiu o limite de perguntas ao assistente de ajuda neste período.',
    ],
    'settings' => [
        'unknown_role' => 'Um dos papéis não existe na sua organização.',
    ],
    'purged' => 'Conteúdo vencido esvaziado em :count usos de IA.',
    'drafts' => [
        'explanation' => 'Rascunho de IA feito com suas instruções e :count item(ns) de contexto que você pode ver. Revise e edite: nada é publicado nem aplicado até que uma pessoa o aceite e use.',
        'fake' => [
            'variant' => 'Versão :n',
            'job_description' => "Descrição do cargo (rascunho)\n\nPropósito do cargo: :instructions\n\nResponsabilidades principais, requisitos e competências a completar pela pessoa responsável.\n\nContexto usado: :context",
            'announcement' => "Comunicado (rascunho)\n\nOlá, equipe:\n\n:instructions\n\nObrigado.\n\nContexto usado: :context",
            'interview_questions' => "Perguntas de entrevista (rascunho)\n\n1. Conte uma experiência relacionada a: :instructions\n2. Que resultado você alcançou e como mediu?\n3. O que faria diferente hoje?\n\nContexto usado: :context",
            'feedback' => "Devolutiva (rascunho)\n\nO que valorizamos: :instructions\n\nOportunidades de melhoria e próximos passos a combinar na conversa.\n\nContexto usado: :context",
        ],
    ],
    'tools' => [
        'headcount' => ['name' => 'Quadro de pessoal', 'definition' => 'Pessoas com vínculo vigente na data (ativas, suspensas ou em desligamento), dentro do seu escopo.', 'unit' => 'pessoas'],
        'joiners' => ['name' => 'Admissões', 'definition' => 'Vínculos com data de admissão dentro do período, dentro do seu escopo.', 'unit' => 'pessoas'],
        'leavers' => ['name' => 'Desligamentos', 'definition' => 'Vínculos com data de desligamento dentro do período, dentro do seu escopo.', 'unit' => 'pessoas'],
        'turnover_rate' => ['name' => 'Taxa de rotatividade', 'definition' => 'Desligamentos do período sobre o quadro médio (início e fim do período), em percentual.', 'unit' => '%'],
        'average_salary' => ['name' => 'Salário-base médio', 'definition' => 'Média do salário-base vigente por moeda das pessoas ativas do seu escopo. Dado sensível: exige permissão por campo.', 'unit' => ''],
        'my_vacation_balance' => ['name' => 'Meu saldo de férias', 'definition' => 'Dias de férias disponíveis do seu vínculo hoje, como em Meu espaço.', 'unit' => 'dias'],
        'my_last_payslip' => ['name' => 'Meu último holerite', 'definition' => 'Líquido do seu último holerite publicado, como em Meu espaço.', 'unit' => ''],
    ],
    'query' => [
        'no_tool' => 'Não encontrei um indicador para essa pergunta. Posso responder sobre: :indicators.',
        'denied' => 'A pergunta sobre «:indicator» excede suas permissões, por isso não posso mostrar o número.',
        'fact' => 'Valor: :value :unit. Definição: :definition Filtros: :filters.',
        'explanation' => 'Resposta com o indicador «:indicator» calculado com suas permissões e escopo. Filtros: :filters. A IA escolheu o indicador; não gerou consultas ao banco.',
        'unknown_metric' => 'Esse indicador não pode ser explicado.',
        'current_period' => 'Período atual',
        'previous_period' => 'Período anterior',
        'explain_question' => 'Explique a variação de :indicator entre o período anterior e o atual.',
        'variation' => ':indicator passou de :previous para :current (variação: :variation %). Números calculados com suas permissões e escopo.',
    ],
    'personal' => [
        'no_tool' => 'Posso responder sobre seu saldo de férias ou seu último holerite. Para outros dados, consulte Meu espaço.',
        'fact' => 'Valor: :value. Definição: :definition',
        'explanation' => 'Resposta com seu dado «:indicator», como você o vê em Meu espaço. O assistente não consulta dados de outras pessoas.',
    ],
    'summaries' => [
        'no_cv_text' => 'O candidato não tem texto de currículo para resumir.',
        'paragraph' => 'Parágrafo :n do currículo',
        'cv_question' => 'Resuma a experiência, a formação e as habilidades do currículo sem avaliar nem comparar o candidato.',
        'cv_explanation' => 'Resumo de IA baseado em :count parágrafo(s) do currículo citados. Não pontua, não descarta nem ordena candidatos: quem avalia é uma pessoa.',
        'below_threshold' => 'Não há respostas com comentário suficientes para resumir sem colocar o anonimato em risco (mínimo :min).',
        'comment' => 'Comentário :n',
        'survey_question' => 'Resuma os temas recorrentes dos comentários sem identificar ninguém.',
        'survey_explanation' => 'Resumo de IA de :count comentário(s); gerado porque o limite de anonimato (:min) foi atingido. Os comentários não estão vinculados a respostas nem pessoas.',
    ],
];
