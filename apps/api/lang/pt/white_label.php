<?php

return [
    'errors' => [
        'invalid' => 'O valor de :field não é válido.',
        'contrast' => 'A cor tem contraste de :ratio e o mínimo é :minimum. Experimente :suggested.',
        'plan_feature' => 'Seu plano não inclui :feature.',
        'legal_entity' => 'A empresa não existe.',
        'file' => 'Anexe um arquivo válido.',
        'image_type' => 'O arquivo deve ser uma imagem PNG, JPG, WEBP ou ICO.',
        'image_size' => 'A imagem é grande demais.',
        'color' => 'A cor deve usar o formato #RRGGBB.',
        'domain_format' => 'O domínio não é válido.',
        'domain_taken' => 'O domínio já está registrado.',
        'already_verified' => 'O domínio já está verificado.',
        'verification_failed' => 'Não encontramos o registro TXT :name com o código de verificação. Se acabou de criá-lo, aguarde a propagação.',
        'already_primary' => 'O domínio já é o principal.',
        'not_verified' => 'Verifique o domínio antes de usá-lo como principal.',
        'domain_in_use' => 'Não é possível remover o domínio principal nem o subdomínio da plataforma.',
    ],
    'features' => [
        'white_label_colors' => 'cores próprias',
        'white_label_domain' => 'domínio próprio',
        'white_label_email' => 'remetente de e-mail próprio',
        'white_label_remove_product_brand' => 'ocultar a marca do produto',
    ],
];
