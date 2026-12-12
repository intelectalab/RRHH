<?php

namespace App\Modules\Privacy\Infrastructure\Retention;

use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Privacy\RetentionTarget;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PRI-6 · Datos de contacto de ex colaboradores que la ley no exige conservar: correo y celular personales, nombre
 * preferido, foto y contactos de emergencia. Se anonimizan pasado el plazo desde el último cese; no se tocan la
 * identidad, la dirección ni nada de planilla, asistencia o SST, que se conservan por su plazo legal.
 */
final class FormerEmployeeContactTarget implements RetentionTarget
{
    public function __construct(private readonly AuditLogger $audit, private readonly FileService $files) {}

    public function type(): string
    {
        return 'former_employee_contact';
    }

    /** @return list<string> */
    public function actions(): array
    {
        return ['anonymize'];
    }

    public function startEvent(): string
    {
        return 'termination';
    }

    public function due(CarbonImmutable $cutoff, CarbonImmutable $today, int $limit): array
    {
        $rows = DB::table('people AS p')->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->from('employments AS e')->whereColumn('e.person_id', 'p.id')->whereNull('e.deleted_at'))
            ->whereNotExists(fn ($q) => $q->from('employments AS e')->whereColumn('e.person_id', 'p.id')->whereNull('e.deleted_at')
                ->where(fn ($w) => $w->whereNotIn('e.status', ['terminated', 'cancelled'])->orWhere('e.termination_date', '>=', $cutoff->toDateString())))
            ->where(fn ($q) => $q->whereNotNull('p.personal_email')->orWhereNotNull('p.mobile_phone')->orWhereNotNull('p.photo_file_id')
                ->orWhereExists(fn ($e) => $e->from('emergency_contacts AS c')->whereColumn('c.person_id', 'p.id')->whereNull('c.deleted_at')))
            ->orderBy('p.id')->limit($limit)->get(['p.id']);

        return array_values($rows->map(function (\stdClass $p): array {
            $code = DB::table('employments')->where('person_id', $p->id)->orderByDesc('termination_date')->value('employee_code');

            return ['id' => (string) $p->id, 'person_id' => (string) $p->id, 'label' => (string) ($code ?? $p->id)];
        })->all());
    }

    public function apply(string $id, string $action, string $reason): bool
    {
        $p = DB::table('people')->where('id', $id)->lockForUpdate()->first();
        if ($p === null) {
            return false;
        }
        $contacts = DB::table('emergency_contacts')->where('person_id', $id)->whereNull('deleted_at')->count();
        if ($p->personal_email === null && $p->mobile_phone === null && $p->photo_file_id === null && $contacts === 0) {
            return false;
        }
        DB::table('people')->where('id', $id)->update(['personal_email' => null, 'mobile_phone' => null, 'preferred_name' => null, 'photo_file_id' => null]);
        DB::table('emergency_contacts')->where('person_id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'full_name' => '—', 'phone_enc' => FieldCipher::encrypt('—')]);
        if ($p->photo_file_id !== null) {
            try {
                $this->files->delete((string) $p->photo_file_id);
            } catch (Throwable) {
                // El archivo ya no estaba: la referencia igual queda limpia.
            }
        }
        $this->audit->record('privacy.contact_data_anonymized', 'Person', $id, null,
            ['fields' => ['personal_email', 'mobile_phone', 'preferred_name', 'photo_file_id'], 'emergency_contacts' => $contacts], $reason);

        return true;
    }
}
