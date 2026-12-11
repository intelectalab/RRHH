<?php

namespace App\Modules\Grievances\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DEN-8 · RN-DEN-14 · Libro inalterable del procedimiento: cada acto se asienta en compliance_ledger_entries en la
 * cadena del caso («complaint:{id}»), encadenado por huella con el asiento anterior. El asiento no lleva la identidad
 * del denunciante, ni IP, ni hora: solo la fecha del acto (las marcas de tiempo quedan en la medianoche UTC del día y el
 * identificador es aleatorio).
 */
final class CaseLedger
{
    public const SUBJECT = 'complaint';

    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param  array<string, mixed>  $payload  sin identidades: códigos, fechas y referencias del caso
     */
    public function append(string $complaintId, string $entryType, string $onDate, array $payload, string $actorKind = 'committee'): string
    {
        $chain = self::chain($complaintId);
        $last = DB::table('compliance_ledger_entries')->where('chain_key', $chain)->orderByDesc('seq')->lockForUpdate()->first(['seq', 'entry_hash']);
        $seq = $last === null ? 1 : (int) $last->seq + 1;
        $prev = $last === null ? self::GENESIS : (string) $last->entry_hash;
        $body = ['act' => $entryType, 'date' => $onDate] + $payload;
        $canonical = self::canonical($body);
        $payloadHash = hash('sha256', $canonical);
        $entryHash = hash('sha256', $chain.'|'.$seq.'|'.$entryType.'|'.$prev.'|'.$payloadHash);
        $day = $onDate.' 00:00:00+00';

        return (string) DB::table('compliance_ledger_entries')->insertGetId([
            // UUID aleatorio (v4): el v7 por defecto llevaría la hora del registro en el identificador.
            'id' => (string) Str::uuid(),
            'tenant_id' => DB::table('complaints')->where('id', $complaintId)->value('tenant_id'),
            'chain_key' => $chain, 'seq' => $seq, 'entry_type' => $entryType, 'subject_type' => self::SUBJECT, 'subject_id' => $complaintId,
            'payload' => $canonical, 'payload_canonical' => $canonical, 'payload_hash' => $payloadHash, 'prev_hash' => $prev, 'entry_hash' => $entryHash,
            'actor_kind' => $actorKind, 'occurred_at' => $day, 'recorded_at' => $day,
        ]);
    }

    /**
     * Asientos del caso con la verificación de la cadena.
     *
     * @return array{entries: list<array<string, mixed>>, chain_valid: bool}
     */
    public function read(string $complaintId): array
    {
        $rows = DB::table('compliance_ledger_entries')->where('chain_key', self::chain($complaintId))->orderBy('seq')->get();
        $prev = self::GENESIS;
        $valid = true;
        $entries = [];
        foreach ($rows as $r) {
            $payloadHash = hash('sha256', (string) $r->payload_canonical);
            $expected = hash('sha256', $r->chain_key.'|'.$r->seq.'|'.$r->entry_type.'|'.$prev.'|'.$payloadHash);
            $ok = $payloadHash === $r->payload_hash && $r->prev_hash === $prev && $expected === $r->entry_hash;
            $valid = $valid && $ok;
            $prev = (string) $r->entry_hash;
            $entries[] = ['seq' => (int) $r->seq, 'act' => (string) $r->entry_type, 'date' => substr((string) $r->occurred_at, 0, 10),
                'payload' => json_decode((string) $r->payload_canonical, true), 'entry_hash' => (string) $r->entry_hash, 'prev_hash' => (string) $r->prev_hash, 'verified' => $ok];
        }

        return ['entries' => $entries, 'chain_valid' => $valid];
    }

    public static function chain(string $complaintId): string
    {
        return self::SUBJECT.':'.$complaintId;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function canonical(array $value): string
    {
        $sort = function (mixed $v) use (&$sort): mixed {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($sort, $v);
            }

            return $v;
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
