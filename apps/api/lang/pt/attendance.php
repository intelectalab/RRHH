<?php

return [
    'punches' => [
        'no_employment' => 'Você não tem um vínculo ativo para registrar o ponto.',
        'employment_unknown' => 'O vínculo não existe ou está fora do seu alcance.',
        'client_id_conflict' => 'Esse identificador de marcação já foi usado para outro trabalhador.',
        'invalid_kind' => 'O tipo ou o meio da marcação não é válido.',
        'invalid_filter' => 'O filtro não é válido.',
        'not_correctable' => 'Esta marcação já foi substituída, é uma anulação ou é duplicada: corrija a versão mais recente.',
        'correction_no_change' => 'A correção não altera a hora nem o tipo.',
        'future' => 'A hora corrigida não pode estar no futuro.',
    ],
    'devices' => [
        'code_exists' => 'Já existe um dispositivo com esse código.',
        'invalid_transition' => 'O dispositivo não permite essa ação no estado atual.',
        'bad_token' => 'A credencial do dispositivo não é válida.',
        'disabled' => 'O dispositivo está desabilitado.',
        'site_unknown' => 'A unidade não existe.',
    ],
    'networks' => [
        'invalid_cidr' => 'A rede não é válida: use um endereço IP ou notação CIDR (por exemplo, 190.12.0.0/16).',
        'scope_unknown' => 'A empresa ou a unidade não existe.',
    ],
    'kiosk' => [
        'qr_invalid' => 'O código QR não é válido.',
        'qr_expired' => 'O código QR expirou: gere um novo.',
        'qr_used' => 'Este código QR já foi usado: gere um novo.',
        'pin_invalid' => 'Documento ou PIN incorreto.',
        'pin_locked' => 'O PIN está bloqueado por tentativas falhas. Tente mais tarde ou use seu QR.',
        'not_allowed' => 'Este trabalhador não pode registrar o ponto.',
    ],
    'unmatched' => [
        'not_pending' => 'Esta marcação já foi resolvida ou descartada.',
    ],
    'import' => [
        'invalid_time' => 'A hora não é válida (use HH:MM ou HH:MM:SS).',
        'invalid_kind' => 'O tipo de marcação não é válido (entrada, saída, início ou fim de intervalo).',
        'future' => 'A marcação não pode estar no futuro.',
        'outside_employment' => 'A data está fora do vínculo (antes da admissão ou após o desligamento).',
        'already_imported' => 'Esta marcação já foi importada.',
        'overlap' => 'Já existe uma marcação do mesmo tipo nesse horário (sobreposição).',
        'already_corrected' => 'A marcação importada já tem uma correção: não pode ser desfeita.',
        'reverted' => 'Importação desfeita.',
    ],
    'app' => [
        'outside_geofence' => 'Você está fora da área permitida para registrar o ponto. Aproxime-se da sua unidade ou ponto de trabalho.',
        'selfie_consent_required' => 'Para enviar uma foto, primeiro aceite o uso da selfie de registro de ponto.',
        'selfie_required' => 'Sua empresa exige uma selfie para registrar o ponto. Tire a foto e tente novamente.',
        'selfie_invalid' => 'A foto não é válida. Use uma imagem JPG, PNG ou WebP.',
        'no_location' => 'sem localização',
        'distance' => 'a :m m da área permitida',
        'no_consent' => 'Você não tem um consentimento vigente para a selfie.',
    ],
    'selfie' => [
        'consent_text' => 'Autorizo que, ao registrar meu ponto pelo app, seja tirada uma foto minha como evidência do registro. A foto é guardada com acesso restrito e excluída ao fim do prazo de conservação da empresa. Se a empresa ativar a detecção de vida, a foto é analisada apenas para comprovar que sou uma pessoa presente; não há reconhecimento facial. Posso revogar esta autorização a qualquer momento e continuar registrando sem foto.',
        'purpose_name' => 'Selfie de registro de ponto',
        'purpose_description' => 'Foto tirada ao registrar o ponto pelo app como evidência e, se a empresa ativar, detecção de vida (ADR 0036).',
    ],
    'geofences' => [
        'invalid_point' => 'A latitude ou a longitude não são válidas.',
        'site_unknown' => 'A unidade indicada não existe.',
    ],
    'crews' => [
        'supervisor_unknown' => 'O supervisor indicado não tem um vínculo ativo.',
        'employment_unknown' => 'A pessoa indicada não tem um vínculo ativo.',
        'geofence_unknown' => 'O ponto de trabalho indicado não existe ou está arquivado.',
        'not_crew_member' => 'Você só pode registrar o ponto dos integrantes vigentes da sua equipe.',
        'member_overlap' => 'A pessoa já tem uma designação de equipe que começa depois dessa data.',
        'member_ended' => 'A designação já estava encerrada.',
        'end_before_start' => 'A data de fim não pode ser anterior ao início da designação.',
        'archived' => 'A equipe está arquivada.',
        'photo_invalid' => 'A foto do grupo não é válida. Use uma imagem JPG, PNG ou WebP.',
    ],
    'purge' => [
        'done' => 'Selfies de registro de ponto excluídas por conservação: :count.',
    ],
];
