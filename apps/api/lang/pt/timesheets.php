<?php

return [
    'projects' => [
        'invalid_filter' => 'Filtro de status inválido.',
        'code_taken' => 'Já existe um projeto com esse código.',
        'task_code_taken' => 'Já existe uma tarefa com esse código no projeto.',
        'member_exists' => 'A pessoa já é membro do projeto.',
        'employment_unknown' => 'A pessoa indicada não tem um vínculo ativo.',
        'legal_entity_unknown' => 'A empresa indicada não existe.',
        'cost_center_unknown' => 'O centro de custo indicado não existe.',
        'invalid_dates' => 'A data de fim não pode ser anterior à de início.',
        'closed' => 'O projeto está encerrado: não aceita alterações nem novos apontamentos.',
        'project_unknown' => 'O projeto não existe.',
        'project_not_chargeable' => 'O projeto não está ativo nessa data: não aceita apontamentos.',
        'not_project_member' => 'Só os membros do projeto podem apontar horas nele.',
        'task_not_chargeable' => 'A tarefa não está ativa ou não é deste projeto.',
    ],
    'sheets' => [
        'exists' => 'Já existe a folha de horas da semana de :date.',
        'not_editable' => 'A folha já foi enviada ou aprovada: para alterá-la, o aprovador deve devolvê-la.',
        'outside_period' => 'A data está fora da semana da folha.',
        'hours_invalid' => 'As horas devem ser maiores que zero e no máximo 24.',
        'day_over_24' => 'O dia :date soma mais de 24 horas.',
        'empty' => 'A folha não tem horas registradas.',
        'difference_unjustified' => 'As horas lançadas diferem das trabalhadas segundo o ponto além da tolerância: adicione uma justificativa para enviar a folha.',
        'reason_required' => 'Informe o motivo da devolução.',
        'managed_by_flow' => 'A folha é decidida na central de aprovações.',
        'not_own' => 'Você não pode aprovar nem devolver a sua própria folha de horas.',
        'not_approver' => 'Só a aprovam o gestor, o RH ou o responsável por um projeto da folha.',
        'invalid_filter' => 'Status de folha inválido.',
        'returned_by_flow' => 'Devolvida na central de aprovações.',
    ],
    'costs' => [
        'group_by_invalid' => 'Agrupe por projeto, cliente, centro de custo ou pessoa.',
        'range_too_long' => 'O custeio é consultado em intervalos de até :days dias.',
    ],
];
