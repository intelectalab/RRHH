<?php

namespace App\Modules\Compliance\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CUM-8 · Consulta y verificación del libro de cumplimiento. El contenido de un asiento es sensible
 * (compliance.ledger.view): el controlador lo presenta por SensitiveFields, que deja la fila del registro de accesos.
 * Solo se listan las cadenas de este módulo; las de denuncias se leen en su propio módulo.
 */
final class LedgerEntries
{
    public const PREFIXES = ['obligation:', 'mailbox:', 'inspection:', 'evidence_exports'];

    public function __construct(private readonly ComplianceLedger $ledger) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = $this->base();
        if (is_string($filters['chain_key'] ?? null) && $filters['chain_key'] !== '') {
            $q->where('e.chain_key', $filters['chain_key']);
        }
        if (is_string($filters['subject_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $filters['subject_id']) === 1) {
            $q->where('e.subject_id', $filters['subject_id']);
        }
        if (is_string($filters['entry_type'] ?? null) && $filters['entry_type'] !== '') {
            $q->where('e.entry_type', $filters['entry_type']);
        }

        return array_values($q->orderByDesc('e.recorded_at')->limit(500)->get()->map(fn (\stdClass $e): array => $this->present($e))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        $e = $this->base()->where('e.id', $id)->first();
        if ($e === null) {
            throw ComplianceAccess::notFound();
        }

        return $this->present($e);
    }

    /**
     * Verifica una cadena o todas las del módulo.
     *
     * @return array{valid: bool, chains: list<array<string, mixed>>}
     */
    public function verify(?string $chainKey, string $userId): array
    {
        if ($chainKey !== null && ! $this->ours($chainKey)) {
            throw ComplianceAccess::invalid('chain_key', (string) trans('compliance.errors.chain_key'));
        }
        $chains = $chainKey !== null ? [$chainKey] : array_keys(array_filter($this->ledger->heads(), fn ($h, string $k): bool => $this->ours($k), ARRAY_FILTER_USE_BOTH));
        $out = [];
        foreach ($chains as $c) {
            $out[] = $this->ledger->verify($c, $userId);
        }

        return ['valid' => ! in_array(false, array_column($out, 'valid'), true), 'chains' => $out];
    }

    public function ours(string $chainKey): bool
    {
        foreach (self::PREFIXES as $p) {
            if (str_starts_with($chainKey, $p)) {
                return true;
            }
        }

        return false;
    }

    private function base(): Builder
    {
        return DB::table('compliance_ledger_entries as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')
            ->where(function ($q): void {
                foreach (self::PREFIXES as $p) {
                    $q->orWhere('e.chain_key', 'like', $p.'%');
                }
            })
            ->select(['e.id', 'e.chain_key', 'e.seq', 'e.entry_type', 'e.subject_type', 'e.subject_id', 'e.payload_canonical', 'e.payload_hash', 'e.prev_hash',
                'e.entry_hash', 'e.actor_kind', 'e.actor_user_id', 'u.display_name as actor_name', 'e.occurred_at', 'e.recorded_at', 'e.timestamp_authority']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $e): array
    {
        return ['id' => (string) $e->id, 'chain_key' => (string) $e->chain_key, 'seq' => (int) $e->seq, 'entry_type' => (string) $e->entry_type,
            'subject_type' => (string) $e->subject_type, 'subject_id' => (string) $e->subject_id, 'payload' => json_decode((string) $e->payload_canonical, true),
            'payload_hash' => (string) $e->payload_hash, 'prev_hash' => (string) $e->prev_hash, 'entry_hash' => (string) $e->entry_hash,
            'actor_kind' => (string) $e->actor_kind, 'actor_user_id' => $e->actor_user_id, 'actor_name' => $e->actor_name,
            'occurred_at' => (string) $e->occurred_at, 'recorded_at' => (string) $e->recorded_at, 'timestamp_authority' => $e->timestamp_authority];
    }
}
