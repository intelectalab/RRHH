<?php

namespace App\Modules\Ai\Application\Mcp;

use App\Modules\Ai\Application\AiUsageLog;
use App\Modules\Ai\Application\Tools\AiDataTools;
use App\Modules\Ai\Application\Tools\AiToolRegistry;
use App\Shared\Permissions\EffectivePermissions;
use RuntimeException;

/**
 * API-5 · Servidor MCP (Model Context Protocol, JSON-RPC 2.0 sobre HTTP) para asistentes de IA externos.
 *
 *  - RN-API-07: el asistente actúa con los permisos del usuario que lo autorizó (sesión o token MCP recortado a sus
 *    alcances) y solo ve herramientas de consulta: las del catálogo cerrado de IA (AiToolRegistry), todas de solo
 *    lectura. Las acciones de alto impacto (contratar, cesar, sancionar, promover, cambiar sueldo) no existen como
 *    herramienta; si el catálogo tuviera una, el servidor no arranca (assertSafe).
 *  - Regla 13 · Cada llamada a una herramienta, también la denegada, queda en la bitácora de IA (ai_interactions)
 *    como «mcp_client» con el token que la hizo.
 *  - Sin proveedor de IA propio: el modelo es el del asistente; aquí solo se devuelven datos con su definición.
 */
final class McpServer
{
    public const USE_CASE = 'mcp';

    /** Versiones del protocolo que se aceptan (la primera es la preferida). */
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const PERIODS = ['month', 'quarter', 'year'];

    public function __construct(
        private readonly AiDataTools $tools,
        private readonly AiUsageLog $log,
    ) {}

    /**
     * Atiende un mensaje JSON-RPC. Devuelve null para las notificaciones (sin id), que no llevan respuesta.
     *
     * @param  array<mixed>  $message
     * @return array<string, mixed>|null
     */
    public function handle(array $message, string $userId, EffectivePermissions $permissions, ?string $apiTokenId, string $locale): ?array
    {
        self::assertSafe();
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $this->error($id, -32600, 'invalid_request');
        }
        if (! array_key_exists('id', $message)) {
            return null; // notifications/initialized, notifications/cancelled…
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->result($id, $this->initialize($params, $locale)),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->listTools($permissions, $locale)]),
            'tools/call' => $this->callTool($id, $params, $userId, $permissions, $apiTokenId, $locale),
            default => $this->error($id, -32601, 'method_not_found'),
        };
    }

    /**
     * Herramientas expuestas: las de consulta que el usuario puede usar con sus permisos (y su token).
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(EffectivePermissions $permissions, string $locale): array
    {
        $out = [];
        foreach (AiToolRegistry::TOOLS as $name => $t) {
            if (! $permissions->has($t['permission']) || ($t['field_permission'] !== null && ! $permissions->has($t['field_permission']))) {
                continue;
            }
            $out[] = [
                'name' => $name,
                'title' => (string) trans("ai.tools.{$name}.name", [], $locale),
                'description' => (string) trans("ai.tools.{$name}.definition", [], $locale),
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'period' => ['type' => 'string', 'enum' => self::PERIODS, 'description' => (string) trans('public_api.mcp.period', [], $locale)],
                    'from' => ['type' => 'string', 'format' => 'date'],
                    'to' => ['type' => 'string', 'format' => 'date'],
                ], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ];
        }

        return $out;
    }

    /** IAR-8 · RN-API-07 · Ninguna herramienta expuesta escribe ni ejecuta acciones de alto impacto. */
    public static function assertSafe(): void
    {
        $problems = AiToolRegistry::violations();
        if ($problems !== []) {
            throw new RuntimeException('Catálogo de herramientas MCP inseguro: '.implode('; ', $problems));
        }
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params, string $locale): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'gestiahr', 'title' => 'GestiaHR', 'version' => '1.0.0'],
            'instructions' => (string) trans('public_api.mcp.instructions', [], $locale),
        ];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $id, array $params, string $userId, EffectivePermissions $permissions, ?string $apiTokenId, string $locale): array
    {
        $name = $params['name'] ?? null;
        if (! is_string($name) || ! isset(AiToolRegistry::TOOLS[$name])) {
            $this->record((string) (is_string($name) ? $name : ''), [], $userId, $permissions, $apiTokenId, null, 'unknown_tool');

            return $this->error($id, -32602, 'unknown_tool');
        }
        $arguments = [];
        foreach (is_array($params['arguments'] ?? null) ? $params['arguments'] : [] as $k => $v) {
            if (in_array($k, ['period', 'from', 'to'], true) && is_string($v)) {
                $arguments[$k] = $v;
            }
        }
        if (isset($arguments['period']) && ! in_array($arguments['period'], self::PERIODS, true)) {
            return $this->error($id, -32602, 'invalid_arguments');
        }

        $result = $this->tools->run($name, $arguments, $userId, $permissions, $locale);
        if (! $result['allowed']) {
            $this->record($name, $arguments, $userId, $permissions, $apiTokenId, null, 'missing_permission');
            $text = (string) trans('ai.query.denied', ['indicator' => $result['indicator']], $locale);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true,
                'structuredContent' => ['tool' => $name, 'allowed' => false, 'missing_permission' => $result['missing_permission']]]);
        }
        $summary = (string) trans('ai.query.fact', ['value' => $result['value'], 'unit' => $result['unit'], 'definition' => $result['definition'],
            'filters' => json_encode($result['filters'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $locale);
        $this->record($name, $arguments, $userId, $permissions, $apiTokenId, $summary, null);

        return $this->result($id, [
            'content' => [['type' => 'text', 'text' => $result['indicator'].': '.$summary]],
            'structuredContent' => ['tool' => $name, 'allowed' => true, 'indicator' => $result['indicator'], 'definition' => $result['definition'],
                'value' => $result['value'], 'unit' => $result['unit'], 'filters' => $result['filters']],
            'isError' => false,
        ]);
    }

    /**
     * @param  array<string, string>  $arguments
     */
    private function record(string $tool, array $arguments, string $userId, EffectivePermissions $permissions, ?string $apiTokenId, ?string $response, ?string $blockReason): void
    {
        $def = AiToolRegistry::TOOLS[$tool] ?? null;
        $scopes = [];
        foreach ($def === null ? [] : [$def['permission'], $def['field_permission']] as $perm) {
            if ($perm !== null) {
                $scopes[] = $perm;
            }
        }
        $held = [];
        foreach ($permissions->actions + $permissions->fields as $code => $scope) {
            $held[] = (string) $code;
        }
        $this->log->record(self::USE_CASE, $userId, 'tools/call '.$tool.' '.json_encode($arguments, JSON_UNESCAPED_SLASHES), $response,
            $scopes, $held, [], 'mcp_client', null, 0, 0, $blockReason,
            ['tool' => $tool, 'arguments' => $arguments], 'mcp_client', $apiTokenId);
    }

    /**
     * @return array<string, mixed>
     */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    private function error(mixed $id, int $code, string $key): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => (string) trans("public_api.mcp.errors.{$key}")]];
    }
}
