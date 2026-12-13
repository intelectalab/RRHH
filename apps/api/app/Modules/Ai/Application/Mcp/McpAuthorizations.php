<?php

namespace App\Modules\Ai\Application\Mcp;

use App\Modules\Ai\Application\Tools\AiToolRegistry;
use App\Shared\Identity\ApiTokenIssuer;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Settings\ParameterResolver;

/**
 * API-5 · Consentimiento para conectar un asistente de IA externo por MCP.
 *
 * El propio usuario autoriza al asistente desde su cuenta: se crea un token «mcp» a su nombre cuyos alcances son
 * ai.mcp.use y los permisos de lectura de las herramientas que él puede usar hoy (nada más). El secreto se muestra
 * una vez para pegarlo en el asistente; el token solo sirve en /api/v1/mcp, vence según mcp.dias_vigencia_token y
 * el usuario lo revoca cuando quiera. Si el usuario cesa, sus tokens se revocan (OFF-4).
 */
final class McpAuthorizations
{
    private const DEFAULT_DAYS = 90;

    public function __construct(
        private readonly ApiTokenIssuer $tokens,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        return $this->tokens->ownedBy($userId, 'mcp');
    }

    /**
     * @return array<string, mixed>
     */
    public function authorize(string $userId, EffectivePermissions $permissions, string $clientName, ?int $days): array
    {
        $scopes = ['ai.mcp.use'];
        foreach (AiToolRegistry::TOOLS as $tool) {
            foreach (array_filter([$tool['permission'], $tool['field_permission']]) as $perm) {
                if ($permissions->has($perm)) {
                    $scopes[] = $perm;
                }
            }
        }
        $max = max(1, (int) ($this->parameters->value('mcp.dias_vigencia_token') ?? self::DEFAULT_DAYS));
        $days = $days === null ? $max : max(1, min($days, $max));

        return $this->tokens->issue($userId, mb_substr(trim($clientName), 0, 80), array_values(array_unique($scopes)), 'mcp', now()->addDays($days)->toIso8601String())
            + ['mcp_url' => url('/api/v1/mcp')];
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(string $id, string $userId): array
    {
        return $this->tokens->revoke($id, null, $userId, 'mcp');
    }
}
