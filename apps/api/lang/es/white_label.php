<?php

return [
    'errors' => [
        'invalid' => 'El valor de :field no es válido.',
        'contrast' => 'El color tiene un contraste de :ratio y el mínimo es :minimum. Prueba con :suggested.',
        'plan_feature' => 'Tu plan no incluye :feature.',
        'legal_entity' => 'La empresa no existe.',
        'file' => 'Adjunta un archivo válido.',
        'image_type' => 'El archivo debe ser una imagen PNG, JPG, WEBP o ICO.',
        'image_size' => 'La imagen es demasiado grande.',
        'color' => 'El color debe tener el formato #RRGGBB.',
        'domain_format' => 'El dominio no es válido.',
        'domain_taken' => 'El dominio ya está registrado.',
        'already_verified' => 'El dominio ya está verificado.',
        'verification_failed' => 'No encontramos el registro TXT :name con el código de verificación. Si acabas de crearlo, espera a que se propague.',
        'already_primary' => 'El dominio ya es el principal.',
        'not_verified' => 'Verifica el dominio antes de usarlo como principal.',
        'domain_in_use' => 'No se puede quitar el dominio principal ni el subdominio de la plataforma.',
    ],
    'features' => [
        'white_label_colors' => 'colores propios',
        'white_label_domain' => 'dominio propio',
        'white_label_email' => 'remitente de correo propio',
        'white_label_remove_product_brand' => 'ocultar la marca del producto',
    ],
];
