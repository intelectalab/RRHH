<?php

/**
 * CFG-2 · «Hoy» es el día de la empresa, no el de UTC: después de las 19:00 en Lima, now() ya está en mañana. Todo el
 * código usa App\Shared\Time\LocalDate.
 */
test('CFG-2 · el código no toma la fecha de hoy en UTC', function (): void {
    $root = dirname(__DIR__, 2).'/app';
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'Shared/Time/LocalDate.php')) {
            continue;
        }
        foreach (file($file->getPathname()) ?: [] as $i => $line) {
            if (preg_match('/\bnow\(\)->toDateString\(\)|\bnow\(\)->format\(\'Y-m-d\'\)|\bCarbon(Immutable)?::today\(\)|(?<![\w>:$])(?<!function )today\(\)|EffectiveDated::day\([^;]*(?<!\w)now\(\)\)/', $line) === 1) {
                $violations[] = substr($file->getPathname(), strlen($root) + 1).':'.($i + 1).' → '.trim($line);
            }
        }
    }
    expect($violations)->toBe([], "Usa App\\Shared\\Time\\LocalDate:\n".implode("\n", $violations));
});
