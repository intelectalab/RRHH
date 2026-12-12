<?php

namespace App\Modules\Absences\Application;

use App\Modules\Absences\Infrastructure\Models\AbsenceRequest;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\DisciplinarySuspensions;
use Illuminate\Support\Facades\DB;

/**
 * DIS-3 · RN-DIS-05 · La suspensión disciplinaria entra como ausencia del tipo «suspensión» (sin goce, del paquete de
 * país): se crea, se adjunta la carta de la medida y RRHH la registra directamente.
 */
final class DisciplinarySuspensionAbsences implements DisciplinarySuspensions
{
    public function __construct(private readonly AbsenceRequestService $absences, private readonly AbsenceTypeCatalog $types) {}

    public function register(string $employmentId, string $startsOn, string $endsOn, string $reason, string $letterPdf, string $letterName, string $userId): string
    {
        // Los tipos del paquete de país se crean en la organización la primera vez que se usan.
        $this->types->ensureCountryTypes();
        $type = DB::table('absence_types')->where('category', 'suspension')->where('status', 'active')->whereNull('deleted_at')
            ->orderByRaw("code = 'suspension' DESC")->value('id');
        if ($type === null) {
            throw new AyniException('validation_failed', 422, (string) trans('absences.requests.suspension_type_missing'), [['field' => 'measure', 'rule' => 'absence_type', 'message' => (string) trans('absences.requests.suspension_type_missing')]]);
        }
        $absence = $this->absences->create(['employment_id' => $employmentId, 'absence_type_id' => (string) $type, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'reason' => $reason], $userId);
        $absence = $this->absences->attach($absence, $letterPdf, $letterName, 'application/pdf', 'disciplinary_measure', $userId);
        /** @var AbsenceRequest $absence */
        $absence = $this->absences->register($absence, $userId)['absence'];

        return (string) $absence->id;
    }
}
