<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\Support as S;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PRI-2 · PRI-7 · Datos de una persona en formato estructurado (JSON) para el derecho de acceso o de portabilidad y
 * para la descarga desde el portal. Solo datos del titular: no incluye contactos de emergencia ni dependientes (son
 * datos de terceros), ni notas internas, evaluaciones de otros o datos de denuncias.
 */
final class PersonalDataExport
{
    public const FORMAT_VERSION = '1';

    /** @return array<string, mixed> */
    public function build(string $personId): array
    {
        $p = DB::table('people')->where('id', $personId)->first();
        if ($p === null) {
            return [];
        }
        $documents = DB::table('person_documents')->where('person_id', $personId)->whereNull('deleted_at')->get()
            ->map(fn (\stdClass $d): array => ['type' => $d->doc_type, 'issuing_country' => $d->issuing_country,
                'number' => self::decrypt($d->number_enc), 'expires_on' => S::date($d->expires_on), 'primary' => (bool) $d->is_primary])->all();
        $addresses = DB::table('person_addresses')->where('person_id', $personId)->whereNull('deleted_at')->get()
            ->map(fn (\stdClass $a): array => ['kind' => $a->kind, 'address' => self::decrypt($a->address_enc), 'district_code' => $a->district_code,
                'country_code' => $a->country_code, 'valid_from' => S::date($a->valid_from), 'current' => (bool) $a->is_current])->all();
        $employments = DB::table('employments AS e')->join('legal_entities AS l', 'l.id', '=', 'e.legal_entity_id')->where('e.person_id', $personId)
            ->whereNull('e.deleted_at')->orderBy('e.hire_date')->get(['e.id', 'e.employee_code', 'e.hire_date', 'e.termination_date', 'e.status', 'l.legal_name'])
            ->map(function (\stdClass $e): array {
                $assignments = DB::table('employment_assignments AS a')->join('job_profiles AS j', 'j.id', '=', 'a.job_profile_id')
                    ->join('org_units AS u', 'u.id', '=', 'a.org_unit_id')->join('sites AS s', 's.id', '=', 'a.site_id')
                    ->where('a.employment_id', $e->id)->orderBy('a.valid_from')->get(['j.name AS job', 'u.name AS unit', 's.name AS site', 'a.work_modality', 'a.valid_from', 'a.valid_to'])
                    ->map(fn (\stdClass $a): array => ['job' => $a->job, 'unit' => $a->unit, 'site' => $a->site, 'work_modality' => $a->work_modality,
                        'valid_from' => S::date($a->valid_from), 'valid_to' => S::date($a->valid_to)])->all();

                return ['employer' => $e->legal_name, 'employee_code' => $e->employee_code, 'hire_date' => S::date($e->hire_date),
                    'termination_date' => S::date($e->termination_date), 'status' => $e->status, 'assignments' => array_values($assignments)];
            })->all();
        $consents = DB::table('consents AS c')->join('processing_purposes AS pp', 'pp.id', '=', 'c.processing_purpose_id')->where('c.person_id', $personId)
            ->orderBy('c.granted_at')->get(['pp.name', 'c.version', 'c.status', 'c.granted_at', 'c.revoked_at', 'c.channel'])
            ->map(fn (\stdClass $c): array => ['purpose' => $c->name, 'version' => $c->version, 'status' => $c->status, 'granted_at' => S::iso($c->granted_at),
                'revoked_at' => S::iso($c->revoked_at), 'channel' => $c->channel])->all();
        $requests = DB::table('data_subject_requests')->where('person_id', $personId)->orderBy('received_on')
            ->get(['kind', 'status', 'received_on', 'due_on', 'answered_on'])
            ->map(fn (\stdClass $r): array => ['kind' => $r->kind, 'status' => $r->status, 'received_on' => S::date($r->received_on),
                'due_on' => S::date($r->due_on), 'answered_on' => S::date($r->answered_on)])->all();

        return [
            'format_version' => self::FORMAT_VERSION,
            'generated_at' => now()->toIso8601String(),
            'person' => ['first_names' => $p->first_names, 'paternal_surname' => $p->paternal_surname, 'maternal_surname' => $p->maternal_surname,
                'preferred_name' => $p->preferred_name, 'birth_date' => S::date($p->birth_date), 'sex' => $p->sex, 'nationality_code' => $p->nationality_code,
                'marital_status' => $p->marital_status, 'personal_email' => $p->personal_email, 'mobile_phone' => $p->mobile_phone],
            'identity_documents' => array_values($documents),
            'addresses' => array_values($addresses),
            'employments' => array_values($employments),
            'consents' => array_values($consents),
            'privacy_requests' => array_values($requests),
        ];
    }

    /** PRI-7 · Toda salida de datos personales queda en el registro de accesos (inalterable). */
    public function logAccess(string $personId, ?string $userId, string $kind, string $entityType, ?string $entityId): void
    {
        DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => $kind,
            'data_category' => 'other', 'subject_person_id' => $personId, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'fields' => '{personal_data_export}', 'purpose' => 'privacy_rights', 'ip' => request()->ip(), 'occurred_at' => now()]);
    }

    private static function decrypt(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        try {
            return FieldCipher::decrypt($v);
        } catch (Throwable) {
            return null;
        }
    }
}
