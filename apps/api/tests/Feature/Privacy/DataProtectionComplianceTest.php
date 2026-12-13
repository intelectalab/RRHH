<?php

/**
 * QA-13 · Verificación de protección de datos (Ley 29733 y su reglamento). La matriz docs/proteccion-datos/
 * matriz-ley-29733.json enlaza cada requisito con su evidencia en el producto (tabla, ruta, prueba) o en un
 * procedimiento del informe; esta prueba exige que cada evidencia exista de verdad, y además comprueba el anonimato
 * de encuestas y denuncias y el cifrado de los datos sensibles.
 */

use App\Shared\Security\FieldCipher;
use Illuminate\Support\Facades\DB;

function dpRepo(string $path = ''): string
{
    return dirname(base_path(), 2).($path === '' ? '' : '/'.$path);
}

function dpMatrix(): array
{
    return json_decode((string) file_get_contents(dpRepo('docs/proteccion-datos/matriz-ley-29733.json')), true)['requisitos'];
}

test('QA-13 · cada requisito del reglamento tiene evidencia y cada evidencia existe', function (): void {
    $schema = (string) file_get_contents(dpRepo('kit/database/schema.sql'));
    $openapi = (string) file_get_contents(dpRepo('kit/api/openapi.yaml'));
    $report = (string) file_get_contents(dpRepo('docs/proteccion-datos/informe-cumplimiento.md'));
    $problems = [];
    $requirements = dpMatrix();
    expect(count($requirements))->toBeGreaterThanOrEqual(10);
    foreach ($requirements as $r) {
        if (($r['evidencias'] ?? []) === []) {
            $problems[] = "{$r['id']}: sin evidencia";
        }
        if (! str_contains($report, $r['id'])) {
            $problems[] = "{$r['id']}: no figura en el informe";
        }
        foreach ($r['evidencias'] as $e) {
            $ok = match ($e['tipo']) {
                'tabla' => str_contains($schema, "CREATE TABLE {$e['ref']} ("),
                'ruta' => str_contains($openapi, "\n  {$e['ref']}:"),
                'procedimiento' => preg_match('/^#{2,3} .*'.preg_quote($e['ref'], '/').'/m', $report) === 1,
                'prueba' => (function () use ($e): bool {
                    [$file, $name] = explode(':', $e['ref'], 2);
                    $path = base_path('tests/'.$file);

                    return is_file($path) && ($name === '' || str_contains((string) file_get_contents($path), $name));
                })(),
                default => false,
            };
            if (! $ok) {
                $problems[] = "{$r['id']}: evidencia {$e['tipo']} «{$e['ref']}» no encontrada";
            }
        }
    }
    expect($problems)->toBe([]);
});

test('QA-13 · las respuestas anónimas y las denuncias no tienen columnas que identifiquen al titular', function (): void {
    $identity = '/(^|_)(user|person|employment|employee|ip|ip_address|user_agent|email|phone|document_number|created_by|session)(_id)?$/';
    foreach (['survey_responses', 'complaints'] as $table) {
        $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->pluck('column_name')->all();
        expect($columns)->not->toBe([]);
        $found = array_values(array_filter($columns, fn (string $c): bool => preg_match($identity, $c) === 1));
        expect($found, "{$table}: ".implode(', ', $found))->toBe([]);
        // Sin marcas de hora que permitan cruzar con los registros de acceso: solo la fecha.
        $types = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)
            ->where('data_type', 'like', 'timestamp%')->pluck('column_name')->all();
        expect($types, "{$table}: marcas de hora")->not->toContain('created_at')->not->toContain('submitted_at');
    }
});

test('QA-13 · los datos sensibles se guardan cifrados y no se pueden leer en la base', function (): void {
    $plain = '45678912';
    $stored = FieldCipher::encrypt($plain);
    expect($stored)->not->toContain($plain)
        ->and(FieldCipher::decrypt($stored))->toBe($plain)
        ->and(FieldCipher::keyIdOf($stored))->toBe(FieldCipher::activeKeyId());
    // Las columnas sensibles del esquema son *_enc (texto cifrado por la aplicación) y ninguna guarda la clave en claro.
    $encrypted = DB::table('information_schema.columns')->where('table_schema', 'public')->where('column_name', 'like', '%\_enc')->count();
    expect($encrypted)->toBeGreaterThan(10);
    $plainSecrets = DB::table('information_schema.columns')->where('table_schema', 'public')
        ->whereIn('column_name', ['password', 'secret', 'totp_secret', 'api_key', 'token'])->get(['table_name', 'column_name'])->all();
    expect($plainSecrets)->toBe([]);
});
