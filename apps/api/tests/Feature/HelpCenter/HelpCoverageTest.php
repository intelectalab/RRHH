<?php

/**
 * QA-15 · Material de ayuda: cada módulo tiene su guía y su ayuda contextual, la guía de puesta en marcha acompaña al
 * asistente de primeros pasos, existe la guía de planilla peruana y cada artículo declara sus roles y pantallas (así
 * el centro de ayuda y el asistente lo encuentran). Los textos están en los tres idiomas.
 */
function helpCatalog(): array
{
    return require resource_path('help/catalog.php');
}

function helpScreens(): array
{
    return json_decode((string) file_get_contents(resource_path('help/screens.json')), true)['screens'];
}

test('QA-15 · cada módulo con pantallas tiene su guía y cada pantalla su ayuda contextual', function (): void {
    $catalog = helpCatalog();
    $screens = helpScreens();
    $guides = [];
    $covered = [];
    foreach ($catalog as $article) {
        if ($article['kind'] === 'guide') {
            $guides[$article['module']] = true;
        }
        if (in_array($article['kind'], ['screen', 'guide'], true)) {
            foreach ($article['screens'] as $key) {
                $covered[$key] = true;
            }
        }
    }
    $modules = array_values(array_unique(array_column($screens, 'module')));
    expect(array_values(array_diff($modules, array_keys($guides))))->toBe([])
        ->and(array_values(array_diff(array_keys($screens), array_keys($covered))))->toBe([]);
});

test('QA-15 · cada artículo declara roles y pantallas válidas', function (): void {
    $screens = helpScreens();
    $roles = ['admin_empresa', 'rrhh', 'payroll', 'recruiter', 'manager', 'empleado', 'auditor', 'sst', 'investigador_denuncias', 'contador'];
    $problems = [];
    foreach (helpCatalog() as $slug => $article) {
        if (! array_key_exists('roles', $article) || ! is_array($article['roles'])) {
            $problems[] = "{$slug}: sin roles";
        }
        if (($article['screens'] ?? []) === []) {
            $problems[] = "{$slug}: sin pantallas";
        }
        foreach ($article['screens'] ?? [] as $key) {
            if (! isset($screens[$key])) {
                $problems[] = "{$slug}: pantalla desconocida {$key}";
            }
        }
        foreach ($article['roles'] ?? [] as $role) {
            if (! in_array($role, $roles, true)) {
                $problems[] = "{$slug}: rol desconocido {$role}";
            }
        }
    }
    expect($problems)->toBe([]);
});

test('QA-15 · guía de puesta en marcha con el asistente y guía de planilla peruana', function (): void {
    $catalog = helpCatalog();
    expect($catalog)->toHaveKeys(['guia-puesta-en-marcha', 'guia-planilla-peruana'])
        ->and($catalog['guia-puesta-en-marcha']['screens'])->toContain('setup')
        ->and($catalog['guia-planilla-peruana']['module'])->toBe('payroll');
    // Cada módulo comercial con guía publica también sus novedades de la versión.
    $notes = array_column(array_filter($catalog, fn (array $a): bool => $a['kind'] === 'release_note'), 'module');
    $guided = array_column(array_filter($catalog, fn (array $a): bool => $a['kind'] === 'guide'), 'module');
    expect(array_values(array_diff(array_unique($guided), $notes)))->toBe([]);
});

test('QA-15 · los textos están completos en español, inglés y portugués', function (): void {
    $slugs = array_keys(helpCatalog());
    foreach (['es', 'en', 'pt'] as $locale) {
        $texts = require resource_path("help/{$locale}.php");
        expect(array_diff($slugs, array_keys($texts)))->toBe([]);
        foreach ($slugs as $slug) {
            foreach (['title', 'summary', 'body'] as $field) {
                expect(trim((string) ($texts[$slug][$field] ?? '')))->not->toBe('', "{$locale}.{$slug}.{$field}");
            }
        }
    }
});
