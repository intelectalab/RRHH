<?php

namespace App\Modules\Identity\Application\ApiTokens;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Identity\ApiScopes;
use App\Shared\Identity\ApiTokenContext;
use App\Shared\Identity\ApiTokenIssuer;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Pagination\OffsetPaginator;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API-1 · Tokens de API de la organización.
 *
 *  - RN-API-09: el secreto se entrega una sola vez al crearlo; se guarda solo su huella SHA-256 y un prefijo visible.
 *  - RN-API-01: el token actúa como su dueño (quien lo creó) recortado a sus alcances; nunca concede más de lo que el
 *    dueño tiene, ni más de lo que permite el módulo contratado (mismos middlewares que la aplicación).
 *  - RN-API-08: un token sin uso durante el periodo configurado, o cuyo dueño perdió permisos o el acceso, se marca
 *    «para revisión» al leerlo (no se borra ni se revoca solo).
 *  - Revocar es una acción (regla 3) y queda en la auditoría con el evento api.credential_revoked.
 */
final class ApiTokenService implements ApiTokenIssuer
{
    /** Prefijo público de todos los tokens de GestiaHR (permite detectarlos en un escaneo de secretos). */
    public const TOKEN_PREFIX = ApiTokenContext::TOKEN_PREFIX;

    private const KINDS = ['service', 'personal'];

    public function __construct(
        private readonly PermissionResolver $permissions,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
        private readonly ApiTokenContext $context,
    ) {}

