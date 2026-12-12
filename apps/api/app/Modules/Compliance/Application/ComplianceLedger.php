<?php

namespace App\Modules\Compliance\Application;

use App\Modules\Compliance\Domain\Ports\TimestampAuthority;
use App\Shared\Audit\AuditLogger;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * CUM-8 · Libro inalterable de cumplimiento (compliance_ledger_entries). Solo inserción: el rol de la aplicación no
 * tiene UPDATE ni DELETE y un disparador rechaza cualquier cambio o vaciado. Otro disparador numera la fila y calcula
 * prev_hash, payload_hash y entry_hash (la aplicación no los envía): cada fila guarda la huella de la anterior de su
 * cadena (RN-CUM-12). Sin IP, agente de usuario ni sesión.
 *
 * El contenido se guarda canónico (claves ordenadas, sin espacios, UTF-8) para que la huella se pueda recalcular fuera
 * del sistema con el manifiesto de una exportación (RN-CUM-14).
 */
final class ComplianceLedger
{
    public function __construct(private readonly TimestampAuthority $tsa) {}

    /**
     * Asienta un acto. Un asiento anónimo (actor_kind anonymous_reporter) no admite usuario ni firma (lo exige la base).
     *
     * @param  array<string, mixed>  $payload
     * @return array{id: string, seq: int, entry_hash: string}
     */
    public function append(string $chainKey, string $entryType, string $subjectType, string $subjectId, array $payload, string $actorKind = 'system', ?string $actorUserId = null): array
    {
        $canonical = self::canonical($payload);
        $id = (string) DB::table('compliance_ledger_entries')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'chain_key' => $chainKey, 'entry_type' => $entryType, 'subject_type' => $subjectType,
            'subject_id' => $subjectId, 'payload' => $canonical, 'payload_canonical' => $canonical, 'actor_kind' => $actorKind,
            'actor_user_id' => $actorKind === 'anonymous_reporter' ? null : $actorUserId, 'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
        $row = DB::table('compliance_ledger_entries')->where('id', $id)->first(['seq', 'entry_hash']);

        return ['id' => $id, 'seq' => (int) ($row->seq ?? 0), 'entry_hash' => (string) ($row->entry_hash ?? '')];
    }

    /**
     * Recalcula una cadena. Si una fila no cuadra (alterada por fuera de la aplicación), abre un incidente de seguridad
     * (RN-CUM-13) y devuelve la fila y el motivo.
     *
     * @return array{chain_key: string, entries: int, valid: bool, broken_seq: int|null, reason: string|null, head_hash: string|null, incident_id: string|null}
     */
    public function verify(string $chainKey, ?string $userId = null): array
    {
        $tenant = TenancyScope::requireTenant();
        $broken = DB::selectOne('SELECT broken_seq, reason FROM verify_compliance_chain(?::uuid, ?)', [$tenant, $chainKey]);
        $count = (int) DB::table('compliance_ledger_entries')->where('chain_key', $chainKey)->count();
        $head = DB::table('compliance_ledger_entries')->where('chain_key', $chainKey)->orderByDesc('seq')->value('entry_hash');
        $incident = null;
        if ($broken !== null) {
            $incident = $this->openIncident($chainKey, (int) $broken->broken_seq, (string) $broken->reason, $userId);
        }

        return ['chain_key' => $chainKey, 'entries' => $count, 'valid' => $broken === null, 'broken_seq' => $broken === null ? null : (int) $broken->broken_seq,
            'reason' => $broken === null ? null : (string) $broken->reason, 'head_hash' => $head === null ? null : (string) $head, 'incident_id' => $incident];
    }

    /**
     * Cabezas de cadena (última huella de cada cadena) de la organización o de las cadenas indicadas.
     *
     * @param  list<string>|null  $chains
     * @return array<string, array{seq: int, entry_hash: string}>
     */
    public function heads(?array $chains = null): array
    {
        $q = DB::table('compliance_ledger_entries as e')
            ->whereRaw('e.seq = (SELECT max(x.seq) FROM compliance_ledger_entries x WHERE x.tenant_id = e.tenant_id AND x.chain_key = e.chain_key)');
        if ($chains !== null) {
            $q->whereIn('e.chain_key', $chains === [] ? ['-'] : $chains);
        }
        $out = [];
        foreach ($q->orderBy('e.chain_key')->get(['e.chain_key', 'e.seq', 'e.entry_hash']) as $r) {
            $out[(string) $r->chain_key] = ['seq' => (int) $r->seq, 'entry_hash' => (string) $r->entry_hash];
        }

        return $out;
    }

    /**
     * Ancla periódica: huella raíz de todas las cabezas de cadena, sellada por la autoridad de sellado de tiempo.
     *
     * @return array{id: string, root_hash: string, chains: int, timestamp_authority: string}
     */
    public function anchor(): array
    {
        $heads = $this->heads();
        $canonical = self::canonical($heads);
        $root = hash('sha256', $canonical);
        $stamp = $this->tsa->stamp($root);
        $id = (string) DB::table('compliance_ledger_anchors')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'chain_heads' => $canonical, 'root_hash' => $root,
            'timestamp_token' => DB::raw('convert_to('.DB::getPdo()->quote($stamp['token']).", 'UTF8')"), 'timestamp_authority' => $stamp['authority'],
        ]);

        return ['id' => $id, 'root_hash' => $root, 'chains' => count($heads), 'timestamp_authority' => $stamp['authority']];
    }

    /**
     * JSON canónico: claves de los objetos ordenadas, listas en su orden, sin espacios, UTF-8 sin escapar.
     */
    public static function canonical(mixed $value): string
    {
        return (string) json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($v) => self::sortKeys($v), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = self::sortKeys($v);
        }

        return $out;
    }

    private function openIncident(string $chainKey, int $seq, string $reason, ?string $userId): string
    {
        $hours = app(LegalParameters::class)->at(CountryPackData::tenantCountry(), 'privacidad_notificacion_incidente_horas');
        $due = is_numeric($hours['value'] ?? null) ? now()->addHours((int) $hours['value']) : now()->addDay();
        $id = (string) DB::table('privacy_incidents')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'title' => (string) trans('compliance.ledger.integrity_incident_title'), 'detected_at' => now(), 'notification_due_at' => $due,
            'description_enc' => Crypt::encryptString((string) trans('compliance.ledger.integrity_incident', ['chain' => $chainKey, 'seq' => $seq, 'reason' => $reason])),
            'data_categories' => '{compliance_ledger}', 'severity' => 'high', 'status' => 'detected', 'owner_user_id' => $userId,
        ]);
        app(AuditLogger::class)->record('compliance.ledger_integrity_failed', 'ComplianceLedgerEntry', null, null,
            ['chain_key' => $chainKey, 'broken_seq' => $seq, 'reason' => $reason, 'privacy_incident_id' => $id]);

        return $id;
    }
}
