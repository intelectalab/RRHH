<?php

namespace App\Modules\Integrations\Application;

use Illuminate\Support\Facades\DB;

/**
 * INT-1 · Catálogo de conectores: categoría, campos de configuración y credenciales, qué datos lee y escribe y qué
 * recursos sincroniza. Todos tienen adaptador falso (RN-INT-05).
 */
final class Catalog
{
    /** @return list<array<string, mixed>> */
    public function list(?string $category = null): array
    {
        $installed = DB::table('integrations')->whereNull('deleted_at')->groupBy('connector_code')->selectRaw('connector_code, count(*) AS n')->pluck('n', 'connector_code');

        return array_values(DB::table('integration_connectors')->where('status', 'active')->when($category !== null, fn ($q) => $q->where('category', $category))
            ->orderBy('category')->orderBy('name')->get()
            ->map(fn (\stdClass $c): array => $this->present($c, (int) ($installed[$c->code] ?? 0)))->all());
    }

    public function find(string $code): ?\stdClass
    {
        $c = DB::table('integration_connectors')->where('code', $code)->where('status', 'active')->first();

        return $c instanceof \stdClass ? $c : null;
    }

    /** @return array{fields: list<array{key: string, label: string, secret: bool, required: bool}>, reads: list<string>, writes: list<string>, resources: list<string>} */
    public function schema(\stdClass $connector): array
    {
        /** @var array<string, mixed> $s */
        $s = is_string($connector->config_schema) ? (array) json_decode($connector->config_schema, true) : [];

        /** @var array{fields: list<array{key: string, label: string, secret: bool, required: bool}>, reads: list<string>, writes: list<string>, resources: list<string>} */
        return ['fields' => array_values((array) ($s['fields'] ?? [])), 'reads' => array_values((array) ($s['reads'] ?? [])),
            'writes' => array_values((array) ($s['writes'] ?? [])), 'resources' => array_values((array) ($s['resources'] ?? []))];
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $c, int $installed): array
    {
        return ['code' => (string) $c->code, 'name' => (string) $c->name, 'category' => (string) $c->category, 'has_fake_adapter' => (bool) $c->has_fake_adapter,
            'installed' => $installed] + $this->schema($c);
    }
}
