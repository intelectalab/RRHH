<?php

return [
    'punches' => [
        'no_employment' => 'No tienes una relación laboral activa para marcar.',
        'employment_unknown' => 'La relación laboral no existe o no está a tu alcance.',
        'client_id_conflict' => 'Ese identificador de marca ya se usó para otro trabajador.',
        'invalid_kind' => 'El tipo o el medio de la marca no es válido.',
        'invalid_filter' => 'El filtro no es válido.',
        'not_correctable' => 'Esta marca ya fue reemplazada, es una anulación o es duplicada: se corrige su última versión.',
        'correction_no_change' => 'La corrección no cambia la hora ni el tipo de la marca.',
        'future' => 'La hora corregida no puede estar en el futuro.',
    ],
    'devices' => [
        'code_exists' => 'Ya existe un dispositivo con ese código.',
        'invalid_transition' => 'El dispositivo no admite esa acción en su estado actual.',
        'bad_token' => 'La credencial del dispositivo no es válida.',
        'disabled' => 'El dispositivo está deshabilitado.',
        'site_unknown' => 'La sede no existe.',
    ],
    'networks' => [
        'invalid_cidr' => 'La red no es válida: usa una dirección IP o notación CIDR (por ejemplo, 190.12.0.0/16).',
        'scope_unknown' => 'La empresa o la sede no existe.',
    ],
    'kiosk' => [
        'qr_invalid' => 'El código QR no es válido.',
        'qr_expired' => 'El código QR venció: genera uno nuevo.',
        'qr_used' => 'Este código QR ya se usó: genera uno nuevo.',
        'pin_invalid' => 'Documento o PIN incorrecto.',
        'pin_locked' => 'El PIN está bloqueado por intentos fallidos. Intenta más tarde o usa tu QR.',
        'not_allowed' => 'Este trabajador no puede marcar.',
    ],
    'unmatched' => [
        'not_pending' => 'Esta marca ya se resolvió o se descartó.',
    ],
    'import' => [
        'invalid_time' => 'La hora no es válida (usa HH:MM o HH:MM:SS).',
        'invalid_kind' => 'El tipo de marca no es válido (entrada, salida, inicio de descanso o fin de descanso).',
        'future' => 'La marca no puede estar en el futuro.',
        'outside_employment' => 'La fecha está fuera de la relación laboral (antes del ingreso o después del cese).',
        'already_imported' => 'Esta marca ya se importó antes.',
        'overlap' => 'Ya hay una marca del mismo tipo a esa hora (se solapa).',
        'already_corrected' => 'La marca importada ya tiene una corrección: no se deshace.',
        'reverted' => 'Importación deshecha.',
    ],
];
