<?php

/**
 * PAI-3 · Paquete Colombia · Documentos de identidad (por validar). national_id es la cédula de ciudadanía.
 */
return [
    'national_id' => ['pattern' => '/^\d{6,10}$/', 'example' => '1020304050', 'to_validate' => true, 'label' => 'Cédula de ciudadanía'],
    'foreign_id' => ['pattern' => '/^[A-Z0-9]{6,12}$/', 'example' => '123456', 'to_validate' => true, 'label' => 'Cédula de extranjería'],
    'passport' => ['pattern' => '/^[A-Z0-9]{6,12}$/', 'example' => 'AB123456', 'to_validate' => true, 'label' => 'Pasaporte'],
    'other' => ['pattern' => '/^[A-Z0-9]{4,20}$/', 'example' => 'X1234', 'to_validate' => false, 'label' => 'Otro'],
];
