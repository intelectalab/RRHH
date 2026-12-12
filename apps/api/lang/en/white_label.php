<?php

return [
    'errors' => [
        'invalid' => 'The :field value is not valid.',
        'contrast' => 'The color has a contrast of :ratio and the minimum is :minimum. Try :suggested.',
        'plan_feature' => 'Your plan does not include :feature.',
        'legal_entity' => 'The company does not exist.',
        'file' => 'Attach a valid file.',
        'image_type' => 'The file must be a PNG, JPG, WEBP or ICO image.',
        'image_size' => 'The image is too large.',
        'color' => 'The color must use the #RRGGBB format.',
        'domain_format' => 'The domain is not valid.',
        'domain_taken' => 'The domain is already registered.',
        'already_verified' => 'The domain is already verified.',
        'verification_failed' => 'We could not find the TXT record :name with the verification code. If you just created it, wait for it to propagate.',
        'already_primary' => 'The domain is already the primary one.',
        'not_verified' => 'Verify the domain before using it as primary.',
        'domain_in_use' => 'The primary domain and the platform subdomain cannot be removed.',
    ],
    'features' => [
        'white_label_colors' => 'custom colors',
        'white_label_domain' => 'custom domain',
        'white_label_email' => 'custom email sender',
        'white_label_remove_product_brand' => 'hiding the product brand',
    ],
];
