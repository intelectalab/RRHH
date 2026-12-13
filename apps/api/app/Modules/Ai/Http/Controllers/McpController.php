<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Application\Mcp\McpAuthorizations;
use App\Modules\Ai\Application\Mcp\McpServer;
use App\Shared\Identity\ApiTokenContext;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * API-5 · Servidor MCP (POST /mcp, JSON-RPC 2.0; también un lote de mensajes) y autorizaciones de asistentes del
 * propio usuario.
 */
final class McpController
{
    public function __construct(
        private readonly McpServer $server,
        private readonly McpAuthorizations $authorizations,
        private readonly PermissionResolver $permissions,
        private readonly ApiTokenContext $tokens,
    ) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $userId = $this->userId($request);
        $payload = json_decode((string) $request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => (string) trans('public_api.mcp.errors.parse_error')]]);
        }
        $effective = $this->permissions->for($userId);
        $locale = app()->getLocale();
        $isBatch = array_is_list($payload) && $payload !== [];
        $responses = [];
        foreach ($isBatch ? $payload : [$payload] as $message) {
            $reply = is_array($message) ? $this->server->handle($message, $userId, $effective, $this->tokens->id(), $locale)
                : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => (string) trans('public_api.mcp.errors.invalid_request')]];
            if ($reply !== null) {
                $responses[] = $reply;
            }
        }
        if ($responses === []) {
            return response()->noContent(202);
        }

        return response()->json($isBatch ? $responses : $responses[0]);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = $this->authorizations->mine($this->userId($request));

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_name' => ['required', 'string', 'max:80'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $userId = $this->userId($request);
        /** @var EffectivePermissions $effective */
        $effective = $request->attributes->get('effective_permissions') ?? $this->permissions->for($userId);

        return response()->json(['data' => $this->authorizations->authorize($userId, $effective, $data['client_name'],
            isset($data['expires_in_days']) ? (int) $data['expires_in_days'] : null)], 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->authorizations->revoke($id, $this->userId($request))]);
    }

    private function userId(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return (string) $user->getAuthIdentifier();
    }
}
