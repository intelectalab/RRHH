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

    /**
     * @param  array<string, mixed>  $payload  sin identidades: códigos, fechas y referencias del caso
     */
    public function append(string $complaintId, string $entryType, string $onDate, array $payload, string $actorKind = 'committee'): string
    {
        $canonical = self::canonical(['act' => $entryType, 'date' => $onDate] + $payload);
        $placeholder = str_repeat('0', 64);

        // La secuencia, la huella anterior, las huellas y el truncado al día los fija el disparador compliance_ledger_chain()
        // en la base (con su propio candado por cadena); aquí van valores provisionales que el disparador reemplaza.
        return (string) DB::table('compliance_ledger_entries')->insertGetId([
            // UUID aleatorio (v4): el v7 por defecto llevaría la hora del registro en el identificador.
            'id' => (string) Str::uuid(),
            'tenant_id' => DB::table('complaints')->where('id', $complaintId)->value('tenant_id'),
            'chain_key' => self::chain($complaintId), 'seq' => 1, 'entry_type' => $entryType, 'subject_type' => self::SUBJECT, 'subject_id' => $complaintId,
            'payload' => $canonical, 'payload_canonical' => $canonical, 'payload_hash' => $placeholder, 'prev_hash' => $placeholder, 'entry_hash' => $placeholder,
            'actor_kind' => $actorKind, 'occurred_at' => $onDate.' 00:00:00+00',
        ]);
    }

    /**
     * Asientos del caso con la verificación de la cadena (verify_compliance_chain de la base).
     *
     * @return array{entries: list<array<string, mixed>>, chain_valid: bool}
     */
    public function read(string $complaintId): array
    {
        $chain = self::chain($complaintId);
        $tenant = (string) DB::table('complaints')->where('id', $complaintId)->value('tenant_id');
        $broken = DB::selectOne('SELECT broken_seq FROM verify_compliance_chain(?, ?) LIMIT 1', [$tenant, $chain]);
        $firstBroken = $broken === null ? null : (int) $broken->broken_seq;
        $entries = [];
        foreach (DB::table('compliance_ledger_entries')->where('chain_key', $chain)->orderBy('seq')->get() as $r) {
            $entries[] = ['seq' => (int) $r->seq, 'act' => (string) $r->entry_type, 'date' => substr((string) $r->occurred_at, 0, 10),
                'payload' => json_decode((string) $r->payload_canonical, true), 'entry_hash' => (string) $r->entry_hash, 'prev_hash' => (string) $r->prev_hash,
                'verified' => $firstBroken === null || (int) $r->seq < $firstBroken];
        }

        return ['entries' => $entries, 'chain_valid' => $firstBroken === null];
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
