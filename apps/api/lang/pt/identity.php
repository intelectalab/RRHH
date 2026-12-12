<?php

return [
    'password_reset' => [
        'subject' => 'Recupere sua senha do GestiaHR',
        'body' => "Recebemos uma solicitação para redefinir sua senha.\n\nUse este link (válido por :minutes minutos, uma única vez):\n:link\n\nSe você não solicitou, ignore esta mensagem.",
        'requested' => 'Se o e-mail pertencer a uma conta ativa, enviaremos um link para redefinir a senha.',
    ],
    'roles' => [
        'copy_of' => 'Cópia de :name',
        'system_immutable' => 'Papéis do sistema não podem ser editados nem excluídos; duplique-os para ajustar.',
        'unknown_permission' => 'A permissão :code não existe no catálogo ou não é deste tipo.',
        'cannot_grant' => 'Você não pode conceder permissões que não possui: :codes.',
        'name_taken' => 'Já existe um papel ativo com esse nome; renomeie-o antes de restaurar este.',
    ],
    'users' => [
        'scope_units_required' => 'Indique pelo menos uma empresa, unidade física ou área para esse alcance.',
        'unknown_scope_unit' => 'Uma das empresas, unidades físicas ou áreas não existe nesta organização.',
        'invite_without_email' => 'O usuário não tem e-mail: entregue um código de ativação pelo RH.',
        'reset_without_email' => 'O usuário não tem e-mail para receber o link.',
        'unknown_role' => 'Um ou mais papéis não existem nesta organização.',
        'last_admin' => 'A organização não pode ficar sem um Administrador da empresa ativo.',
    ],
    'invitation' => [
        'subject' => 'Ative sua conta GestiaHR',
        'body' => "Sua empresa criou uma conta GestiaHR para você.\n\nAtive-a e defina sua senha com este link (válido por :hours horas):\n:link",
    ],
    'password' => [
        'too_short' => 'A senha deve ter pelo menos :min caracteres.',
        'letters_numbers' => 'A senha deve combinar letras e números.',
        'reused' => 'Você não pode repetir nenhuma das suas últimas :n senhas.',
        'current_wrong' => 'A senha atual não está correta.',
        'locked_event' => 'Sua conta foi bloqueada após várias tentativas de acesso com falha. Tente novamente em :minutes minutos ou redefina sua senha.',
        'changed_event' => 'A senha da sua conta foi alterada.',
    ],
    'mfa' => [
        'authenticator_label' => 'Aplicativo autenticador',
        'clock_skew' => 'O código corresponde a outro horário: o relógio do seu telefone ou do servidor está defasado cerca de :minutes minutos. Ative a hora automática no telefone e verifique a hora do servidor.',
        'invalid_code' => 'O código não é válido ou já foi usado.',
        'mfa_already_enabled' => 'A verificação em duas etapas já está ativa.',
        'mfa_enrollment_not_started' => 'Primeiro inicie a configuração do aplicativo autenticador.',
        'mfa_not_enabled' => 'A verificação em duas etapas não está ativa.',
        'mfa_required_by_policy' => 'Sua função ou organização exige a verificação em duas etapas: não é possível desativá-la.',
        'enabled_event' => 'A verificação em duas etapas foi ativada na sua conta.',
        'disabled_event' => 'A verificação em duas etapas foi desativada na sua conta.',
    ],
    'codes' => [
        'login_message' => 'GestiaHR: seu código de acesso é :code. Vence em :minutes minutos. Não o compartilhe.',
        'signature_message' => 'GestiaHR: seu código para assinar o documento é :code. Vence em :minutes minutos. Não o compartilhe.',
        'activation_message' => 'GestiaHR: seu código para ativar a conta é :code. Vence em :hours horas. Entre com seu documento e este código.',
        'email_subject' => 'Seu código do GestiaHR',
        'invalid' => 'O documento ou o código não são válidos, ou o código venceu.',
        'activation_not_pending' => 'A conta já está ativa: não precisa de código de ativação.',
        'no_phone' => 'O usuário não tem celular cadastrado para enviar o código.',
    ],
    'support' => [
        'link_invalid' => 'O link de suporte não é válido, já foi usado ou expirou.',
        'disabled' => 'A organização desativou o acesso do suporte.',
        'device_label' => 'Sessão de suporte do GestiaHR',
        'grant_not_active' => 'A autorização não está mais vigente.',
    ],
    'partner' => [
        'link_invalid' => 'O link de acesso do escritório é inválido, já foi usado, expirou ou a empresa revogou o acesso.',
        'device_label' => 'Sessão do escritório :firm',
    ],
    'quick_unlock' => [
        'disabled' => 'O reingresso com PIN está desativado na sua organização.',
        'unavailable' => 'Este celular não tem mais reingresso com PIN. Entre com sua senha ou um código.',
        'wrong_pin' => 'O PIN não está correto.',
        'weak_pin' => 'Use de 4 a 8 dígitos, sem repetir o mesmo número nem seguir uma sequência.',
    ],
    'former_employee_only' => 'Sua conta é de ex-colaborador: você só pode baixar seus holerites e documentos de desligamento.',
];
