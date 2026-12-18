<?php

use Illuminate\Support\Facades\Storage;

/*
 * Archivos en Backblaze B2 (docs/despliegue.md §9.1): el disco s3 de Laravel, con el endpoint de B2, firma URLs
 * temporales de descarga contra el bucket privado. La firma se calcula localmente: la prueba no llama a la red.
 */

it('declara en el disco s3 el modo de sumas de verificación configurable para B2', function () {
    $s3 = config('filesystems.disks.s3');

    expect($s3)->toHaveKeys(['request_checksum_calculation', 'response_checksum_validation'])
        ->and($s3['throw'])->toBeFalse();
});

it('firma URLs temporales contra el endpoint de B2 con el bucket en la ruta', function () {
    $disk = Storage::build([
        'driver' => 's3',
        'key' => 'id-de-clave',
        'secret' => 'clave-de-aplicacion',
        'region' => 'us-west-004',
        'bucket' => 'gestiahr-archivos',
        'endpoint' => 'https://s3.us-west-004.backblazeb2.com',
        'use_path_style_endpoint' => true,
        'request_checksum_calculation' => 'when_required',
        'response_checksum_validation' => 'when_required',
        'throw' => false,
    ]);

    $url = $disk->temporaryUrl('tenants/t1/2026/12/f_contrato.pdf', now()->addMinutes(5));

    expect(parse_url($url, PHP_URL_SCHEME))->toBe('https')
        ->and(parse_url($url, PHP_URL_HOST))->toBe('s3.us-west-004.backblazeb2.com')
        ->and(parse_url($url, PHP_URL_PATH))->toBe('/gestiahr-archivos/tenants/t1/2026/12/f_contrato.pdf')
        ->and($url)->toContain('X-Amz-Expires=300')
        ->and($url)->toContain('X-Amz-Signature=');
});
