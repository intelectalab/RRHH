<?php

namespace App\Modules\PublicApi\Application;

use App\Shared\Pagination\OffsetPaginator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API-3 · Registro de llamadas de la API por token (pantalla «Registro de llamadas»): método, ruta sin ids, estado,
 * latencia y fecha, con el resumen del periodo (llamadas, errores y latencia media) por token.
 */
final class ApiCallLog
{
    /**
     * @param  array{page?: int, per_page?: int, api_token_id?: string|null, status?: string|null, from?: string|null, to?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $to = $this->date($filters['to'] ?? null) ?? now()->toImmutable();
        $from = $this->date($filters['from'] ?? null) ?? $to->subDays(30);
        $q = DB::table('api_request_logs as l')->leftJoin('api_tokens as t', 't.id', '=', 'l.api_token_id')
            ->where('l.occurred_at', '>=', $from->startOfDay())->where('l.occurred_at', '<', $to->addDay()->startOfDay());
        if (is_string($filters['api_token_id'] ?? null) && Str::isUuid($filters['api_token_id'])) {
            $q->where('l.api_token_id', $filters['api_token_id']);
        }
        match ($filters['status'] ?? null) {
            'error' => $q->where('l.status_code', '>=', 400),
            'success' => $q->where('l.status_code', '<', 400),
            default => null,
        };
        $summary = (clone $q)->selectRaw('count(*) AS calls, count(*) FILTER (WHERE l.status_code >= 400) AS errors, count(*) FILTER (WHERE l.status_code = 429) AS throttled, round(avg(l.duration_ms)) AS avg_ms')->first();
        $page = OffsetPaginator::paginate($q->orderByDesc('l.occurred_at')
            ->select(['l.id', 'l.api_token_id', 't.name as token_name', 'l.method', 'l.path', 'l.status_code', 'l.duration_ms', 'l.occurred_at']),
            (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 50));
        $page['data'] = array_values(array_map(fn (array $r): array => [
            'id' => (string) $r['id'], 'api_token_id' => $r['api_token_id'] === null ? null : (string) $r['api_token_id'], 'token_name' => $r['token_name'],
            'method' => (string) $r['method'], 'path' => (string) $r['path'], 'status_code' => (int) $r['status_code'],
            'duration_ms' => $r['duration_ms'] === null ? null : (int) $r['duration_ms'], 'occurred_at' => CarbonImmutable::parse((string) $r['occurred_at'])->toIso8601String(),
        ], $page['data']));
        $page['meta']['summary'] = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'calls' => (int) ($summary->calls ?? 0),
            'errors' => (int) ($summary->errors ?? 0), 'throttled' => (int) ($summary->throttled ?? 0), 'avg_duration_ms' => $summary?->avg_ms === null ? null : (int) $summary->avg_ms];

        return $page;
    }

    private function date(?string $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value) : null;
    }
}
