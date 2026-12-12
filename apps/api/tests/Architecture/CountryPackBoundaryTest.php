<?php

/**
 * PAI-2 · RN-PAI-01 · El núcleo no contiene condiciones por país ni supone Perú: lo que depende del país lo trae el
 * paquete (packages/country-xx) y el núcleo lo pide con App\Shared\Setup\CountryPackData.
 *
 * Núcleo: app/Shared y los módulos que no son el motor de planilla ni la consola SaaS. Quedan fuera, con su motivo
 * (docs/contrato-paquete-de-pais.md §6):
 *  - Modules/Payroll: el cálculo legal peruano aún vive en el módulo (brecha documentada para mover al paquete).
 *  - Modules/Platform: facturación del propio SaaS (emisor peruano), no de las organizaciones.
 *  - Shared/Integrations/Fake: adaptadores falsos de proveedores de un país concreto.
 *  - Database/Factories: datos de prueba.
 */
function corePhpFiles(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', (string) $file);
        if (! str_ends_with($path, '.php') || preg_match('#/app/Modules/(Payroll|Platform)/|/Database/Factories/|/app/Shared/Integrations/Fake/#', $path) === 1) {
            continue;
        }
        $files[] = $path;
    }
    sort($files);

    return $files;
}

/** Quita comentarios para no confundir la documentación con el código. */
function codeOnly(string $path): string
{
    $out = '';
    foreach (token_get_all((string) file_get_contents($path)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }

    return $out;
}

test('PAI-2 · el núcleo no compara el país con un código fijo', function (): void {
    $hits = [];
    foreach (corePhpFiles() as $file) {
        $code = codeOnly($file);
        if (preg_match('/(?i:\$\w*country\w*)\s*(===|!==|==|!=)\s*\'[A-Z]{2}\'|\'[A-Z]{2}\'\s*(===|!==|==|!=)\s*(?i:\$\w*country)|case \'[A-Z]{2}\':/', $code, $m) === 1) {
            $hits[] = str_replace(dirname(__DIR__, 2).'/', '', $file).': '.$m[0];
        }
    }
    expect($hits)->toBe([]);
});

test('PAI-2 · el núcleo no supone Perú como país por defecto', function (): void {
    $hits = [];
    foreach (corePhpFiles() as $file) {
        if (preg_match('/[\'"]PE[\'"]/', codeOnly($file)) === 1) {
            $hits[] = str_replace(dirname(__DIR__, 2).'/', '', $file);
        }
    }
    expect($hits)->toBe([]);
});
