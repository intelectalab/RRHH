<?php

/**
 * PAI-3 · Paquete de país Colombia · esqueleto para probar que la arquitectura soporta un segundo país sin tocar el
 * núcleo. Trae documentos de identidad, moneda, tipos de contrato, tipos de ausencia y feriados; no trae la nómina
 * (payroll=false): una empresa colombiana opera Core HR y tiempo y la planilla queda no disponible (RN-PAI-06).
 *
 * El país de la prueba lo define el negocio: se eligió Colombia como ejemplo y queda por confirmar. Todo el
 * contenido está por validar con un especialista local; ningún número legal vive aquí (los plazos y topes serían
 * parámetros legales con vigencia).
 */
return [
    'code' => 'co-base',
    'country' => 'CO',
    'version' => '0.1.0',
    'released_on' => '2026-12-13',
    'payroll' => false,
    'components' => ['contract_types', 'absence_types', 'holidays'],
    'norms' => [
        'contract_types' => 'Código Sustantivo del Trabajo, arts. 45 a 47 y Ley 789 de 2002 (aprendizaje) · por validar',
        'absence_types' => 'Código Sustantivo del Trabajo, arts. 57, 186 y 236; Ley 1822 de 2017 · por validar',
        'holidays' => 'Ley 51 de 1983 (traslado de festivos) · por validar',
    ],
    'changelog' => [
        '0.1.0' => 'Esqueleto del segundo país (PAI-3): documentos de identidad, moneda, tipos de contrato, tipos de ausencia y feriados de 2026. Sin nómina.',
    ],
    'por_validar' => [
        'País de la prueba (decisión del negocio).',
        'Tipos de contrato, tipos de ausencia y su categoría (especialista laboral colombiano).',
        'Feriados de 2026 con los traslados de la Ley 51 de 1983.',
        'Formato de la cédula de ciudadanía, la cédula de extranjería y el pasaporte.',
        'Régimen laboral co_general y los parámetros legales del país (no se cargaron: la nómina no está en el esqueleto).',
    ],
];
