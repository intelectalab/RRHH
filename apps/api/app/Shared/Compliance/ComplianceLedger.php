<?php

namespace App\Shared\Compliance;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * Libro inalterable de cumplimiento (compliance_ledger_entries): cada asiento guarda la huella del anterior de su
 * cadena. El disparador de la base calcula el número de orden, la huella del contenido y la del asiento; la tabla no
 * admite UPDATE ni DELETE (regla 5). No guarda IP, agente de usuario ni sesión.
 *
 * Lo usan las elecciones y las actas del comité de SST (SST-10, SST-11 · RN-SST-18) y, más adelante, el libro de
 * cumplimiento completo (CUM-8).
 */
final class ComplianceLedger
{
    private const ZERO = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Agrega un asiento a la cadena y devuelve su id, número de orden y huella.
     *
     * @param  array<string, mixed>  $payload
     * @return array{id: string, seq: int, entry_hash: string, payload_hash: string}
     */
    public function append(string $chainKey, string $entryType, string $subjectType, string $subjectId, array $payload,
        ?string $actorUserId, ?string $retainUntil = null, string $actorKind = 'user'): array
    {
        $canonical = self::canonical($payload);
        $id = (string) DB::table('compliance_ledger_entries')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'chain_key' => $chainKey, 'seq' => 1, 'entry_type' => $entryType,
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'payload' => $canonical, 'payload_canonical' => $canonical,
            'payload_hash' => self::ZERO, 'prev_hash' => self::ZERO, 'entry_hash' => self::ZERO,
            'actor_kind' => $actorUserId === null && $actorKind === 'user' ? 'system' : $actorKind, 'actor_user_id' => $actorUserId,
            'occurred_at' => now()->format('Y-m-d H:i:s.uP'), 'retain_until' => $retainUntil,
        ]);
        $row = DB::table('compliance_ledger_entries')->where('id', $id)->first(['seq', 'entry_hash', 'payload_hash']);

        return ['id' => $id, 'seq' => (int) ($row->seq ?? 0), 'entry_hash' => (string) ($row->entry_hash ?? ''), 'payload_hash' => (string) ($row->payload_hash ?? '')];
    }

    /**
     * Asientos de un sujeto, en orden.
     *
     * @return list<array<string, mixed>>
     */
    public function entriesFor(string $subjectType, string $subjectId): array
    {
        return array_values(DB::table('compliance_ledger_entries')->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->orderBy('chain_key')->orderBy('seq')->get()->map(fn (\stdClass $e): array => [
                'id' => (string) $e->id, 'chain_key' => (string) $e->chain_key, 'seq' => (int) $e->seq, 'entry_type' => (string) $e->entry_type,
                'payload_hash' => (string) $e->payload_hash, 'prev_hash' => (string) $e->prev_hash, 'entry_hash' => (string) $e->entry_hash,
                'actor_kind' => (string) $e->actor_kind, 'occurred_at' => (string) $e->occurred_at,
                'payload' => json_decode((string) $e->payload_canonical, true),
            ])->all());
    }

    /**
     * Verifica que la cadena esté completa y enlazada: cada asiento apunta a la huella del anterior y su contenido
     * coincide con su huella.
     *
     * @return array{valid: bool, entries: int, broken_at: int|null}
     */
    public function verifyChain(string $chainKey): array
    {
        $prev = self::ZERO;
        $n = 0;
        foreach (DB::table('compliance_ledger_entries')->where('chain_key', $chainKey)->orderBy('seq')->get() as $e) {
            $n++;
            if ((int) $e->seq !== $n || (string) $e->prev_hash !== $prev || hash('sha256', (string) $e->payload_canonical) !== (string) $e->payload_hash) {
                return ['valid' => false, 'entries' => $n, 'broken_at' => (int) $e->seq];
            }
            $prev = (string) $e->entry_hash;
        }

        return ['valid' => true, 'entries' => $n, 'broken_at' => null];
    }

    /**
     * JSON canónico: claves ordenadas, sin espacios, UTF-8 sin escapar.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function canonical(array $payload): string
    {
        $sort = function (mixed $v) use (&$sort): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($sort, $v);
        };

        return (string) json_encode($sort($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
