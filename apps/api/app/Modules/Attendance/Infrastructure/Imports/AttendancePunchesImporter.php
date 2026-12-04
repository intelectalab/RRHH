<?php

namespace App\Modules\Attendance\Infrastructure\Imports;

use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\PunchLedger;
use App\Modules\Attendance\Application\PunchRecorder;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Imports\ImportColumn;
use App\Shared\Imports\ImportContext;
use App\Shared\Imports\Importer;
use App\Shared\Imports\ImportValues;
use App\Shared\Imports\RowCheck;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ASI-11 · Importación de marcaciones (carga inicial o empresas que aún no marcan en el sistema) con el motor
 * de IMP-1 y las mismas reglas que la ingesta por conectores: trabajador de la empresa con relación vigente en
 * la fecha, fecha y hora válidas y no futuras, y sin otra marca del mismo tipo dentro de la ventana de duplicado
 * (asistencia.ventana_duplicado_segundos). Cada marca queda con medio «import» y su origen (source_ref
 * import:<lote>[:<origen>]); reimportar el mismo archivo no duplica. Deshacer anula la marca con otra fila
 * (RN-ASI-01): la marca importada nunca se borra.
 */
final class AttendancePunchesImporter implements Importer
{
    private const KINDS = [
        'in' => 'in', 'entrada' => 'in', 'ingreso' => 'in', 'e' => 'in',
        'out' => 'out', 'salida' => 'out', 's' => 'out',
        'break_start' => 'break_start', 'inicio_descanso' => 'break_start', 'inicio de descanso' => 'break_start', 'refrigerio' => 'break_start',
        'break_end' => 'break_end', 'fin_descanso' => 'break_end', 'fin de descanso' => 'break_end', 'retorno' => 'break_end',
    ];

    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly PunchLedger $ledger,
        private readonly EmploymentClock $clock,
        private readonly ParameterResolver $parameters,
    ) {}

    public function entity(): string
    {
        return 'attendance';
    }

    public function permission(): string
    {
        return 'time.attendance_corrections.approve';
    }

    public function columns(): array
    {
        return [
            new ImportColumn('legal_entity', true, '20123456789', ['empresa', 'ruc', 'razon_social']),
            new ImportColumn('document_type', false, 'dni', ['tipo_documento']),
            new ImportColumn('document_number', true, '45678912', ['documento', 'dni', 'numero_documento']),
            new ImportColumn('date', true, '2026-03-02', ['fecha']),
            new ImportColumn('time', true, '08:01', ['hora']),
            new ImportColumn('kind', true, 'entrada', ['tipo', 'tipo_marca', 'evento']),
            new ImportColumn('origin', false, 'Reloj anterior', ['origen', 'fuente']),
        ];
    }

    public function naturalKey(array $data): ?string
    {
        $doc = trim($data['document_number'] ?? '');

        return $doc === '' ? null : implode('|', [trim($data['legal_entity'] ?? ''), $doc, trim($data['date'] ?? ''), trim($data['time'] ?? ''), mb_strtolower(trim($data['kind'] ?? ''))]);
    }

    public function validate(array $data, ImportContext $context): RowCheck
    {
        $check = new RowCheck([]);
        $entity = $context->lookups()->legalEntity($data['legal_entity'] ?? '');
        if ($entity === null) {
            return $check->error('legal_entity', 'not_found', (string) trans('imports.catalog_missing', ['value' => $data['legal_entity'] ?? ''], $context->locale));
        }
        $employmentId = $context->lookups()->employment(($data['document_type'] ?? '') ?: 'dni', $data['document_number'] ?? '', $entity);
        if ($employmentId === null) {
            return $check->error('document_number', 'not_found', (string) trans('imports.employment_missing', [], $context->locale));
        }
        $date = ImportValues::date((string) ($data['date'] ?? ''));
        if ($date === null) {
            return $check->error('date', 'invalid', (string) trans('imports.invalid_date', [], $context->locale));
        }
        $time = trim((string) ($data['time'] ?? ''));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', $time, $m) !== 1) {
            return $check->error('time', 'invalid', (string) trans('attendance.import.invalid_time', [], $context->locale));
        }
        $kind = self::KINDS[mb_strtolower(trim((string) ($data['kind'] ?? '')))] ?? null;
        if ($kind === null) {
            return $check->error('kind', 'invalid', (string) trans('attendance.import.invalid_kind', [], $context->locale));
        }
        $tz = $this->clock->of($employmentId, CarbonImmutable::parse($date))['timezone'];
        try {
            $at = CarbonImmutable::parse(sprintf('%s %02d:%02d:%02d', $date, (int) $m[1], (int) $m[2], (int) ($m[4] ?? 0)), $tz)->utc();
        } catch (Throwable) {
            return $check->error('time', 'invalid', (string) trans('attendance.import.invalid_time', [], $context->locale));
        }
        if ($at->isFuture()) {
            return $check->error('date', 'future', (string) trans('attendance.import.future', [], $context->locale));
        }
        $employment = DB::table('employments')->where('id', $employmentId)->first(['hire_date', 'termination_date']);
        if ($employment !== null && ($date < (string) $employment->hire_date || ($employment->termination_date !== null && $date > (string) $employment->termination_date))) {
            return $check->error('date', 'outside_employment', (string) trans('attendance.import.outside_employment', [], $context->locale));
        }
        $clientId = 'import:'.hash('sha256', $employmentId.'|'.$at->toIso8601String().'|'.$kind);
        if (AttendancePunch::query()->where('client_id', $clientId)->exists()) {
            return $check->error('time', 'duplicate', (string) trans('attendance.import.already_imported', [], $context->locale));
        }
        $window = (int) $this->parameters->value('asistencia.ventana_duplicado_segundos', $entity);
        $overlap = $this->ledger->effectiveQuery()->where('employment_id', $employmentId)->where('kind', $kind)
            ->whereBetween('punched_at', [$at->subSeconds(max(0, $window)), $at->addSeconds(max(0, $window))])->exists();
        if ($overlap) {
            return $check->error('time', 'overlap', (string) trans('attendance.import.overlap', [], $context->locale));
        }
        $origin = trim((string) ($data['origin'] ?? ''));
        $check->parsed = ['employment_id' => $employmentId, 'punched_at' => $at->toIso8601String(), 'kind' => $kind, 'client_id' => $clientId, 'origin' => $origin === '' ? null : mb_substr($origin, 0, 80)];

        return $check;
    }

    public function import(array $parsed, ImportContext $context): array
    {
        $result = $this->recorder->record([
            'employment_id' => (string) $parsed['employment_id'],
            'kind' => (string) $parsed['kind'],
            'method' => 'import',
            'punched_at' => CarbonImmutable::parse((string) $parsed['punched_at']),
            'client_id' => (string) $parsed['client_id'],
            'registered_by_user_id' => $context->userId,
            'source_ref' => 'import:'.$context->jobId.($parsed['origin'] !== null ? ':'.$parsed['origin'] : ''),
        ]);

        return ['entity_id' => (string) $result['punch']->id, 'previous' => ['__created' => true]];
    }

    public function blockingReason(string $entityId, ImportContext $context): ?string
    {
        return $this->ledger->replaced([$entityId]) !== [] ? (string) trans('attendance.import.already_corrected', [], $context->locale) : null;
    }

    public function revert(string $entityId, ?array $previous, ImportContext $context): void
    {
        $punch = AttendancePunch::query()->find($entityId);
        if ($punch instanceof AttendancePunch && $this->ledger->replaced([$entityId]) === []) {
            $this->recorder->correct($punch, ['annul' => true, 'reason' => (string) trans('attendance.import.reverted', [], $context->locale)], $context->userId);
        }
    }
}
