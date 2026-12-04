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
];
