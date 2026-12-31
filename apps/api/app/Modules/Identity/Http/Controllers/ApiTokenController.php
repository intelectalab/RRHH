<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Application\ApiTokens\ApiTokenService;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API-1 · Tokens de API de la organización (crear, ver, revocar) y alcances que se pueden conceder.
 */
final class ApiTokenController
{
    public function __construct(private readonly ApiTokenService $tokens) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->tokens->list([
            'page' => (int) $request->query('page', '1'), 'per_page' => (int) $request->query('per_page', '25'),
            'status' => $this->filter($request, 'status'), 'kind' => $this->filter($request, 'kind'),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scopes' => ['required', 'array', 'min:1', 'max:200'],
            'scopes.*' => ['string', 'max:150'],
            'kind' => ['nullable', 'string', 'in:service,personal'],
            'expires_at' => ['nullable', 'date'],
            'ip_allowlist' => ['nullable', 'array', 'max:20'],
            'ip_allowlist.*' => ['string', 'max:64'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        /** @var array{name: string, scopes: list<string>, kind?: string|null, expires_at?: string|null, ip_allowlist?: list<string>|null, rate_limit_per_minute?: int|null} $data */
        return response()->json(['data' => $this->tokens->create($this->user($request), $data)], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->show($id)]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $reason = $request->input('reason');

        return response()->json(['data' => $this->tokens->revoke($id, is_string($reason) ? mb_substr($reason, 0, 500) : null)]);
    }

    public function scopes(Request $request): JsonResponse
    {
        $rows = $this->tokens->grantableScopes((string) $this->user($request)->id);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function filter(Request $request, string $key): ?string
    {
        $filter = $request->query('filter');
        $value = is_array($filter) && array_key_exists($key, $filter) ? $filter[$key] : $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