    /**
     * @param  array{page?: int, per_page?: int, status?: string|null, kind?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $q = $this->query()->orderByDesc('t.created_at');
        if (in_array($filters['kind'] ?? null, ['service', 'personal', 'mcp'], true)) {
            $q->where('t.kind', $filters['kind']);
        }
        match ($filters['status'] ?? null) {
            'active' => $q->whereNull('t.revoked_at')->where(fn ($w) => $w->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now())),
            'revoked' => $q->whereNotNull('t.revoked_at'),
            'expired' => $q->whereNull('t.revoked_at')->where('t.expires_at', '<=', now()),
            default => null,
        };
        $page = OffsetPaginator::paginate($q, (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 25));
        $page['data'] = array_values(array_map(fn (array $r): array => $this->present((object) $r), $page['data']));

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * Crea un token: el secreto viaja solo en esta respuesta (campo token).
     *
     * @param  array{name: string, scopes: list<string>, kind?: string|null, expires_at?: string|null, ip_allowlist?: list<string>|null, rate_limit_per_minute?: int|null}  $input
     * @return array<string, mixed>
     */
    public function create(User $owner, array $input, string $kind = 'service'): array
    {
        $kind = $input['kind'] ?? $kind;
        if ($kind !== 'mcp' && ! in_array($kind, self::KINDS, true)) {
            throw $this->invalid('kind', 'api_token_kind_invalid');
        }
        $scopes = array_values(array_unique($input['scopes']));
        $this->assertGrantable((string) $owner->id, $scopes);
        $expires = isset($input['expires_at']) ? CarbonImmutable::parse($input['expires_at']) : null;
        if ($expires !== null && $expires->isPast()) {
            throw $this->invalid('expires_at', 'api_token_expiry_past');
        }
        $ips = array_values(array_filter($input['ip_allowlist'] ?? [], fn (string $ip): bool => $ip !== ''));
        foreach ($ips as $ip) {
            if (! $this->isCidr($ip)) {
                throw $this->invalid('ip_allowlist', 'api_token_ip_invalid');
            }
        }

        $secret = Str::lower(Str::random(8));
        $plain = self::TOKEN_PREFIX.$secret.'_'.Str::random(40);

        $id = DB::transaction(function () use ($owner, $input, $kind, $scopes, $expires, $ips, $secret, $plain): string {
            $id = (string) DB::table('api_tokens')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(),
                'name' => mb_substr(trim($input['name']), 0, 120),
                'token_prefix' => $secret,
                'token_hash' => self::hash($plain),
                'owner_user_id' => $owner->id,
                'scopes' => $this->pgArray($scopes),
                'kind' => $kind,
                'ip_allowlist' => $ips === [] ? null : $this->pgArray($ips),
                'expires_at' => $expires,
                'rate_limit_per_minute' => isset($input['rate_limit_per_minute']) ? max(1, (int) $input['rate_limit_per_minute']) : null,
            ], 'id');
            $this->audit->record('api_token.created', 'api_token', $id, null, ['name' => $input['name'], 'kind' => $kind, 'scopes' => $scopes, 'expires_at' => $expires?->toIso8601String()]);
            $this->outbox->record(DomainEventTypes::API_CREDENTIAL_CREATED, 'api_token', $id, ['api_token_id' => $id, 'kind' => $kind, 'created_by' => (string) $owner->id]);

            return $id;
        });

        return ['token' => $plain] + $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(string $id, ?string $reason = null, ?string $onlyOwner = null, ?string $onlyKind = null): array
    {
        $row = $this->find($id);
        if (($onlyOwner !== null && $row->owner_user_id !== $onlyOwner) || ($onlyKind !== null && $row->kind !== $onlyKind)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if ($row->revoked_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('errors.invalid_transition'), [], ['from' => 'revoked', 'action' => 'revoke']);
        }
        DB::transaction(function () use ($row, $reason): void {
            DB::table('api_tokens')->where('id', $row->id)->update(['revoked_at' => now()]);
            $this->audit->record('api_token.revoked', 'api_token', $row->id, ['revoked_at' => null], ['revoked_at' => now()->toIso8601String()], $reason);
            $this->outbox->record(DomainEventTypes::API_CREDENTIAL_REVOKED, 'api_token', $row->id, ['api_token_id' => $row->id, 'kind' => $row->kind]);
        });

        return $this->show($row->id);
    }

    public function issue(string $ownerUserId, string $name, array $scopes, string $kind, ?string $expiresAt): array
    {
        $owner = User::query()->find($ownerUserId);
        if (! $owner instanceof User) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->create($owner, ['name' => $name, 'scopes' => $scopes, 'expires_at' => $expiresAt], $kind);
    }

    public function ownedBy(string $userId, string $kind): array
    {
        $ids = DB::table('api_tokens')->where('owner_user_id', $userId)->where('kind', $kind)->whereNull('deleted_at')->orderByDesc('created_at')->limit(50)->pluck('id');

        return array_values(array_map(fn ($id): array => $this->show((string) $id), $ids->all()));
    }

    /**
     * Valida «Authorization: Bearer ghr_…» en la organización activa. Devuelve el dueño o null (401).
     */
    public function authenticate(string $plain, ?string $ip): ?User
    {
        if (! str_starts_with($plain, self::TOKEN_PREFIX) || strlen($plain) > 200 || TenancyScope::current() === null) {
            return null;
        }
        $row = DB::table('api_tokens')->where('token_hash', self::hash($plain))->whereNull('deleted_at')->first();
        if ($row === null || $row->revoked_at !== null || $row->owner_user_id === null
            || ($row->expires_at !== null && CarbonImmutable::parse((string) $row->expires_at)->isPast())) {
            return null;
        }
        if ($row->ip_allowlist !== null) {
            $allowed = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false
                && (bool) DB::selectOne('SELECT ?::inet <<= ANY(?::cidr[]) AS ok', [$ip, (string) $row->ip_allowlist])->ok;
            if (! $allowed) {
                return null;
            }
        }
        $user = User::query()->find($row->owner_user_id);
        if (! $user instanceof User || $user->status !== User::STATUS_ACTIVE || ! $user->canSignIn()) {
            return null;
        }
        // Último uso: se actualiza como mucho una vez por minuto para no escribir en cada llamada.
        if ($row->last_used_at === null || CarbonImmutable::parse((string) $row->last_used_at)->lt(now()->subMinute())) {
            DB::table('api_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        }
        $this->context->enter([
            'id' => (string) $row->id,
            'kind' => (string) $row->kind,
            'owner_user_id' => (string) $row->owner_user_id,
            'scopes' => $this->parseArray((string) $row->scopes),
            'rate_limit_per_minute' => $row->rate_limit_per_minute === null ? null : (int) $row->rate_limit_per_minute,
        ]);
        $this->permissions->forget();

        return $user;
    }

    /**
     * Alcances que el usuario puede conceder: sus permisos de acción y de campo (RN-API-02), agrupados por módulo.
     *
     * @return list<array{code: string, module: string, kind: string, sensitive: bool, description: string}>
     */
    public function grantableScopes(string $userId): array
    {
        $effective = $this->ownerPermissions($userId);
        $codes = array_keys($effective->actions + $effective->fields);
        if ($codes === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('permissions')->whereIn('code', $codes)->orderBy('module_code')->orderBy('code')->get(['code', 'module_code', 'kind', 'is_sensitive', 'description']) as $p) {
            $out[] = ['code' => (string) $p->code, 'module' => (string) $p->module_code, 'kind' => (string) $p->kind,
                'sensitive' => (bool) $p->is_sensitive, 'description' => (string) $p->description];
        }

        return $out;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function assertGrantable(string $ownerId, array $scopes): void
    {
        if ($scopes === []) {
            throw $this->invalid('scopes', 'api_token_scopes_required');
        }
        $catalog = DB::table('permissions')->pluck('code')->map(fn ($c): string => (string) $c)->all();
        $held = $this->ownerPermissions($ownerId);
        foreach ($scopes as $scope) {
            if (! ApiScopes::isWellFormed($scope)) {
                throw $this->invalid('scopes', 'api_token_scope_invalid', ['scope' => $scope]);
            }
            $matches = array_filter($catalog, fn (string $code): bool => ApiScopes::allows([$scope], $code));
            if ($matches === []) {
                throw $this->invalid('scopes', 'api_token_scope_unknown', ['scope' => $scope]);
            }
            // Nadie concede lo que no tiene: un alcance exacto exige el permiso; uno con «.*» exige al menos uno del grupo
            // (y en cada llamada se recorta a lo que el dueño tenga en ese momento).
            if (array_filter($matches, fn (string $code): bool => $held->has($code)) === []) {
                throw $this->invalid('scopes', 'api_token_scope_not_held', ['scope' => $scope]);
            }
        }
    }

    /** Permisos propios del dueño sin el recorte del token con el que llegó la petición (si lo hay). */
    private function ownerPermissions(string $userId): EffectivePermissions
    {
        $token = $this->context->current();
        $this->context->clear();
        $this->permissions->forget();
        try {
            return $this->permissions->for($userId);
        } finally {
            if ($token !== null) {
                $this->context->enter($token);
            }
            $this->permissions->forget();
        }
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? $this->query()->where('t.id', $id)->first() : null;
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    private function query(): Builder
    {
        return DB::table('api_tokens as t')->leftJoin('users as u', 'u.id', '=', 't.owner_user_id')->whereNull('t.deleted_at')
            ->select(['t.id', 't.name', 't.kind', 't.token_prefix', 't.scopes', 't.ip_allowlist', 't.rate_limit_per_minute', 't.expires_at', 't.last_used_at',
                't.revoked_at', 't.owner_user_id', 'u.display_name as owner_name', 'u.status as owner_status', 't.created_at']);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $now = now();
        $expired = $r->expires_at !== null && CarbonImmutable::parse((string) $r->expires_at)->lte($now);
        $status = $r->revoked_at !== null ? 'revoked' : ($expired ? 'expired' : 'active');
        $scopes = $this->parseArray((string) $r->scopes);

        $reasons = [];
        if ($status === 'active') {
            $days = max(1, (int) ($this->parameters->value('api.dias_sin_uso_revision') ?? 90));
            $lastActivity = CarbonImmutable::parse((string) ($r->last_used_at ?? $r->created_at));
            if ($lastActivity->lt($now->copy()->subDays($days))) {
                $reasons[] = 'unused';
            }
            if ($r->owner_user_id === null || $r->owner_status !== User::STATUS_ACTIVE) {
                $reasons[] = 'owner_inactive';
            } else {
                $held = $this->ownerPermissions((string) $r->owner_user_id);
                foreach ($scopes as $scope) {
                    $ok = str_ends_with($scope, '.*')
                        ? array_filter(array_keys($held->actions + $held->fields), fn (string $c): bool => ApiScopes::allows([$scope], $c)) !== []
                        : $held->has($scope);
                    if (! $ok) {
                        $reasons[] = 'owner_lost_permissions';
                        break;
                    }
                }
            }
        }

        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'kind' => (string) $r->kind,
            'token_prefix' => self::TOKEN_PREFIX.$r->token_prefix,
            'scopes' => $scopes,
            'ip_allowlist' => $r->ip_allowlist === null ? [] : $this->parseArray((string) $r->ip_allowlist),
            'rate_limit_per_minute' => $r->rate_limit_per_minute === null ? null : (int) $r->rate_limit_per_minute,
            'expires_at' => $this->iso($r->expires_at),
            'last_used_at' => $this->iso($r->last_used_at),
            'revoked_at' => $this->iso($r->revoked_at),
            'owner_user_id' => $r->owner_user_id === null ? null : (string) $r->owner_user_id,
            'owner_name' => $r->owner_name === null ? null : (string) $r->owner_name,
            'needs_review' => $reasons !== [],
            'review_reasons' => $reasons,
            'status' => $status,
            'created_at' => $this->iso($r->created_at),
        ];
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->toIso8601String();
    }

    private function isCidr(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $max = str_contains((string) $ip, ':') ? 128 : 32;

        return $bits === null || (ctype_digit($bits) && (int) $bits <= $max);
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function invalid(string $field, string $code, array $meta = []): AyniException
    {
        return new AyniException('validation_failed', 422, (string) trans("public_api.errors.{$code}", $meta), [['field' => $field, 'rule' => $code, 'message' => (string) trans("public_api.errors.{$code}", $meta)]]);
    }

    /**
     * @param  list<string>  $values
     */
    private function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /**
     * @return list<string>
     */
    private function parseArray(string $value): array
    {
        $inner = trim($value, '{}');
        if ($inner === '') {
            return [];
        }

        $out = [];
        foreach (str_getcsv($inner, ',', '"', '\\') as $v) {
            $out[] = trim((string) $v, '"');
        }

        return $out;
    }
}
