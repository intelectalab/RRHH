<?php

/**
 * Textos por defecto de los avisos (NOT-1). Cada organización puede reemplazarlos en
 * Configuración → Mensajes. Las variables van entre llaves: {name}.
 */
return [
    'email' => [
        'open' => 'Abrir',
        'footer' => 'Esta é uma mensagem automática da sua plataforma de RH. Nunca pediremos sua senha por e-mail.',
    ],
    'templates' => [
        'compliance.notice_assigned' => [
            'in_app' => ['subject' => 'Requerimento da autoridade atribuído', 'body' => 'Você recebeu a notificação {reference} de {company}; vence em {due_on}.'],
            'email' => ['subject' => 'Você tem um requerimento da autoridade', 'body' => "Olá {name}:\n\nVocê recebeu a notificação {reference} de {company} em {organization}. Vence em {due_on}.\n\nVeja aqui: {link}"],
        ],
        'compliance.notice_due' => [
            'in_app' => ['subject' => 'Requerimento a vencer', 'body' => 'A notificação {reference} de {company} vence em {due_on}.'],
            'email' => ['subject' => 'Um requerimento da autoridade está a vencer', 'body' => "Olá {name}:\n\nA notificação {reference} de {company} vence em {due_on}.\n\nVeja aqui: {link}"],
        ],
        'compliance.notice_overdue' => [
            'in_app' => ['subject' => 'Requerimento vencido', 'body' => 'A notificação {reference} de {company} venceu em {due_on} sem resposta registrada.'],
            'email' => ['subject' => 'Um requerimento da autoridade venceu', 'body' => "Olá {name}:\n\nA notificação {reference} de {company} venceu em {due_on} sem resposta registrada.\n\nVeja aqui: {link}"],
        ],
        'compliance.mailbox_unchecked' => [
            'in_app' => ['subject' => 'Caixa eletrônica sem revisão', 'body' => 'Não foi registrada a revisão da caixa de {company} nos últimos {days} dias úteis.'],
            'email' => ['subject' => 'Falta registrar a revisão da caixa eletrônica', 'body' => "Olá {name}:\n\nNão foi registrada a revisão diária da caixa eletrônica de {company} nos últimos {days} dias úteis.\n\nRegistre aqui: {link}"],
        ],
        'unions.leave_exceeded' => [
            'in_app' => ['subject' => 'Licença sindical acima da cota', 'body' => '{employee} usou {used} dias de licença sindical em {year}; a cota é {granted}. Requer autorização.'],
            'email' => ['subject' => 'Licença sindical acima da cota', 'body' => "Olá {name}:\n\nUm dirigente superou a cota de licença sindical de {year}. Revise e autorize o excesso.\n\nVeja aqui: {link}"],
        ],
        'unions.agreement_expiring' => [
            'in_app' => ['subject' => 'Acordo coletivo a vencer', 'body' => 'O acordo «{agreement}» com {union} vence em {valid_to}. Registre a decisão de continuidade.'],
            'email' => ['subject' => 'Um acordo coletivo está a vencer', 'body' => "Olá {name}:\n\nO acordo «{agreement}» com {union} vence em {valid_to}. Registre a decisão de continuidade.\n\nVeja aqui: {link}"],
        ],
        'privacy.request_due' => [
            'in_app' => ['subject' => 'Solicitação de dados pessoais a vencer', 'body' => 'Uma solicitação de {kind} vence em {due_on} ({days} dias úteis).'],
            'email' => ['subject' => 'Uma solicitação de dados pessoais está a vencer', 'body' => "Olá {name}:\n\nUma solicitação de {kind} vence em {due_on}. Atenda antes do prazo.\n\nVeja aqui: {link}"],
        ],
        'privacy.incident_due' => [
            'in_app' => ['subject' => 'Incidente de dados a notificar', 'body' => 'O incidente «{incident}» deve ser notificado à autoridade antes de {due_at}.'],
            'email' => ['subject' => 'Um incidente de dados deve ser notificado', 'body' => "Olá {name}:\n\nO incidente «{incident}» deve ser notificado à autoridade antes de {due_at}.\n\nVeja aqui: {link}"],
        ],
        'approval.pending' => [
            'in_app' => ['subject' => 'Solicitação para aprovar', 'body' => '{requester} enviou uma solicitação de {type} (nível {level}).'],
            'email' => ['subject' => 'Você tem uma solicitação para aprovar', 'body' => "Olá {name},\n\nVocê tem uma solicitação de {type} aguardando sua decisão em {organization}.\n\nVeja aqui: {link}\n\nPor segurança, o detalhe só aparece após entrar."],
        ],
        'approval.reminder' => [
            'in_app' => ['subject' => 'Lembrete: solicitação para aprovar', 'body' => 'A solicitação de {type} de {requester} ainda aguarda sua decisão.'],
            'email' => ['subject' => 'Lembrete: você tem uma solicitação para aprovar', 'body' => "Olá {name},\n\nUma solicitação de {type} ainda aguarda sua decisão em {organization}.\n\nVeja aqui: {link}"],
        ],
        'approval.escalated' => [
            'in_app' => ['subject' => 'Solicitação escalada para você', 'body' => 'A solicitação de {type} de {requester} venceu o prazo e agora depende de você.'],
            'email' => ['subject' => 'Uma solicitação vencida passou para você', 'body' => "Olá {name},\n\nUma solicitação de {type} venceu o prazo e agora aguarda sua decisão em {organization}.\n\nVeja aqui: {link}"],
        ],
        'approval.approved' => [
            'in_app' => ['subject' => 'Sua solicitação foi aprovada', 'body' => 'Sua solicitação de {type} foi aprovada.'],
            'email' => ['subject' => 'Sua solicitação foi aprovada', 'body' => "Olá {name},\n\nSua solicitação de {type} foi aprovada.\n\nVeja o detalhe aqui: {link}"],
        ],
        'approval.rejected' => [
            'in_app' => ['subject' => 'Sua solicitação foi rejeitada', 'body' => 'Sua solicitação de {type} foi rejeitada: “{reason}”.'],
            'email' => ['subject' => 'Sua solicitação foi rejeitada', 'body' => "Olá {name},\n\nSua solicitação de {type} foi rejeitada. O motivo está no aplicativo.\n\nVeja aqui: {link}"],
        ],
        'task.assigned' => [
            'in_app' => ['subject' => 'Nova tarefa atribuída', 'body' => '{title} · vence {due_on}'],
            'email' => ['subject' => 'Você tem uma nova tarefa', 'body' => "Olá {name},\n\nVocê recebeu uma tarefa em {organization}: {title}.\n\nAbra aqui: {link}"],
        ],
        'task.overdue' => [
            'in_app' => ['subject' => 'Tarefa vencida', 'body' => '{title} venceu em {due_on}.'],
            'email' => ['subject' => 'Você tem uma tarefa vencida', 'body' => "Olá {name},\n\nA tarefa “{title}” venceu em {due_on}.\n\nAbra aqui: {link}"],
        ],
        'automation.notice' => [
            'in_app' => ['subject' => '{title}', 'body' => '{message}'],
            'email' => ['subject' => '{title}', 'body' => "Olá {name},\n\n{message}\n\nMais detalhes aqui: {link}"],
        ],
        'automation.failing' => [
            'in_app' => ['subject' => 'Uma automação está falhando', 'body' => 'A regra “{rule}” falhou {count} vezes seguidas. Último erro: {error}'],
            'email' => ['subject' => 'Uma automação está falhando', 'body' => "Olá {name},\n\nA regra de automação “{rule}”, da qual você é responsável, falhou {count} vezes seguidas.\n\nÚltimo erro: {error}\n\nRevise aqui: {link}"],
        ],
        'webhook.failing' => [
            'in_app' => ['subject' => 'Um webhook deixou de ser entregue', 'body' => 'A assinatura “{endpoint}” esgotou {count} tentativas e ficou com erro. Verifique o receptor e retome-a.'],
            'email' => ['subject' => 'Um webhook deixou de ser entregue', 'body' => "Olá {name},\n\nA assinatura de webhook “{endpoint}” ({url}) esgotou {count} tentativas de entrega e ficou com erro. Ela não recebe novos eventos até ser retomada.\n\nRevise aqui: {link}"],
        ],
        'automation.paused' => [
            'in_app' => ['subject' => 'Uma automação foi pausada', 'body' => 'A regra “{rule}” foi pausada porque foi executada muitas vezes seguidas. Revise-a antes de reativá-la.'],
            'email' => ['subject' => 'Uma automação foi pausada', 'body' => "Olá {name},\n\nA regra de automação “{rule}” foi pausada automaticamente porque foi executada muitas vezes em uma hora (possível loop). Revise-a antes de reativá-la.\n\nAbra aqui: {link}"],
        ],
        'account.security' => [
            'in_app' => ['subject' => 'Aviso de segurança da conta', 'body' => '{event}'],
            'email' => ['subject' => 'Aviso de segurança da conta', 'body' => "Olá {name},\n\n{event}\n\nSe não foi você, avise o RH imediatamente."],
        ],
        'organization.suspended' => [
            'in_app' => ['subject' => 'Sua organização foi suspensa', 'body' => 'Sua organização foi suspensa: {reason}. Os dados são mantidos; fale com o suporte para regularizar.'],
            'email' => ['subject' => 'Sua organização foi suspensa', 'body' => "Olá {name}:\n\nA organização {organization} foi suspensa. Motivo: {reason}.\n\nEnquanto estiver suspensa, seus usuários não podem entrar. Os dados são mantidos. Fale com o suporte do GestiaHR para regularizá-la."],
        ],
        'organization.reactivated' => [
            'in_app' => ['subject' => 'Sua organização voltou a ficar ativa', 'body' => 'A organização está ativa novamente. Todos os dados continuam disponíveis.'],
            'email' => ['subject' => 'Sua organização voltou a ficar ativa', 'body' => "Olá {name}:\n\nA organização {organization} está ativa novamente e seus usuários já podem entrar. Todos os dados continuam disponíveis.\n\n{link}"],
        ],
        'organization.activated' => [
            'in_app' => ['subject' => 'Sua organização já está ativa', 'body' => 'O teste terminou e a organização ficou ativa.'],
            'email' => ['subject' => 'Sua organização já está ativa', 'body' => "Olá {name}:\n\nA organização {organization} passou de teste para ativa. Tudo o que foi registrado durante o teste é mantido.\n\n{link}"],
        ],
        'organization.cancelled' => [
            'in_app' => ['subject' => 'Sua organização foi cancelada', 'body' => 'A organização foi cancelada: {reason}. Os dados são mantidos até {retention_until}.'],
            'email' => ['subject' => 'Sua organização foi cancelada', 'body' => "Olá {name}:\n\nA organização {organization} foi cancelada. Motivo: {reason}.\n\nOs dados são mantidos até {retention_until}. Até essa data você pode pedir ao suporte uma exportação completa ou a reativação."],
        ],
        'notifications.email_bounced' => [
            'in_app' => ['subject' => 'Um e-mail voltou', 'body' => 'O e-mail de {user} voltou e não é mais usado. Corrija na conta da pessoa ou reative pelo registro de envios.'],
            'email' => ['subject' => 'Um e-mail da sua organização voltou', 'body' => "Olá {name},\n\nO e-mail de {user} voltou em {organization} e deixou de ser usado; os avisos chegam no aplicativo ou por mensagem no celular.\n\nCorrija aqui: {link}"],
        ],
        'people.dependent_majority' => [
            'in_app' => ['subject' => 'Um filho dependente atingiu a maioridade', 'body' => 'Verifique se o filho de {employee} continua como dependente (estudos, incapacidade) ou dê baixa.'],
            'email' => ['subject' => 'Revise um dependente', 'body' => "Olá {name}:\n\nUm filho dependente de {employee} atingiu a maioridade em {organization}. Verifique se continua como dependente ou dê baixa.\n\nRevise aqui: {link}"],
        ],
        'people.bank_account_requested' => [
            'in_app' => ['subject' => 'Uma conta de pagamento foi cadastrada em seu nome', 'body' => 'A conta terminada em {last4} foi cadastrada para seus pagamentos. Se não foi você, avise o RH imediatamente.'],
            'email' => ['subject' => 'Uma conta de pagamento foi cadastrada em seu nome', 'body' => "Olá {name}:\n\nEm {organization}, a conta terminada em {last4} foi cadastrada para seus pagamentos e aguarda aprovação.\n\nSe não foi você, avise o RH imediatamente."],
        ],
        'people.bank_account_changed' => [
            'in_app' => ['subject' => 'Sua conta de pagamento mudou', 'body' => 'Seus pagamentos irão para a conta terminada em {last4}. Se não foi você, avise o RH imediatamente.'],
            'email' => ['subject' => 'Sua conta de pagamento mudou', 'body' => "Olá {name}:\n\nEm {organization}, seus pagamentos irão a partir de agora para a conta terminada em {last4}.\n\nSe não foi você, avise o RH imediatamente."],
        ],
        'absences.subsidy_started' => [
            'in_app' => ['subject' => '{employee} tem {days} dias de subsídio para solicitar', 'body' => 'O afastamento de {employee} passa a subsídio a partir de {starts_on} ({days} dias). Apresente o pedido de reembolso e registre o acompanhamento.'],
            'email' => ['subject' => '{employee} tem {days} dias de subsídio para solicitar', 'body' => "Olá {name}:\n\nEm {organization}, o afastamento de {employee} passa a subsídio a partir de {starts_on} ({days} dias). Apresente o pedido de reembolso e acompanhe aqui: {link}"],
        ],
        'exports.ready' => [
            'in_app' => ['subject' => 'Sua exportação de {resource} está pronta', 'body' => 'O arquivo de {resource} ({rows} linhas) já pode ser baixado.'],
            'email' => ['subject' => 'Sua exportação de {resource} está pronta', 'body' => "Olá {name}:\n\nEm {organization}, o arquivo de {resource} ({rows} linhas) já pode ser baixado aqui: {link}"],
        ],
        'exports.failed' => [
            'in_app' => ['subject' => 'Não foi possível gerar a exportação de {resource}', 'body' => 'A exportação de {resource} não foi concluída. Peça novamente; se continuar, avise o suporte.'],
            'email' => ['subject' => 'Não foi possível gerar a exportação de {resource}', 'body' => "Olá {name}:\n\nEm {organization}, a exportação de {resource} não foi concluída. Peça novamente aqui: {link}"],
        ],
        'reports.run_ready' => [
            'in_app' => ['subject' => 'O relatório {report} está pronto', 'body' => 'O relatório {report} ({rows} linhas) terminou de ser executado.'],
            'email' => ['subject' => 'O relatório {report} está pronto', 'body' => "Olá {name}:\n\nEm {organization}, o relatório {report} ({rows} linhas) terminou de ser executado. Veja aqui: {link}"],
        ],
        'reports.run_failed' => [
            'in_app' => ['subject' => 'Não foi possível executar o relatório {report}', 'body' => 'O relatório {report} não foi concluído. Execute novamente; se repetir, avise o suporte.'],
            'email' => ['subject' => 'Não foi possível executar o relatório {report}', 'body' => "Olá {name}:\n\nEm {organization}, o relatório {report} não foi concluído. Execute novamente aqui: {link}"],
        ],
        'reports.scheduled_ready' => [
            'in_app' => ['subject' => 'Novo envio do relatório {report}', 'body' => '{owner} programou o relatório {report} ({rows} linhas), executado com as permissões dele. Ao abrir, você verá só o que suas permissões permitem.'],
            'email' => ['subject' => 'Novo envio do relatório {report}', 'body' => "Olá {name}:\n\nEm {organization}, {owner} programou o relatório {report}, executado com as permissões dele. Por segurança não anexamos dados: abra aqui e você verá só o que suas permissões permitem: {link}"],
        ],
        'reports.scheduled_ready_in_app' => [
            'in_app' => ['subject' => 'Novo envio do relatório {report}', 'body' => '{owner} programou o relatório {report} ({rows} linhas), executado com as permissões dele. Ao abrir, você verá só o que suas permissões permitem.'],
            'email' => ['subject' => 'Novo envio do relatório {report}', 'body' => "Olá {name}:\n\nEm {organization}, {owner} programou o relatório {report}. Abra aqui: {link}"],
        ],
        'reports.scheduled_no_access' => [
            'in_app' => ['subject' => 'Há um envio do relatório {report}', 'body' => '{owner} incluiu você no envio do relatório {report}, mas você não tem acesso aos dados. Peça acesso a {owner} ou ao RH.'],
            'email' => ['subject' => 'Há um envio do relatório {report}', 'body' => "Olá {name}:\n\nEm {organization}, {owner} incluiu você no envio do relatório {report}, mas você não tem acesso aos dados. Peça acesso a {owner} ou ao RH."],
        ],
        'reports.delivery_cancelled' => [
            'in_app' => ['subject' => 'Um envio do relatório {report} foi cancelado', 'body' => 'O relatório {report} não foi enviado a {recipient} porque essa pessoa não tem mais acesso (desligada ou usuário inativo). Revise os destinatários.'],
            'email' => ['subject' => 'Um envio do relatório {report} foi cancelado', 'body' => "Olá {name}:\n\nEm {organization}, o relatório {report} não foi enviado a {recipient} porque essa pessoa não tem mais acesso. Revise os destinatários aqui: {link}"],
        ],
        'team.birthday' => [
            'in_app' => ['subject' => 'Aniversário de {employee}', 'body' => 'Em {date} é o aniversário de {employee}, da sua equipe.'],
            'email' => ['subject' => 'Aniversário de {employee}', 'body' => "Olá {name}:\n\nEm {organization}, {date} é o aniversário de {employee}, da sua equipe.\n\nVeja as datas da sua equipe aqui: {link}"],
        ],
        'team.anniversary' => [
            'in_app' => ['subject' => '{employee} completa {years} anos na empresa', 'body' => 'Em {date}, {employee}, da sua equipe, completa {years} anos desde a admissão.'],
            'email' => ['subject' => '{employee} completa {years} anos na empresa', 'body' => "Olá {name}:\n\nEm {organization}, em {date}, {employee}, da sua equipe, completa {years} anos desde a admissão.\n\nVeja as datas da sua equipe aqui: {link}"],
        ],
        'contracts.probation_ending' => [
            'in_app' => ['subject' => 'O período de experiência de {employee} termina em breve', 'body' => 'O período de experiência de {employee} termina em {ends_on}. Revise o desempenho antes dessa data.'],
            'email' => ['subject' => 'O período de experiência de {employee} termina em breve', 'body' => "Olá {name}:\n\nEm {organization}, o período de experiência de {employee} termina em {ends_on}. Revise o desempenho e decida antes dessa data.\n\nRevise aqui: {link}"],
        ],
        'contracts.expiring' => [
            'in_app' => ['subject' => 'O contrato de {employee} vence em {days_left} dias', 'body' => 'O contrato de {employee} vence em {ends_on}. {explanation} Decida se será renovado, convertido para prazo indeterminado ou não renovado.'],
            'email' => ['subject' => 'O contrato de {employee} vence em {days_left} dias', 'body' => "Olá {name}:\n\nEm {organization}, o contrato de {employee} vence em {ends_on} (faltam {days_left} dias). {explanation}\n\nDecida se será renovado, convertido para prazo indeterminado ou não renovado: {link}"],
        ],
        'recruiting.stage_task' => [
            'in_app' => ['subject' => 'Tarefa de seleção: {candidate}', 'body' => '{candidate} passou para {stage}. {task}'],
            'email' => ['subject' => 'Tarefa de seleção: {candidate}', 'body' => "Olá {name}:\n\nEm {organization}, {candidate} passou para {stage}. {task}\n\nVeja aqui: {link}"],
        ],
        'recruiting.internal_application' => [
            'in_app' => ['subject' => '{employee} se candidatou a uma vaga interna', 'body' => '{employee} avança no processo da vaga «{title}».'],
            'email' => ['subject' => '{employee} se candidatou a uma vaga interna', 'body' => "Olá {name}:\n\nEm {organization}, {employee}, da sua equipe, avança no processo da vaga interna «{title}».\n\nMais detalhes: {link}"],
        ],
        'contracts.cap_approaching' => [
            'in_app' => ['subject' => '{employee} se aproxima do limite de contratos a prazo', 'body' => 'Ao terminar o contrato que vence em {ends_on}, {employee} fica perto do limite permitido. {explanation} Renovar pode descaracterizar o contrato.'],
            'email' => ['subject' => '{employee} se aproxima do limite de contratos a prazo', 'body' => "Olá {name}:\n\nEm {organization}, ao terminar o contrato que vence em {ends_on}, {employee} fica perto do limite de contratos a prazo. {explanation}\n\nRenovar pode descaracterizar o contrato. Revise aqui: {link}"],
        ],
        'documents.expiring' => [
            'in_app' => ['subject' => '{document} vence em {days_left} dias', 'body' => '{document} ({type}) de {employee} vence em {expires_on}. Solicite ou envie a versão renovada antes dessa data.'],
            'email' => ['subject' => '{document} vence em {days_left} dias', 'body' => "Olá {name}:\n\nEm {organization}, {document} ({type}) de {employee} vence em {expires_on} (faltam {days_left} dias).\n\nSolicite ou envie a versão renovada antes dessa data: {link}"],
        ],
        'documents.expired' => [
            'in_app' => ['subject' => '{document} venceu', 'body' => '{document} ({type}) de {employee} venceu em {expires_on}. Envie a versão vigente para regularizar o prontuário.'],
            'email' => ['subject' => '{document} venceu', 'body' => "Olá {name}:\n\nEm {organization}, {document} ({type}) de {employee} venceu em {expires_on}.\n\nEnvie a versão vigente para regularizar o prontuário: {link}"],
        ],
        'documents.requested' => [
            'in_app' => ['subject' => 'Pedem um documento a você: {document}', 'body' => 'Recursos Humanos pede {document} até {due_on}. {instructions} Envie pelo seu portal, em Meus documentos.'],
            'email' => ['subject' => 'Pedem um documento a você: {document}', 'body' => "Olá {name}:\n\nEm {organization}, Recursos Humanos pede {document} até {due_on}.\n\n{instructions}\n\nEnvie pelo seu portal: {link}"],
        ],
        'documents.rejected' => [
            'in_app' => ['subject' => 'Seu documento {document} foi devolvido', 'body' => 'Recursos Humanos devolveu {document} ({type}): {reason} Envie uma versão corrigida.'],
            'email' => ['subject' => 'Seu documento {document} foi devolvido', 'body' => "Olá {name}:\n\nEm {organization}, Recursos Humanos devolveu {document} ({type}): {reason}\n\nEnvie uma versão corrigida: {link}"],
        ],
        'signatures.requested' => [
            'in_app' => ['subject' => 'Documento para assinar: {document}', 'body' => 'Você tem um documento para assinar: {document}.'],
            'email' => ['subject' => 'Documento para assinar: {document}', 'body' => "Olá {name}:\n\nEm {organization} você tem um documento para assinar: {document}.\n\nRevise e assine aqui: {link}"],
        ],
        'signatures.completed' => [
            'in_app' => ['subject' => 'Assinatura concluída: {document}', 'body' => 'Todos assinaram {document}. O comprovante de assinatura ficou no dossiê.'],
            'email' => ['subject' => 'Assinatura concluída: {document}', 'body' => "Olá {name}:\n\nEm {organization}, todos assinaram {document}. O comprovante de assinatura ficou no dossiê.\n\nVer: {link}"],
        ],
        'signatures.declined' => [
            'in_app' => ['subject' => 'Assinatura recusada: {document}', 'body' => '{signer} recusou assinar {document}: {reason}'],
            'email' => ['subject' => 'Assinatura recusada: {document}', 'body' => "Olá {name}:\n\nEm {organization}, {signer} recusou assinar {document}.\nMotivo: {reason}\n\nVer: {link}"],
        ],
        'certificates.requested' => [
            'in_app' => ['subject' => 'Declaração para emitir: {certificate}', 'body' => '{employee} pediu uma {certificate}. Revise e emita ou recuse.'],
            'email' => ['subject' => 'Declaração para emitir: {certificate}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} pediu uma {certificate} pelo portal.\n\nEmita ou recuse aqui: {link}"],
        ],
        'certificates.issued' => [
            'in_app' => ['subject' => 'Sua {certificate} está pronta', 'body' => 'Sua {certificate} já está nos seus documentos. Baixe quando quiser.'],
            'email' => ['subject' => 'Sua {certificate} está pronta', 'body' => "Olá {name}:\n\nEm {organization}, sua {certificate} foi emitida e ficou nos seus documentos.\n\nBaixe aqui: {link}"],
        ],
        'certificates.rejected' => [
            'in_app' => ['subject' => 'Sua {certificate} não foi emitida', 'body' => 'Recursos Humanos não emitiu sua {certificate}: {reason}'],
            'email' => ['subject' => 'Sua {certificate} não foi emitida', 'body' => "Olá {name}:\n\nEm {organization}, Recursos Humanos não emitiu sua {certificate}: {reason}\n\nVeja suas solicitações aqui: {link}"],
        ],
        'objectives.approval_requested' => [
            'in_app' => ['subject' => 'Objetivo para aprovar: {employee}', 'body' => '{employee} enviou o objetivo “{objective}” para sua aprovação.'],
            'email' => ['subject' => 'Objetivo para aprovar: {employee}', 'body' => "Olá {name},\n\nEm {organization}, {employee} enviou o objetivo “{objective}” para sua aprovação.\n\nRevise aqui: {link}"],
        ],
        'objectives.at_risk' => [
            'in_app' => ['subject' => 'Objetivo em risco: {objective}', 'body' => 'O objetivo “{objective}” de {employee} ficou em risco: {reason}'],
            'email' => ['subject' => 'Objetivo em risco: {objective}', 'body' => "Olá {name},\n\nEm {organization}, o objetivo “{objective}” de {employee} ficou em risco: {reason}\n\nRevise aqui: {link}"],
        ],
        'objectives.stale' => [
            'in_app' => ['subject' => 'Atualize seu objetivo: {objective}', 'body' => 'Seu objetivo “{objective}” está há {days} dias sem atualização de progresso.'],
            'email' => ['subject' => 'Atualize seu objetivo: {objective}', 'body' => "Olá {name},\n\nEm {organization}, seu objetivo “{objective}” está há {days} dias sem atualização de progresso. Registre seu avanço aqui: {link}"],
        ],
        'skills.validation_requested' => [
            'in_app' => ['subject' => 'Habilidade para validar: {employee}', 'body' => '{employee} declarou a habilidade “{skill}” e aguarda sua validação.'],
            'email' => ['subject' => 'Habilidade para validar: {employee}', 'body' => "Olá {name},\n\nEm {organization}, {employee} declarou a habilidade “{skill}” e aguarda sua validação.\n\nRevise aqui: {link}"],
        ],
        'skills.expiring' => [
            'in_app' => ['subject' => 'A vencer: {skill}', 'body' => 'A habilidade ou certificação “{skill}” de {employee} vence ou deve ser revalidada em {date}.'],
            'email' => ['subject' => 'A vencer: {skill}', 'body' => "Olá {name},\n\nEm {organization}, a habilidade ou certificação “{skill}” de {employee} vence ou deve ser revalidada em {date}.\n\nRevise aqui: {link}"],
        ],
        'learning.course_assigned' => [
            'in_app' => ['subject' => 'Novo curso: {course}', 'body' => 'Você recebeu o curso «{course}». Prazo: {due_on}.'],
            'email' => ['subject' => 'Novo curso: {course}', 'body' => "Olá {name}:\n\nNa {organization} você recebeu o curso «{course}». Prazo: {due_on}.\n\nComece aqui: {link}"],
        ],
        'learning.course_due_soon' => [
            'in_app' => ['subject' => 'Curso a vencer: {course}', 'body' => 'O curso «{course}» vence em {due_on}.'],
            'email' => ['subject' => 'Curso a vencer: {course}', 'body' => "Olá {name}:\n\nNa {organization}, o curso «{course}» vence em {due_on}.\n\nContinue aqui: {link}"],
        ],
        'learning.course_overdue' => [
            'in_app' => ['subject' => 'Curso vencido: {course}', 'body' => 'O curso «{course}» de {employee} venceu em {due_on} sem ser concluído.'],
            'email' => ['subject' => 'Curso vencido: {course}', 'body' => "Olá {name}:\n\nNa {organization}, o curso «{course}» de {employee} venceu em {due_on} sem ser concluído.\n\nVeja aqui: {link}"],
        ],
        'learning.certificate_expiring' => [
            'in_app' => ['subject' => 'Certificado a vencer: {certificate}', 'body' => 'O certificado «{certificate}» de {employee} vence em {date}.'],
            'email' => ['subject' => 'Certificado a vencer: {certificate}', 'body' => "Olá {name}:\n\nNa {organization}, o certificado «{certificate}» de {employee} vence em {date}. A inscrição de recertificação foi criada.\n\nVeja aqui: {link}"],
        ],
        'grievances.assigned' => [
            'in_app' => ['subject' => 'Caso designado: {case}', 'body' => 'Você foi designado ao caso {case}. Revise-o no canal de denúncias.'],
            'email' => ['subject' => 'Caso designado: {case}', 'body' => "Olá {name}:\n\nEm {organization}: Você foi designado ao caso {case}. Revise-o no canal de denúncias.\n\nVeja aqui: {link}"],
        ],
        'grievances.deadline_due' => [
            'in_app' => ['subject' => 'Prazo a vencer: {case}', 'body' => 'O prazo «{deadline}» do caso {case} vence em {due_on}.'],
            'email' => ['subject' => 'Prazo a vencer: {case}', 'body' => "Olá {name}:\n\nEm {organization}: O prazo «{deadline}» do caso {case} vence em {due_on}.\n\nVeja aqui: {link}"],
        ],
        'grievances.deadline_overdue' => [
            'in_app' => ['subject' => 'Prazo vencido: {case}', 'body' => 'O prazo «{deadline}» do caso {case} venceu em {due_on} sem o ato.'],
            'email' => ['subject' => 'Prazo vencido: {case}', 'body' => "Olá {name}:\n\nEm {organization}: O prazo «{deadline}» do caso {case} venceu em {due_on} sem o ato.\n\nVeja aqui: {link}"],
        ],
        'grievances.pending_admission' => [
            'in_app' => ['subject' => 'Denúncias a admitir: {count}', 'body' => 'Há {count} denúncias recebidas aguardando admissão.'],
            'email' => ['subject' => 'Denúncias a admitir: {count}', 'body' => "Olá {name}:\n\nEm {organization}: Há {count} denúncias recebidas aguardando admissão.\n\nVeja aqui: {link}"],
        ],
        'grievances.reporter_message' => [
            'in_app' => ['subject' => 'Nova mensagem em {case}', 'body' => 'O denunciante escreveu no caso {case}.'],
            'email' => ['subject' => 'Nova mensagem em {case}', 'body' => "Olá {name}:\n\nEm {organization}: O denunciante escreveu no caso {case}.\n\nVeja aqui: {link}"],
        ],
        'discipline.charge_notified' => [
            'in_app' => ['subject' => 'Imputação {case}', 'body' => 'Você foi notificado de uma imputação. Pode apresentar defesa até {due_on}.'],
            'email' => ['subject' => 'Imputação {case}', 'body' => "Olá {name}:\n\nEm {organization}: Você foi notificado de uma imputação. Pode apresentar defesa até {due_on}.\n\nVeja aqui: {link}"],
        ],
        'discipline.defense_reminder' => [
            'in_app' => ['subject' => 'Defesa a vencer: {case}', 'body' => 'O prazo de defesa do caso {case} vence em {due_on}.'],
            'email' => ['subject' => 'Defesa a vencer: {case}', 'body' => "Olá {name}:\n\nEm {organization}: O prazo de defesa do caso {case} vence em {due_on}.\n\nVeja aqui: {link}"],
        ],
        'discipline.defense_received' => [
            'in_app' => ['subject' => 'Defesa recebida: {case}', 'body' => 'A defesa do caso {case} foi recebida.'],
            'email' => ['subject' => 'Defesa recebida: {case}', 'body' => "Olá {name}:\n\nEm {organization}: A defesa do caso {case} foi recebida.\n\nVeja aqui: {link}"],
        ],
        'discipline.measure_notified' => [
            'in_app' => ['subject' => 'Medida comunicada: {case}', 'body' => 'A medida do caso {case} foi comunicada.'],
            'email' => ['subject' => 'Medida comunicada: {case}', 'body' => "Olá {name}:\n\nEm {organization}: A medida do caso {case} foi comunicada.\n\nVeja aqui: {link}"],
        ],
        'discipline.reported' => [
            'in_app' => ['subject' => 'Fato reportado: {case}', 'body' => 'Um gestor reportou um fato; o caso {case} foi aberto.'],
            'email' => ['subject' => 'Fato reportado: {case}', 'body' => "Olá {name}:\n\nEm {organization}: Um gestor reportou um fato; o caso {case} foi aberto.\n\nVeja aqui: {link}"],
        ],
        'surveys.invited' => [
            'in_app' => ['subject' => 'Nova pesquisa: {survey}', 'body' => 'Convidamos você a responder a pesquisa «{survey}». Fecha em {closes_on}.'],
            'email' => ['subject' => 'Sua opinião conta: {survey}', 'body' => "Olá {name}:\n\nNa {organization}, convidamos você a responder a pesquisa «{survey}». Fecha em {closes_on}.\n\nResponda aqui: {link}"],
        ],
        'surveys.reminder' => [
            'in_app' => ['subject' => 'Lembrete: {survey}', 'body' => 'A pesquisa «{survey}» continua aberta até {closes_on}.'],
            'email' => ['subject' => 'Lembrete: {survey}', 'body' => "Olá {name}:\n\nNa {organization}, a pesquisa «{survey}» continua aberta até {closes_on}. Se você já respondeu, ignore esta mensagem.\n\nResponda aqui: {link}"],
        ],
        'surveys.action_plan_overdue' => [
            'in_app' => ['subject' => 'Plano de ação vencido: {plan}', 'body' => 'O plano de ação «{plan}» venceu em {due_on} sem ser concluído.'],
            'email' => ['subject' => 'Plano de ação vencido: {plan}', 'body' => "Olá {name}:\n\nNa {organization}, o plano de ação «{plan}» venceu em {due_on} sem ser concluído.\n\nVeja aqui: {link}"],
        ],
        'attendance.outside_geofence' => [
            'in_app' => ['subject' => 'Registro fora da área: {employee}', 'body' => '{employee} registrou o ponto às {time} fora da área permitida ({distance}).'],
            'email' => ['subject' => 'Registro fora da área: {employee}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} registrou o ponto às {time} fora da área permitida ({distance}). O registro ficou com observação.\n\nVeja aqui: {link}"],
        ],
        'shifts.published' => [
            'in_app' => ['subject' => 'Seu horário de {from} a {to} foi publicado', 'body' => 'Seus turnos de {from} a {to} ({days} dias) já estão disponíveis.'],
            'email' => ['subject' => 'Seu horário de {from} a {to} foi publicado', 'body' => "Olá {name}:\n\nEm {organization}, seus turnos de {from} a {to} ({days} dias) foram publicados.\n\nVeja aqui: {link}"],
        ],
        'shifts.changed' => [
            'in_app' => ['subject' => 'Seu turno de {date} mudou', 'body' => 'Seu turno de {date} agora é: {shift}. {reason}'],
            'email' => ['subject' => 'Seu turno de {date} mudou', 'body' => "Olá {name}:\n\nEm {organization}, seu turno de {date} mudou. Agora é: {shift}. {reason}\n\nVeja seu horário aqui: {link}"],
        ],
        'shifts.swap_requested' => [
            'in_app' => ['subject' => '{employee} propõe trocar o turno de {date}', 'body' => '{employee} quer trocar o turno de {date} com você. Aceite ou recuse no seu horário.'],
            'email' => ['subject' => '{employee} propõe trocar o turno de {date}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} propõe trocar o turno de {date} com você.\n\nResponda aqui: {link}"],
        ],
        'shifts.swap_decided' => [
            'in_app' => ['subject' => 'Troca de turno de {date}: {outcome}', 'body' => 'A troca de turno de {date} foi {outcome}.'],
            'email' => ['subject' => 'Troca de turno de {date}: {outcome}', 'body' => "Olá {name}:\n\nEm {organization}, a troca de turno de {date} foi {outcome}.\n\nVeja seu horário aqui: {link}"],
        ],
        'vacations.accumulation' => [
            'in_app' => ['subject' => 'Férias acumuladas de {employee}', 'body' => '{explanation}'],
            'email' => ['subject' => 'Férias acumuladas de {employee}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} tem férias a gozar: {explanation}\n\nVeja aqui: {link}"],
        ],
        'integration.paused' => [
            'in_app' => ['subject' => 'A integração «{integration}» foi pausada', 'body' => 'A integração «{integration}» falhou {failures} vezes seguidas e foi pausada. Revise os erros e reative-a.'],
            'email' => ['subject' => 'A integração «{integration}» foi pausada', 'body' => "Olá {name}:\n\nEm {organization}, a integração «{integration}» falhou {failures} vezes seguidas e foi pausada. Nenhum dado foi perdido: sincroniza ao reativá-la.\n\nRevise aqui: {link}"],
        ],
        'remote_work.response_due' => [
            'in_app' => ['subject' => 'Responda a solicitação de teletrabalho de {employee}', 'body' => 'O prazo para responder a solicitação de teletrabalho de {employee} vence em {due_on}.'],
            'email' => ['subject' => 'A solicitação de teletrabalho de {employee} vence em {due_on}', 'body' => "Olá {name}:\n\nNa {organization}, o prazo para responder a solicitação de teletrabalho de {employee} vence em {due_on}.\n\nResponda aqui: {link}"],
        ],
        'help.article_review_due' => [
            'in_app' => ['subject' => 'Revise «{title}»', 'body' => 'O artigo «{title}» da ajuda da sua organização tem revisão em {review_on}. Ficou marcado para revisão e continua visível.'],
            'email' => ['subject' => 'Hora de revisar «{title}»', 'body' => "Olá {name}:\n\nEm {organization}, o artigo «{title}» da ajuda tem revisão em {review_on}. Continua visível para o público enquanto você o revisa.\n\nRevise aqui: {link}"],
        ],
        'performance.review_assigned' => [
            'in_app' => ['subject' => 'Avaliação de {evaluee} em “{cycle}”', 'body' => 'Você deve avaliar {evaluee} no ciclo “{cycle}”. Prazo: {due_on}.'],
            'email' => ['subject' => 'Avaliação de {evaluee} em “{cycle}”', 'body' => "Olá {name}:\n\nNa {organization}, você deve avaliar {evaluee} no ciclo “{cycle}”. O prazo vence em {due_on}.\n\nComece aqui: {link}"],
        ],
        'performance.review_reminder' => [
            'in_app' => ['subject' => 'Você tem {pending} avaliações pendentes', 'body' => 'No ciclo “{cycle}” faltam {pending} avaliações. Prazo: {due_on}.'],
            'email' => ['subject' => 'Você tem {pending} avaliações pendentes', 'body' => "Olá {name}:\n\nNa {organization}, no ciclo “{cycle}” faltam {pending} avaliações. O prazo vence em {due_on}.\n\nConclua aqui: {link}"],
        ],
        'announcements.published' => [
            'in_app' => ['subject' => 'Nova publicação: {title}', 'body' => 'Há uma nova publicação para você: «{title}».'],
            'email' => ['subject' => 'Nova publicação: {title}', 'body' => "Olá {name}:\n\nEm {organization} há uma nova publicação para você: «{title}».\n\nLeia aqui: {link}"],
        ],
        'announcements.published_email' => [
            'in_app' => ['subject' => 'Nova publicação: {title}', 'body' => 'Há uma nova publicação para você: «{title}».'],
            'email' => ['subject' => 'Nova publicação: {title}', 'body' => "Olá {name}:\n\nEm {organization} há uma nova publicação para você: «{title}».\n\nLeia aqui: {link}"],
        ],
        'announcements.ack_required' => [
            'in_app' => ['subject' => 'Confirme a leitura: {title}', 'body' => 'Você tem um comunicado para ler e confirmar: «{title}».'],
            'email' => ['subject' => 'Confirme a leitura: {title}', 'body' => "Olá {name}:\n\nEm {organization} foi publicado um comunicado que você deve ler e confirmar: «{title}».\n\nConfirme aqui: {link}"],
        ],
        'announcements.ack_reminder' => [
            'in_app' => ['subject' => 'Falta sua confirmação: {title}', 'body' => 'Você ainda não confirmou a leitura de «{title}».'],
            'email' => ['subject' => 'Falta sua confirmação: {title}', 'body' => "Olá {name}:\n\nEm {organization} você ainda não confirmou a leitura do comunicado «{title}».\n\nConfirme aqui: {link}"],
        ],
        'announcements.ack_escalated' => [
            'in_app' => ['subject' => '{employee} não confirmou: {title}', 'body' => '{employee} ainda não confirmou a leitura de «{title}».'],
            'email' => ['subject' => '{employee} não confirmou: {title}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} ainda não confirmou a leitura do comunicado «{title}» apesar do lembrete.\n\nVeja o acompanhamento aqui: {link}"],
        ],
        'announcements.event_cancelled' => [
            'in_app' => ['subject' => 'Evento cancelado: {title}', 'body' => 'O evento «{title}» foi cancelado. Motivo: {reason}.'],
            'email' => ['subject' => 'Evento cancelado: {title}', 'body' => "Olá {name}:\n\nEm {organization} o evento «{title}» em que você estava inscrito foi cancelado. Motivo: {reason}.\n\nMais informações: {link}"],
        ],
        'performance.results_published' => [
            'in_app' => ['subject' => 'Seus resultados de “{cycle}” foram publicados', 'body' => 'Você já pode ver seus resultados do ciclo “{cycle}” e confirmar a ciência.'],
            'email' => ['subject' => 'Seus resultados de “{cycle}” foram publicados', 'body' => "Olá {name}:\n\nNa {organization}, seus resultados do ciclo “{cycle}” foram publicados. Revise e confirme a ciência aqui: {link}"],
        ],
        'tickets.created' => [
            'in_app' => ['subject' => 'Nova solicitação {number}: {subject}', 'body' => '{employee} enviou uma solicitação de {category}: {subject}.'],
            'email' => ['subject' => 'Nova solicitação {number}: {subject}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} enviou a solicitação {number} ({category}): {subject}.\n\nAtenda aqui: {link}"],
        ],
        'tickets.replied' => [
            'in_app' => ['subject' => '{employee} respondeu a solicitação {number}', 'body' => '{employee} acrescentou informações a {number}: {subject}.'],
            'email' => ['subject' => '{employee} respondeu a solicitação {number}', 'body' => "Olá {name}:\n\nEm {organization}, {employee} respondeu a solicitação {number}: {subject}.\n\nVeja aqui: {link}"],
        ],
        'tickets.updated' => [
            'in_app' => ['subject' => 'Sua solicitação {number} mudou', 'body' => '{number} · {subject}: {status}.'],
            'email' => ['subject' => 'Sua solicitação {number} mudou', 'body' => "Olá {name}:\n\nEm {organization}, sua solicitação {number} ({subject}) agora está: {status}.\n\nVeja o detalhe aqui: {link}"],
        ],
        'tickets.sla_warning' => [
            'in_app' => ['subject' => 'A solicitação {number} está para vencer', 'body' => '{number} · {subject} vence em {due_at} (fila {queue}).'],
            'email' => ['subject' => 'A solicitação {number} está para vencer', 'body' => "Olá {name}:\n\nEm {organization}, a solicitação {number} ({subject}) da fila {queue} está para vencer o prazo: {due_at}.\n\nAtenda aqui: {link}"],
        ],
        'tickets.sla_breached' => [
            'in_app' => ['subject' => 'A solicitação {number} venceu o prazo', 'body' => '{number} · {subject} venceu em {due_at} (fila {queue}).'],
            'email' => ['subject' => 'A solicitação {number} venceu o prazo', 'body' => "Olá {name}:\n\nEm {organization}, a solicitação {number} ({subject}) da fila {queue} venceu o prazo em {due_at} e foi escalada.\n\nRevise aqui: {link}"],
        ],
        'tickets.auto_closed' => [
            'in_app' => ['subject' => 'Sua solicitação {number} foi encerrada', 'body' => '{number} · {subject} foi encerrada por falta de resposta. Se ainda precisar, crie uma nova a partir da encerrada.'],
            'email' => ['subject' => 'Sua solicitação {number} foi encerrada', 'body' => "Olá {name}:\n\nEm {organization}, sua solicitação {number} ({subject}) foi encerrada automaticamente porque o prazo passou sem resposta. Se ainda precisar, crie uma nova vinculada a partir do detalhe: {link}"],
        ],
        'tickets.satisfaction' => [
            'in_app' => ['subject' => 'Como foi o atendimento em {number}?', 'body' => 'Avalie o atendimento da sua solicitação {number}: {subject}.'],
            'email' => ['subject' => 'Como foi o atendimento em {number}?', 'body' => "Olá {name}:\n\nEm {organization}, sua solicitação {number} ({subject}) foi encerrada. Conte como foi o atendimento aqui: {link}"],
        ],
        'billing.invoice_issued' => [
            'in_app' => ['subject' => 'Nova fatura do GestiaHR', 'body' => 'Fatura {number} de {total}, vence em {due_on}.'],
            'email' => ['subject' => 'Sua fatura do GestiaHR {number}', 'body' => "Olá {name}:\n\nEmitimos a fatura eletrônica {number} de {organization} no valor de {total}, com vencimento em {due_on}.\n\nVeja seu extrato aqui: {link}"],
        ],
        'billing.due_soon' => [
            'in_app' => ['subject' => 'Uma fatura vence em breve', 'body' => 'A fatura {number} de {total} vence em {due_on}.'],
            'email' => ['subject' => 'Sua fatura {number} vence em {due_on}', 'body' => "Olá {name}:\n\nA fatura {number} de {organization} no valor de {total} vence em {due_on}. Se já pagou, não é preciso fazer nada.\n\nVeja seu extrato aqui: {link}"],
        ],
        'billing.overdue' => [
            'in_app' => ['subject' => 'Você tem uma fatura vencida', 'body' => 'A fatura {number} de {total} venceu em {due_on}. Se continuar sem pagamento, a organização será suspensa em {suspend_on}.'],
            'email' => ['subject' => 'Fatura vencida: {number}', 'body' => "Olá {name}:\n\nA fatura {number} de {organization} no valor de {total} venceu em {due_on}. Se continuar sem pagamento, a organização será suspensa em {suspend_on}: ninguém poderá operar até regularizar, e os dados são mantidos.\n\nVeja seu extrato aqui: {link}"],
        ],
        'payslips.published' => [
            'in_app' => ['subject' => 'Seu holerite de {period} está disponível', 'body' => 'Você já pode ver e baixar seu holerite de {period} no seu portal.'],
            'email' => ['subject' => 'Seu holerite de {period} está disponível', 'body' => "Olá {name}:\n\nEm {organization}, seu holerite de {period} já está no seu portal.\n\nVeja aqui: {link}"],
        ],
        'payslips.acknowledgement_pending' => [
            'in_app' => ['subject' => 'Confirme o recebimento do holerite de {period}', 'body' => 'Sua empresa pede que confirme que recebeu o holerite de {period}.'],
            'email' => ['subject' => 'Confirme o recebimento do holerite de {period}', 'body' => "Olá {name}:\n\nEm {organization}, falta confirmar o recebimento do seu holerite de {period}.\n\nConfirme aqui: {link}"],
        ],
        'payroll.obligation_due' => [
            'in_app' => ['subject' => '{obligation} de {company} vence em breve', 'body' => '{obligation} de {company} vence em {due_on}.'],
            'email' => ['subject' => '{obligation} de {company} vence em breve', 'body' => "Olá {name}:\n\nEm {organization}, {obligation} de {company} vence em {due_on}. Veja o painel de obrigações: {link}"],
        ],
        'payroll.obligation_overdue' => [
            'in_app' => ['subject' => '{obligation} de {company} está vencida', 'body' => '{obligation} de {company} venceu em {due_on} e não consta como cumprida.'],
            'email' => ['subject' => '{obligation} de {company} está vencida', 'body' => "Olá {name}:\n\nEm {organization}, {obligation} de {company} venceu em {due_on} e não consta como cumprida. Veja aqui: {link}"],
        ],
        'payroll.legal_update' => [
            'in_app' => ['subject' => 'Novidade normativa: {title}', 'body' => 'Vigente desde {valid_from} ({legal_source}). Veja o detalhe em Parâmetros legais.'],
            'email' => ['subject' => 'Novidade normativa: {title}', 'body' => "Olá {name}:\n\nFoi publicada uma atualização de parâmetros legais que se aplica a {organization}: {title}, vigente desde {valid_from} ({legal_source}).\n\nVeja o detalhe aqui: {link}"],
        ],
        'payroll.legal_update_open_period' => [
            'in_app' => ['subject' => 'Novidade normativa em um período aberto', 'body' => '{title}, vigente desde {valid_from}, afeta {open_periods} período(s) de folha aberto(s). Simule antes de fechar.'],
            'email' => ['subject' => 'Novidade normativa em um período aberto: {title}', 'body' => "Olá {name}:\n\nFoi publicada {title} ({legal_source}), vigente desde {valid_from}. Afeta {open_periods} período(s) de folha aberto(s) de {organization}: simule a diferença antes de fechar. Períodos fechados não são recalculados.\n\nVeja o detalhe aqui: {link}"],
        ],
        'limits.warning' => [
            'in_app' => ['subject' => 'Você está perto de um limite do plano', 'body' => '{metric}: {current} de {limit} ({percent} %). Revise o consumo antes de chegar ao limite.'],
            'email' => ['subject' => 'Sua organização está perto de um limite do plano', 'body' => "Olá {name}:\n\nEm {organization}, {metric} está em {current} de {limit} ({percent} %). Ao chegar ao limite, não será possível fazer novos cadastros ou envios; o que já existe continua funcionando.\n\nVeja o consumo e como ampliá-lo aqui: {link}"],
        ],
        'sst.incident_reported' => [
            'in_app' => ['subject' => 'Novo relato de SST {number}', 'body' => 'Foi relatado {kind} ({number}). Revise e classifique.'],
            'email' => ['subject' => 'Novo relato de SST {number}', 'body' => "Olá {name}:\n\nFoi relatado {kind} com o número {number} em {organization}. Revise e classifique aqui: {link}"],
        ],
        'sst.investigation_assigned' => [
            'in_app' => ['subject' => 'Você recebeu a investigação {number}', 'body' => 'Você é responsável por investigar o incidente {number}.'],
            'email' => ['subject' => 'Você recebeu a investigação {number}', 'body' => "Olá {name}:\n\nVocê recebeu a investigação do incidente {number} em {organization}. Veja aqui: {link}"],
        ],
        'sst.corrective_action_overdue' => [
            'in_app' => ['subject' => 'Medida corretiva vencida', 'body' => 'A medida «{description}» venceu em {due_on} sem ser executada.'],
            'email' => ['subject' => 'Medida corretiva vencida', 'body' => "Olá {name}:\n\nA medida corretiva «{description}» venceu em {due_on} sem ser executada. Revise aqui: {link}"],
        ],
        'sst.corrective_action_escalated' => [
            'in_app' => ['subject' => 'Medida corretiva escalada', 'body' => 'A medida «{description}» está vencida há {days} dias (venceu em {due_on}).'],
            'email' => ['subject' => 'Medida corretiva escalada', 'body' => "Olá {name}:\n\nA medida corretiva «{description}» está vencida há {days} dias desde {due_on} e foi escalada. Revise aqui: {link}"],
        ],
        'sst.exam_expiring' => [
            'in_app' => ['subject' => 'Exame médico ocupacional a vencer', 'body' => 'O exame de {employee} vence em {due_on}.'],
            'email' => ['subject' => 'Exame médico ocupacional a vencer', 'body' => "Olá {name}:\n\nO exame médico ocupacional de {employee} vence em {due_on}. Agende aqui: {link}"],
        ],
        'sst.meeting_called' => [
            'in_app' => ['subject' => 'Convocação de reunião da comissão de SST', 'body' => 'Reunião {kind} da comissão em {date}.'],
            'email' => ['subject' => 'Convocação de reunião da comissão de SST', 'body' => "Olá {name}:\n\nFoi convocada a reunião {kind} da comissão de SST para {date}. Veja a pauta aqui: {link}"],
        ],
        'sst.vacancy_proposed' => [
            'in_app' => ['subject' => 'Vacância proposta na comissão de SST', 'body' => '{employee}: {reason}'],
            'email' => ['subject' => 'Vacância proposta na comissão de SST', 'body' => "Olá {name}:\n\nPropõe-se a vacância de {employee} na comissão de SST: {reason}. Revise aqui: {link}"],
        ],
        'limits.reached' => [
            'in_app' => ['subject' => 'Você atingiu um limite do plano', 'body' => '{metric}: {current} de {limit}. Novos cadastros ou envios ficam bloqueados até ampliar o plano ou liberar espaço.'],
            'email' => ['subject' => 'Sua organização atingiu um limite do plano', 'body' => "Olá {name}:\n\nEm {organization}, {metric} chegou a {current} de {limit}. A partir de agora não é possível fazer novos cadastros ou envios desse tipo; tudo o que foi registrado continua disponível.\n\nAmplie o plano ou adicione um complemento aqui: {link}"],
        ],
        'onboarding.task_overdue' => [
            'in_app' => ['subject' => 'Tarefa de onboarding vencida: {title}', 'body' => 'A tarefa «{title}» do ingresso de {employee} venceu há {days} dias.'],
            'email' => ['subject' => 'Tarefa de onboarding vencida: {title}', 'body' => "Olá {name}:\n\nEm {organization}, a tarefa «{title}» do ingresso de {employee} venceu há {days} dias. Conclua-a aqui: {link}"],
        ],
        'onboarding.task_escalated' => [
            'in_app' => ['subject' => 'Onboarding atrasado: {employee}', 'body' => 'A tarefa «{title}» do ingresso de {employee} continua sem conclusão {days} dias após vencer.'],
            'email' => ['subject' => 'Onboarding atrasado: {employee}', 'body' => "Olá {name}:\n\nEm {organization}, a tarefa «{title}» do ingresso de {employee} continua sem conclusão {days} dias após vencer.\n\nReveja o processo aqui: {link}"],
        ],
        'onboarding.probation_review' => [
            'in_app' => ['subject' => 'Avalie o período de experiência de {employee}', 'body' => 'O período de experiência de {employee} termina em {ends_on}. Conclua a avaliação e sua recomendação.'],
            'email' => ['subject' => 'Avalie o período de experiência de {employee}', 'body' => "Olá {name}:\n\nEm {organization}, o período de experiência de {employee} termina em {ends_on}. Conclua a avaliação e sua recomendação aqui: {link}"],
        ],
        'onboarding.probation_to_decide' => [
            'in_app' => ['subject' => 'Período de experiência a decidir: {employee}', 'body' => 'O gestor de {employee} enviou a avaliação do período de experiência (vence em {ends_on}) com a recomendação: {recommendation}.'],
            'email' => ['subject' => 'Período de experiência a decidir: {employee}', 'body' => "Olá {name}:\n\nEm {organization}, o gestor de {employee} enviou a avaliação do período de experiência (vence em {ends_on}) com a recomendação: {recommendation}.\n\nRegistre a decisão aqui: {link}"],
        ],
        'one_on_ones.commitment_overdue' => [
            'in_app' => ['subject' => 'Compromisso vencido: {commitment}', 'body' => 'O compromisso «{commitment}» da sua reunião 1:1 venceu em {due_on}.'],
            'email' => ['subject' => 'Compromisso vencido: {commitment}', 'body' => "Olá {name}:\n\nEm {organization}, o compromisso «{commitment}» da sua reunião 1:1 venceu em {due_on}.\n\nReveja-o aqui: {link}"],
        ],
        'one_on_ones.reminder' => [
            'in_app' => ['subject' => 'Agende sua 1:1 com {person}', 'body' => 'Já se passaram {days} dias sem uma reunião 1:1 com {person}.'],
            'email' => ['subject' => 'Agende sua 1:1 com {person}', 'body' => "Olá {name}:\n\nEm {organization}, já se passaram {days} dias sem uma reunião 1:1 com {person}. Agende-a aqui: {link}"],
        ],
        'feedback.requested' => [
            'in_app' => ['subject' => '{requester} pede seu feedback', 'body' => '{requester} pede seu feedback sobre {about}.'],
            'email' => ['subject' => '{requester} pede seu feedback', 'body' => "Olá {name}:\n\nEm {organization}, {requester} pede seu feedback sobre {about}.\n\nResponda aqui: {link}"],
        ],
        'feedback.received' => [
            'in_app' => ['subject' => 'Você recebeu feedback', 'body' => '{author} deixou um feedback para você.'],
        ],
        'benefit.enrollment_decided' => [
            'in_app' => ['subject' => 'Sua inscrição em {benefit}: {decision}', 'body' => 'Sua inscrição no benefício {benefit} foi {decision}.'],
            'email' => ['subject' => 'Sua inscrição em {benefit}: {decision}', 'body' => "Olá {name}:\n\nSua inscrição no benefício {benefit} foi {decision} em {organization}.\n\nVeja aqui: {link}"],
        ],
        'recognition.received' => [
            'in_app' => ['subject' => '{giver} reconheceu {recipients}', 'body' => '{giver} reconheceu {recipients} por {value}.'],
            'email' => ['subject' => '{giver} reconheceu {recipients}', 'body' => "Olá {name}:\n\nEm {organization}, {giver} reconheceu {recipients} por {value}.\n\nVeja aqui: {link}"],
        ],
        'recognition.hidden' => [
            'in_app' => ['subject' => 'Seu reconhecimento foi ocultado', 'body' => 'O RH ocultou seu reconhecimento do mural: «{reason}».'],
        ],
        'asset.assigned' => [
            'in_app' => ['subject' => 'Você tem um ativo atribuído: {asset}', 'body' => 'Assine o termo de entrega de {asset} em Meus ativos.'],
            'email' => ['subject' => 'Você tem um ativo atribuído: {asset}', 'body' => "Olá {name}:\n\nAssine o termo de entrega de {asset} em Meus ativos.\n\nVeja aqui: {link}"],
        ],
        'ppe.delivery_to_sign' => [
            'in_app' => ['subject' => 'Entrega de EPI para assinar', 'body' => 'Assine a entrega de equipamento de proteção de {date}.'],
        ],
        'expense.submitted' => [
            'in_app' => ['subject' => 'Relatório de despesas {number} para aprovar', 'body' => '{employee} enviou o relatório de despesas {number}.'],
            'email' => ['subject' => 'Relatório de despesas {number} para aprovar', 'body' => "Olá {name}:\n\n{employee} enviou o relatório de despesas {number}.\n\nVeja aqui: {link}"],
        ],
        'expense.decided' => [
            'in_app' => ['subject' => 'Seu relatório de despesas {number}: {decision}', 'body' => 'Seu relatório de despesas {number} foi {decision}.'],
            'email' => ['subject' => 'Seu relatório de despesas {number}: {decision}', 'body' => "Olá {name}:\n\nSeu relatório de despesas {number} foi {decision}.\n\nVeja aqui: {link}"],
        ],
        'advance.requested' => [
            'in_app' => ['subject' => 'Adiantamento de viagem para aprovar', 'body' => '{employee} pediu um adiantamento para viajar a {destination}.'],
            'email' => ['subject' => 'Adiantamento de viagem para aprovar', 'body' => "Olá {name}:\n\n{employee} pediu um adiantamento para viajar a {destination}.\n\nVeja aqui: {link}"],
        ],
        'advance.decided' => [
            'in_app' => ['subject' => 'Seu adiantamento de viagem: {decision}', 'body' => 'Seu adiantamento de viagem foi {decision}.'],
            'email' => ['subject' => 'Seu adiantamento de viagem: {decision}', 'body' => "Olá {name}:\n\nSeu adiantamento de viagem foi {decision}.\n\nVeja aqui: {link}"],
        ],
        'advance.overdue' => [
            'in_app' => ['subject' => 'Adiantamento vencido sem prestação de contas', 'body' => 'O adiantamento de {employee} deveria ter sido prestado até {date}.'],
            'email' => ['subject' => 'Adiantamento vencido sem prestação de contas', 'body' => "Olá {name}:\n\nO adiantamento de {employee} deveria ter sido prestado até {date}.\n\nVeja aqui: {link}"],
        ],
    ],
    'subject_types' => [
        'report_run' => 'execução de relatório',
        'report_definition' => 'relatório',
        'sst_incident' => 'incidente de SST',
        'corrective_action' => 'medida corretiva',
        'occupational_exam' => 'exame médico',
        'sst_committee_meeting' => 'reunião da comissão',
        'sst_committee' => 'comissão de SST',
        'asset_assignment' => 'ativo',
        'ppe_delivery' => 'entrega de EPI',
        'expense_report' => 'relatório de despesas',
        'expense_advance' => 'adiantamento de viagem',
        'benefit_enrollment' => 'benefício',
        'recognition' => 'reconhecimento',
        'vacation_request' => 'férias',
        'permission_request' => 'licença',
        'overtime_request' => 'horas extras',
        'expense_report' => 'despesas',
        'job_requisition' => 'requisição de pessoal',
        'position_request' => 'nova posição',
        'compensation_change' => 'alteração de remuneração',
        'shift_swap' => 'troca de turno',
        'certificate_request' => 'declaração',
        'other' => 'solicitação',
    ],
    'invalid_variables' => 'Variáveis não permitidas: :vars. Use apenas: :allowed.',
    'unknown_category' => 'Tipo de aviso desconhecido.',
    'mandatory_in_app' => 'Este aviso é obrigatório e não pode ser desativado no aplicativo.',
    'template_exists' => 'Já existe um modelo para esse aviso, canal e idioma.',
    'unsupported_channel' => 'Esse canal ainda não está disponível.',
    // NOT-5 · Mensajes directos por SMS y WhatsApp (variables entre llaves).
    'messages' => [
        'people.bank_account_requested' => [
            'sms' => '{organization}: a conta terminada em {last4} foi cadastrada para seus pagamentos. Se não foi você, avise o RH.',
            'whatsapp' => '{organization}: a conta terminada em {last4} foi cadastrada para seus pagamentos. Se não foi você, avise o RH.',
        ],
        'people.bank_account_changed' => [
            'sms' => '{organization}: seus pagamentos irão para a conta terminada em {last4}. Se não foi você, avise o RH.',
            'whatsapp' => '{organization}: seus pagamentos irão para a conta terminada em {last4}. Se não foi você, avise o RH.',
        ],
        'identity.login_code' => [
            'sms' => 'GestiaHR: seu código de acesso é {code}. Vence em {minutes} minutos. Não o compartilhe.',
            'whatsapp' => 'GestiaHR: seu código de acesso é {code}. Vence em {minutes} minutos. Não o compartilhe.',
        ],
        'identity.activation_code' => [
            'sms' => 'GestiaHR: seu código para ativar a conta é {code}. Vence em {hours} horas. Entre com seu documento e este código.',
            'whatsapp' => 'GestiaHR: seu código para ativar a conta é {code}. Vence em {hours} horas. Entre com seu documento e este código.',
        ],
        'whatsapp.approval_requested' => [
            'sms' => '{organization}: {requester} pede férias de {from} a {to} ({days} dias). Responda SIM {code} para aprovar ou NÃO {code} e o motivo para rejeitar.',
            'whatsapp' => '{organization}: {requester} pede férias de {from} a {to} ({days} dias). Responda SIM {code} para aprovar ou NÃO {code} e o motivo para rejeitar.',
        ],
        'notifications.notice' => [
            'sms' => '{organization}: {title}. Entre para ver: {link}',
            'whatsapp' => '{organization}: {title}. Entre para ver: {link}',
        ],
    ],
    'approval_only_whatsapp' => 'Somente os modelos de WhatsApp precisam da aprovação do provedor.',
    'approval_reset' => 'O modelo mudou e precisa ser aprovado de novo antes de ser usado no WhatsApp.',
    'sender' => [
        'invalid_address' => 'Informe um e-mail válido para o remetente.',
        'nothing_to_verify' => 'A organização usa o remetente da plataforma: não há nada para verificar.',
        'already_verified' => 'O remetente já está verificado.',
    ],
    'bounce' => [
        'nothing_to_clear' => 'Este envio não tem um endereço devolvido para reativar.',
        'invalid_signature' => 'A assinatura do provedor não é válida.',
    ],
    // NOT-4 · El aviso push solo invita a abrir la aplicación (RN-NOT-02).
    'push' => ['title' => 'Novidade em :organization', 'body' => 'Você tem um aviso novo. Abra-o no GestiaHR.'],
];
