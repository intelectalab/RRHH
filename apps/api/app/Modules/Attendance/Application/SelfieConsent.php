<?php

namespace App\Modules\Attendance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * ASI-3 · RN-ASI-08 · ADR 0036 (D-16) · Consentimiento para la selfie de marcación y la detección de vida.
 *
 * - La selfie solo se toma con consentimiento vigente de la persona (finalidad asistencia_selfie, categoría
 *   biométrica); sin consentimiento se ofrece el método alternativo: la marca entra con ubicación y sin foto.
 * - La detección de vida (comparación con el proveedor) solo actúa si la organización la activó, hay una
 *   evaluación de impacto biométrica aprobada y la persona consintió. Sin consentimiento nunca se consulta.
 */
final class SelfieConsent
{
    public const PURPOSE = 'asistencia_selfie';

    public const VERSION = '1';

    public function __construct(private readonly ParameterResolver $parameters, private readonly AuditLogger $audit) {}

    public function granted(?string $personId): bool
    {
        if ($personId === null) {
            return false;
        }
        $purpose = $this->purposeId(false);

        return $purpose !== null && DB::table('consents')->where('person_id', $personId)->where('processing_purpose_id', $purpose)
            ->where('status', 'granted')->exists();
    }

    public function grant(string $personId, string $channel, ?string $userId): string
    {
        $existing = $this->current($personId);
        if ($existing !== null) {
            return $existing;
        }
        $text = (string) trans('attendance.selfie.consent_text');
        $id = (string) DB::table('consents')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'person_id' => $personId, 'processing_purpose_id' => $this->purposeId(true),
            'version' => self::VERSION, 'text_hash' => hash('sha256', $text), 'status' => 'granted', 'granted_at' => now(),
            'channel' => in_array($channel, ['portal', 'paper', 'kiosk'], true) ? $channel : 'portal',
            'evidence' => json_encode(['recorded_by_user_id' => $userId, 'ip' => request()->ip()], JSON_THROW_ON_ERROR),
        ]);
        $this->audit->record('attendance.selfie_consent.granted', 'consent', $id, null, ['person_id' => $personId, 'purpose' => self::PURPOSE, 'version' => self::VERSION]);

        return $id;
    }

    public function revoke(string $personId): bool
    {
        $id = $this->current($personId);
        if ($id === null) {
            return false;
        }
        DB::table('consents')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->audit->record('attendance.selfie_consent.revoked', 'consent', $id, ['status' => 'granted'], ['status' => 'revoked']);

        return true;
    }

    /**
     * Detección de vida activa para esta persona: parámetro de la organización, evaluación de impacto biométrica
     * aprobada (de la empresa o de toda la organización) y consentimiento vigente.
     */
    public function livenessActive(?string $legalEntityId, ?string $personId): bool
    {
        if (! (bool) $this->parameters->value('asistencia.verificacion_facial', $legalEntityId)) {
            return false;
        }

        return $this->assessmentApproved($legalEntityId) && $this->granted($personId);
    }

    public function assessmentApproved(?string $legalEntityId): bool
    {
        return DB::table('impact_assessments')->where('processing_kind', 'biometric')->where('status', 'approved')->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId))->exists();
    }

    private function current(string $personId): ?string
    {
        $purpose = $this->purposeId(false);
        $id = $purpose === null ? null : DB::table('consents')->where('person_id', $personId)->where('processing_purpose_id', $purpose)
            ->where('status', 'granted')->value('id');

        return $id === null ? null : (string) $id;
    }

    private function purposeId(bool $create): ?string
    {
        $id = DB::table('processing_purposes')->where('code', self::PURPOSE)->whereNull('deleted_at')->value('id');
        if ($id === null && $create) {
            $id = DB::table('processing_purposes')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'code' => self::PURPOSE, 'name' => (string) trans('attendance.selfie.purpose_name'),
                'legal_basis' => 'consent', 'description' => (string) trans('attendance.selfie.purpose_description'),
                'data_categories' => '{biometric}', 'requires_consent' => true,
            ]);
        }

        return $id === null ? null : (string) $id;
    }
}
