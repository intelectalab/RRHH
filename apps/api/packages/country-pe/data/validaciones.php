<?php

/**
 * PAI-2 · Paquete de país Perú · Formatos que el núcleo valida con datos del paquete (RN-PAI-01): ubigeo de la sede
 * (6 dígitos) y código de establecimiento anexo de SUNAT (4 dígitos).
 */
return [
    'sites' => [
        'district_code' => ['pattern' => '/^\d{6}$/', 'message' => 'organization.sites.invalid_ubigeo'],
        'establishment_code' => ['pattern' => '/^\d{4}$/', 'message' => 'organization.sites.invalid_establishment'],
    ],
];
