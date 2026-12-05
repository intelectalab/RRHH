<?php

/**
 * ASI-8 · Cálculo diario de asistencia · ASI-9 · Incidencias y regularización · ASI-10 · Tablero y registro legal ·
 * BHO-1 · Solicitud y autorización de horas extra · BHO-2 · Cálculo de sobretiempo.
 *
 * Horario de oficina de lunes a viernes, 08:00–17:00 con una hora de refrigerio (480 minutos), tolerancia de 10
 * minutos y sobretiempo desde 30 minutos (política). Semana del lunes 5 de octubre de 2026 en Lima; «hoy» es el
 * lunes 12 a las 10:00 (15:00 UTC).
 */

use App\Modules\Attendance\Application\PunchRecorder;
use App\Modules\Attendance\Infrastructure\Subscribers\RecalculateAttendanceDays;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\AbsenceIncidents;
use App\Shared\Time\ApprovedAbsences;
use App\Shared\Time\AttendanceRecords;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;
use Tests\Support\PayrollFixtures;

uses(DatabaseTransactions::class);

const ASIC_TENANT = 'aaaaaaaa-a5c8-4000-8000-00000000000a';
const ASIC_OTHER = 'bbbbbbbb-a5c8-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    TenancyScope::clear();
    F::tenant(ASIC_TENANT, 'asic-org');
    F::tenant(ASIC_OTHER, 'asic-otra');
    app(LegalParameters::class)->sync('PE');
    // Para la prueba: dos horas en el primer tramo y franja nocturna de 22:00 a 06:00 (en el catálogo, por validar).
    DB::table('legal_parameters')->where('code', 'sobretiempo_tramo1_horas')->whereNull('labor_regime_code')->update(['value_numeric' => '2', 'valid_from' => '2020-01-01']);
    DB::table('legal_parameters')->where('code', 'jornada_nocturna_franja')->whereNull('labor_regime_code')->update(['value_json' => json_encode('22:00-06:00'), 'valid_from' => '2020-01-01']);
    $this->org = F::organization(ASIC_TENANT);
    $this->admin = F::user(ASIC_TENANT, 'admin_empresa');
    $this->hr = F::user(ASIC_TENANT, 'rrhh');
    $this->boss = F::user(ASIC_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(ASIC_TENANT, 'empleado', $this->org['person']);
    $this->bossUser = $this->boss;
    $this->emp = $this->org['employment'];

    $schedule = asic($this->admin, 'POST', '/work-schedules', ['code' => 'OFI', 'name' => 'Oficina', 'kind' => 'fixed', 'break_minutes' => 60,
        'days' => array_map(fn (int $d) => ['day_index' => $d, 'start_time' => '08:00', 'end_time' => '17:00'], [1, 2, 3, 4, 5])])->assertCreated();
    foreach ([$this->emp, $this->org['bossEmployment']] as $e) {
        asic($this->admin, 'POST', "/employments/{$e}/work-schedules", ['work_schedule_id' => $schedule->json('data.id'), 'effective_from' => '2026-01-01'])->assertCreated();
    }
    asic($this->admin, 'POST', '/time-policies', ['name' => 'General', 'tolerance_minutes' => 10, 'min_overtime_minutes' => 30,
        'overtime_compensation' => 'choice', 'effective_from' => '2026-01-01'])->assertCreated();

    // Ausencia aprobada de día completo el miércoles 7 (puerto de ausencias, AUS-2).
    TenancyScope::runAs(ASIC_TENANT, function (): void {
        DB::table('absence_types')->insert(['id' => '0195f000-0000-7000-8000-0000000000a8', 'tenant_id' => ASIC_TENANT, 'code' => 'DESCANSO_MEDICO', 'name' => 'Descanso médico', 'category' => 'medical_leave']);
        DB::table('absence_requests')->insert(['id' => '0195f000-0000-7000-8000-0000000000a7', 'tenant_id' => ASIC_TENANT, 'employment_id' => $this->emp,
            'absence_type_id' => '0195f000-0000-7000-8000-0000000000a8', 'starts_at' => '2026-10-07 05:00:00+00', 'ends_at' => '2026-10-08 04:59:59+00']);
    });
    app()->instance(ApprovedAbsences::class, new class implements ApprovedAbsences
    {
        public function on(string $employmentId, string $date): array
        {
            return $date === '2026-10-07' ? [['id' => '0195f000-0000-7000-8000-0000000000a7', 'absence_type_id' => '0195f000-0000-7000-8000-0000000000a8',
                'absence_type_code' => 'DESCANSO_MEDICO', 'unit' => 'days', 'starts_on' => '2026-10-07', 'ends_on' => '2026-10-07', 'start_time' => null,
                'end_time' => null, 'is_paid' => true, 'affects_attendance' => true]] : [];
        }

        public function justifiesFullDay(string $employmentId, string $date): bool
        {
            return $date === '2026-10-07';
        }
    });

    // La semana del colaborador.
    $week = [
        // Lunes: tarde (08:20) y se queda hasta las 20:30, con refrigerio marcado.
        ['2026-10-05 08:20', 'in'], ['2026-10-05 12:00', 'break_start'], ['2026-10-05 13:00', 'break_end'], ['2026-10-05 20:30', 'out'],
        // Martes: no marca (falta). Miércoles: descanso médico aprobado. Jueves: entra y no marca la salida.
        ['2026-10-08 07:58', 'in'],
        // Viernes: jornada normal; diez minutos de más no llegan al mínimo de sobretiempo de la política.
        ['2026-10-09 07:55', 'in'], ['2026-10-09 12:00', 'break_start'], ['2026-10-09 13:00', 'break_end'], ['2026-10-09 17:05', 'out'],
        // Sábado (descanso): trabaja de 18:00 a 23:30; hora y media cae en la franja nocturna.
        ['2026-10-10 18:00', 'in'], ['2026-10-10 23:30', 'out'],
    ];
    foreach ($week as [$at, $kind]) {
        asicPunch($this->employee, $at, $kind);
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function asic($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Marca propia a la hora local de Lima indicada. */
function asicPunch($user, string $local, string $kind): string
{
    test()->travelTo(CarbonImmutable::parse($local, 'America/Lima')->utc());
    $r = asic($user, 'POST', '/time-punches', ['kind' => $kind])->assertCreated();

    return (string) $r->json('data.id');
}

/**
 * @return array<string, array<string, mixed>>
 */
function asicDays($user, string $from = '2026-10-05', string $to = '2026-10-11'): array
{
    $emp = (string) test()->emp;
    $r = asic($user, 'GET', "/attendance-days?filter[employment_id]={$emp}&filter[from]={$from}&filter[to]={$to}&per_page=200")->assertOk();

    return collect($r->json('data'))->keyBy('date')->all();
}

test('ASI-8 · cálculo diario: tardanza con la tolerancia de la política, falta, ausencia aprobada, marca incompleta, descanso trabajado y nocturnas', function (): void {
    $run = asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-11', 'employment_id' => $this->emp]);
    $this->assertMatchesOpenApi($run, 'post', '/attendance-days/recalculate', 200);
    expect($run->json('data'))->toMatchArray(['employments' => 1, 'days' => 7, 'changed' => 7, 'locked' => 0]);

    $list = asic($this->hr, 'GET', "/attendance-days?filter[employment_id]={$this->emp}&filter[from]=2026-10-05&filter[to]=2026-10-11");
    $this->assertMatchesOpenApi($list, 'get', '/attendance-days', 200);
    $days = collect($list->json('data'))->keyBy('date');

    // Lunes: tardanza desde la hora de inicio (pasó la tolerancia de 10 minutos), 670 minutos trabajados y 190 de sobretiempo por calificar.
    expect($days['2026-10-05'])->toMatchArray(['status' => 'complete', 'late_minutes' => 20, 'worked_minutes' => 670, 'break_minutes' => 60,
        'overtime_minutes' => 190, 'overtime_tier1_minutes' => 120, 'overtime_tier2_minutes' => 70, 'first_in' => '08:20', 'last_out' => '20:30', 'scheduled_minutes' => 480])
        ->and($days['2026-10-05']['scheduled']['tolerance_minutes'])->toBe(10);
    // Martes sin marcas ni ausencia: falta injustificada. Miércoles: la ausencia aprobada no genera falta.
    expect($days['2026-10-06']['status'])->toBe('absent')
        ->and($days['2026-10-07']['status'])->toBe('leave')->and($days['2026-10-07']['absence_request_id'])->toBe('0195f000-0000-7000-8000-0000000000a7');
    // Jueves: entrada sin salida → incompleta, sin suponer la hora de salida (RN-ASI-06).
    expect($days['2026-10-08'])->toMatchArray(['status' => 'incomplete', 'worked_minutes' => 0]);
    // Viernes: 10 minutos de más no llegan al mínimo de la política.
    expect($days['2026-10-09'])->toMatchArray(['status' => 'complete', 'late_minutes' => 0, 'overtime_minutes' => 0, 'worked_minutes' => 490]);
    // Sábado de descanso trabajado: todo es sobretiempo por calificar con su regla, 90 minutos nocturnos.
    expect($days['2026-10-10'])->toMatchArray(['status' => 'rest', 'rest_day_worked' => true, 'worked_minutes' => 330, 'overtime_minutes' => 330, 'night_minutes' => 90]);
    expect($days['2026-10-11']['status'])->toBe('rest');

    // Detalle con marcas, incidencias y la calificación del sobretiempo.
    $show = asic($this->hr, 'GET', '/attendance-days/'.$days['2026-10-05']['id']);
    $this->assertMatchesOpenApi($show, 'get', '/attendance-days/{id}', 200);
    expect($show->json('data.punches'))->toHaveCount(4)
        ->and(collect($show->json('data.incidents'))->pluck('kind')->all())->toBe(['late'])
        ->and(collect($show->json('data.overtime'))->map(fn ($o) => $o['tier'].':'.$o['status'].':'.$o['minutes'])->all())->toBe(['tier1:pending:120', 'tier2:pending:70']);

    // Idempotente: sin cambios en las entradas, no reescribe nada.
    expect(asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-11', 'employment_id' => $this->emp])->json('data.changed'))->toBe(0);

    // Una marca que llega tarde (reloj con retraso) rehace el día por el evento de la marca.
    TenancyScope::runAs(ASIC_TENANT, function (): void {
        $punch = app(PunchRecorder::class)->record(['employment_id' => $this->emp, 'kind' => 'out', 'method' => 'import',
            'punched_at' => CarbonImmutable::parse('2026-10-08 17:10', 'America/Lima'), 'source_ref' => 'reloj'])['punch'];
        $event = OutboxEvent::query()->where('event_type', 'attendance.punched.v1')->where('aggregate_id', $punch->id)->firstOrFail();
        app(RecalculateAttendanceDays::class)->handle($event);
    });
    expect(asicDays($this->hr)['2026-10-08'])->toMatchArray(['status' => 'complete', 'worked_minutes' => 552]);

    // El colaborador ve lo suyo; otra organización no ve nada.
    expect(collect(asic($this->employee, 'GET', '/attendance-days')->json('data'))->pluck('employment_id')->unique()->all())->toBe([$this->emp]);
    asic($this->employee, 'GET', '/attendance-days/'.$days['2026-10-05']['id'])->assertOk();
    $other = F::user(ASIC_OTHER, 'admin_empresa');
    asic($other, 'GET', '/attendance-days/'.$days['2026-10-05']['id'])->assertNotFound();
    expect(asic($other, 'GET', '/attendance-days')->json('data'))->toBe([]);

    // Sin permiso de recalcular (colaborador) → 403; rango inválido → 422; módulo apagado → 403.
    $denied = asic($this->employee, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-06']);
    $this->assertMatchesOpenApi($denied, 'post', '/attendance-days/recalculate', 403);
    $invalid = asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-12-31']);
    $this->assertMatchesOpenApi($invalid, 'post', '/attendance-days/recalculate', 422);
    IdentityFixtures::disableModule(ASIC_TENANT, 'attendance');
    $off = asic($this->hr, 'GET', '/attendance-days');
    $this->assertMatchesOpenApi($off, 'get', '/attendance-days', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('ASI-8 · con el módulo activo, el resumen para planilla toma del cálculo los días laborados y la planilla recibe faltas, tardanzas y nocturnas', function (): void {
    asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-11', 'employment_id' => $this->emp])->assertOk();
    TenancyScope::runAs(ASIC_TENANT, function (): void {
        $summary = app(AbsenceIncidents::class)->summary($this->emp, '2026-10-05', '2026-10-11');
        $kinds = collect($summary['days'])->pluck('kind', 'date');
        expect($summary['source'])->toBe('attendance')
            ->and($kinds['2026-10-06'])->toBe('unjustified_absence')
            ->and($kinds['2026-10-05'])->toBe('worked')
            ->and($summary['totals']['unjustified_absence_days'])->toBe(1);
        $items = collect(app(AttendanceRecords::class)->payrollItems($this->emp, '2026-10-05', '2026-10-11'))->keyBy('source_type');
        expect($items['attendance:absence']['concept_code'])->toBe('faltas')->and($items['attendance:absence']['quantity'])->toBe('1')
            ->and($items['attendance:late']['quantity'])->toBe('20')
            ->and($items['attendance:night']['quantity'])->toBe('1.5000')
            // Sin aprobar, el sobretiempo no llega a planilla (RN-BHO-01).
            ->and($items->has('overtime:he_tramo1'))->toBeFalse();
    });
});

test('ASI-9 · el colaborador pide la regularización, el jefe ve las incidencias de su equipo y al aprobar se crea la corrección enlazada', function (): void {
    asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-11'])->assertOk();

    // El jefe ve por día las incidencias de su equipo.
    $team = asic($this->boss, 'GET', '/attendance-incidents?filter[date]=2026-10-08');
    $this->assertMatchesOpenApi($team, 'get', '/attendance-incidents', 200);
    expect(collect($team->json('data'))->map(fn ($i) => $i['employment_id'].':'.$i['kind'])->all())->toContain($this->emp.':missing_punch');

    // Marca omitida: el colaborador indica la hora correcta y el motivo.
    $req = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'missing_punch', 'proposed_kind' => 'out',
        'proposed_punched_at' => '2026-10-08T22:00:00Z', 'reason' => 'Olvidé marcar la salida']);
    $this->assertMatchesOpenApi($req, 'post', '/attendance-corrections', 201);
    expect($req->json('data'))->toMatchArray(['status' => 'pending', 'date' => '2026-10-08', 'approval_request_id' => null]);
    $id = (string) $req->json('data.id');

    // El colaborador no aprueba (403); el jefe sí, y la marca nueva queda enlazada a la solicitud.
    $self = asic($this->employee, 'POST', "/attendance-corrections/{$id}/approve");
    $this->assertMatchesOpenApi($self, 'post', '/attendance-corrections/{id}/approve', 403);
    $ok = asic($this->boss, 'POST', "/attendance-corrections/{$id}/approve", ['reason' => 'Confirmado con el supervisor']);
    $this->assertMatchesOpenApi($ok, 'post', '/attendance-corrections/{id}/approve', 200);
    expect($ok->json('data.status'))->toBe('approved')->and($ok->json('data.resulting_punch_id'))->not->toBeNull();
    $again = asic($this->boss, 'POST', "/attendance-corrections/{$id}/approve");
    $this->assertMatchesOpenApi($again, 'post', '/attendance-corrections/{id}/approve', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    TenancyScope::runAs(ASIC_TENANT, function () use ($ok, $id): void {
        $punch = DB::table('attendance_punches')->where('id', $ok->json('data.resulting_punch_id'))->first();
        expect($punch->correction_request_id)->toBe($id)->and($punch->method)->toBe('manual')->and($punch->correction_reason)->toBe('Olvidé marcar la salida');
        expect(DB::table('audit_events')->where('action', 'attendance.correction.approved')->where('entity_id', $id)->exists())->toBeTrue();
    });
    expect(asicDays($this->hr)['2026-10-08'])->toMatchArray(['status' => 'complete', 'worked_minutes' => 542]);

    // Hora errada: la corrección aprobada enlaza a la marca original, que no cambia.
    $lateIn = TenancyScope::runAs(ASIC_TENANT, fn () => (string) DB::table('attendance_punches')->where('employment_id', $this->emp)
        ->where('kind', 'in')->where('punched_at', CarbonImmutable::parse('2026-10-05 08:20', 'America/Lima')->utc())->value('id'));
    $wrong = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'wrong_time', 'target_punch_id' => $lateIn,
        'proposed_punched_at' => '2026-10-05T13:05:00Z', 'reason' => 'El reloj se demoró']);
    $wrong->assertCreated();
    $dup = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'wrong_time', 'target_punch_id' => $lateIn,
        'proposed_punched_at' => '2026-10-05T13:00:00Z', 'reason' => 'Otra vez']);
    $this->assertMatchesOpenApi($dup, 'post', '/attendance-corrections', 409);
    $approved = asic($this->hr, 'POST', '/attendance-corrections/'.$wrong->json('data.id').'/approve')->assertOk();
    TenancyScope::runAs(ASIC_TENANT, function () use ($approved, $lateIn): void {
        expect(DB::table('attendance_punches')->where('id', $approved->json('data.resulting_punch_id'))->value('corrects_punch_id'))->toBe($lateIn);
        expect(DB::table('attendance_punches')->where('id', $lateIn)->value('kind'))->toBe('in');
    });
    expect(asicDays($this->hr)['2026-10-05']['late_minutes'])->toBe(0);

    // Rechazo con motivo, cancelación de quien pidió y validación.
    $req2 = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'missing_punch', 'proposed_kind' => 'in', 'proposed_punched_at' => '2026-10-06T13:00:00Z', 'reason' => 'Vine']);
    $reject = asic($this->boss, 'POST', '/attendance-corrections/'.$req2->json('data.id').'/reject', ['reason' => 'No hay registro de ingreso']);
    $this->assertMatchesOpenApi($reject, 'post', '/attendance-corrections/{id}/reject', 200);
    expect($reject->json('data.status'))->toBe('rejected');
    $req3 = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'missing_punch', 'proposed_kind' => 'in', 'proposed_punched_at' => '2026-10-06T13:10:00Z', 'reason' => 'Vine, de verdad']);
    // Solo quien la pidió la cancela: para el jefe, la de su colaborador está fuera de su alcance de «crear».
    asic($this->boss, 'POST', '/attendance-corrections/'.$req3->json('data.id').'/cancel')->assertNotFound();
    $cancel = asic($this->employee, 'POST', '/attendance-corrections/'.$req3->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/attendance-corrections/{id}/cancel', 200);
    $bad = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'wrong_time', 'reason' => 'Sin marca']);
    $this->assertMatchesOpenApi($bad, 'post', '/attendance-corrections', 422);
    $list = asic($this->employee, 'GET', '/attendance-corrections');
    $this->assertMatchesOpenApi($list, 'get', '/attendance-corrections', 200);
    expect($list->json('data'))->toHaveCount(4);
    $shown = asic($this->employee, 'GET', '/attendance-corrections/'.$id);
    $this->assertMatchesOpenApi($shown, 'get', '/attendance-corrections/{id}', 200);
    asic(F::user(ASIC_OTHER, 'admin_empresa'), 'GET', '/attendance-corrections/'.$id)->assertNotFound();

    // Justificar la falta del martes: deja el día justificado y no se descuenta.
    $tuesday = asicDays($this->hr)['2026-10-06']['id'];
    $justified = asic($this->boss, 'POST', "/attendance-days/{$tuesday}/justify", ['justification' => 'Trámite autorizado por el jefe']);
    $this->assertMatchesOpenApi($justified, 'post', '/attendance-days/{id}/justify', 200);
    expect($justified->json('data.status'))->toBe('justified');
    asic($this->employee, 'POST', "/attendance-days/{$tuesday}/justify", ['justification' => 'Yo mismo'])->assertForbidden();
});

test('ASI-9 · WFL-2 · con un flujo publicado, la regularización la aprueba el centro de aprobaciones', function (): void {
    asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-08', 'to' => '2026-10-08'])->assertOk();
    $flow = asic($this->admin, 'POST', '/approval-flows', ['name' => 'Regularizaciones', 'subject_type' => 'attendance_correction',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'manager']]]]]])->assertCreated();
    asic($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();

    $req = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'missing_punch', 'proposed_kind' => 'out',
        'proposed_punched_at' => '2026-10-08T22:00:00Z', 'reason' => 'Olvidé marcar'])->assertCreated();
    expect($req->json('data.approval_request_id'))->not->toBeNull();
    $direct = asic($this->hr, 'POST', '/attendance-corrections/'.$req->json('data.id').'/approve');
    $this->assertMatchesOpenApi($direct, 'post', '/attendance-corrections/{id}/approve', 409);
    expect($direct->json('error.code'))->toBe('managed_by_flow');

    asic($this->boss, 'POST', '/approval-requests/'.$req->json('data.approval_request_id').'/approve')->assertOk();
    expect(asic($this->employee, 'GET', '/attendance-corrections/'.$req->json('data.id'))->json('data.status'))->toBe('approved');
    expect(asicDays($this->hr)['2026-10-08']['status'])->toBe('complete');
});

test('BHO-1 · BHO-2 · el sobretiempo no autorizado se lista para el jefe; reconocido, va a planilla por tramos; la autorización indica pago o compensación', function (): void {
    asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-11'])->assertOk();

    // Lo detectado sin autorización espera decisión, por tramo y con explicación.
    $pending = asic($this->boss, 'GET', "/overtime-records?filter[employment_id]={$this->emp}");
    $this->assertMatchesOpenApi($pending, 'get', '/overtime-records', 200);
    $rows = collect($pending->json('data'));
    expect($rows->map(fn ($r) => $r['date'].':'.$r['tier'].':'.$r['minutes'])->sort()->values()->all())
        ->toBe(['2026-10-05:tier1:120', '2026-10-05:tier2:70', '2026-10-10:rest_day:330']);
    expect($rows->firstWhere('tier', 'tier1')['explanation'])->toMatchArray(['rule' => 'RN-BHO-02', 'tier1_limit_minutes' => 120, 'pending_minutes' => 190, 'tier1_parameter' => 'sobretiempo_tramo1_horas']);

    // El jefe reconoce el del lunes para pago; el colaborador no puede decidir el suyo.
    asic($this->employee, 'POST', '/overtime-records/approve', ['employment_id' => $this->emp, 'date' => '2026-10-05', 'compensation' => 'pay', 'reason' => 'Mío'])->assertForbidden();
    $ok = asic($this->boss, 'POST', '/overtime-records/approve', ['employment_id' => $this->emp, 'date' => '2026-10-05', 'compensation' => 'pay', 'reason' => 'Cierre de inventario']);
    $this->assertMatchesOpenApi($ok, 'post', '/overtime-records/approve', 201);
    expect($ok->json('data'))->toMatchArray(['status' => 'approved', 'is_after_the_fact' => true, 'compensation' => 'pay', 'minutes' => 190]);
    $none = asic($this->boss, 'POST', '/overtime-records/approve', ['employment_id' => $this->emp, 'date' => '2026-10-05', 'reason' => 'Otra vez']);
    $this->assertMatchesOpenApi($none, 'post', '/overtime-records/approve', 409);

    // El del sábado lo rechaza con motivo: no se paga ni se acredita.
    $rej = asic($this->boss, 'POST', '/overtime-records/reject', ['employment_id' => $this->emp, 'date' => '2026-10-10', 'reason' => 'No autorizado']);
    $this->assertMatchesOpenApi($rej, 'post', '/overtime-records/reject', 201);
    expect(asic($this->boss, 'GET', "/overtime-records?filter[employment_id]={$this->emp}")->json('data'))->toBe([]);

    TenancyScope::runAs(ASIC_TENANT, function (): void {
        $items = collect(app(AttendanceRecords::class)->payrollItems($this->emp, '2026-10-05', '2026-10-11'))->keyBy('source_type');
        expect($items['overtime:he_tramo1']['quantity'])->toBe('2.0000')
            ->and($items['overtime:he_tramo2']['quantity'])->toBe('1.1667')
            ->and($items->has('overtime:feriado_trabajado'))->toBeFalse();
    });

    // Autorización previa con destino: la política admite elegir; aprobada para compensar, no va a planilla.
    $this->travelTo(CarbonImmutable::parse('2026-10-12 14:00:00'));
    $req = asic($this->employee, 'POST', '/overtime-requests', ['date' => '2026-10-13', 'minutes' => 60, 'compensation' => 'pay', 'reason' => 'Entrega del proyecto']);
    $this->assertMatchesOpenApi($req, 'post', '/overtime-requests', 201);
    expect($req->json('data'))->toMatchArray(['status' => 'pending', 'is_after_the_fact' => false]);
    $dupReq = asic($this->employee, 'POST', '/overtime-requests', ['date' => '2026-10-13', 'minutes' => 30, 'reason' => 'Otra']);
    $this->assertMatchesOpenApi($dupReq, 'post', '/overtime-requests', 409);
    $approve = asic($this->boss, 'POST', '/overtime-requests/'.$req->json('data.id').'/approve', ['compensation' => 'time_bank']);
    $this->assertMatchesOpenApi($approve, 'post', '/overtime-requests/{id}/approve', 200);
    expect($approve->json('data'))->toMatchArray(['status' => 'approved', 'compensation' => 'time_bank']);
    $reapprove = asic($this->boss, 'POST', '/overtime-requests/'.$req->json('data.id').'/approve');
    $this->assertMatchesOpenApi($reapprove, 'post', '/overtime-requests/{id}/approve', 409);
    $cancel = asic($this->employee, 'POST', '/overtime-requests/'.$req->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/overtime-requests/{id}/cancel', 200);

    // Trabaja el martes 13 hasta las 18:30 (90 minutos de más) con 60 autorizados: se reconocen 60 y 30 vuelven a «por calificar» (RN-BHO-08).
    $r2 = asic($this->employee, 'POST', '/overtime-requests', ['date' => '2026-10-13', 'minutes' => 60, 'reason' => 'Entrega']);
    asic($this->boss, 'POST', '/overtime-requests/'.$r2->json('data.id').'/approve')->assertOk();
    foreach ([['2026-10-13 08:00', 'in'], ['2026-10-13 12:00', 'break_start'], ['2026-10-13 13:00', 'break_end'], ['2026-10-13 18:30', 'out']] as [$at, $k]) {
        asicPunch($this->employee, $at, $k);
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-14 15:00:00'));
    asic($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-13', 'to' => '2026-10-13', 'employment_id' => $this->emp])->assertOk();
    $tue = collect(asic($this->hr, 'GET', "/overtime-records?filter[employment_id]={$this->emp}&filter[status]=approved&filter[from]=2026-10-13")->json('data'));
    expect($tue->sum('minutes'))->toBe(60);
    expect(collect(asic($this->hr, 'GET', "/overtime-records?filter[employment_id]={$this->emp}&filter[from]=2026-10-13")->json('data'))->sum('minutes'))->toBe(30);

    // Lista, detalle, rechazo y validaciones.
    $list = asic($this->boss, 'GET', '/overtime-requests');
    $this->assertMatchesOpenApi($list, 'get', '/overtime-requests', 200);
    $show = asic($this->employee, 'GET', '/overtime-requests/'.$r2->json('data.id'));
    $this->assertMatchesOpenApi($show, 'get', '/overtime-requests/{id}', 200);
    $r3 = asic($this->employee, 'POST', '/overtime-requests', ['date' => '2026-10-15', 'minutes' => 45, 'reason' => 'Soporte']);
    $no = asic($this->boss, 'POST', '/overtime-requests/'.$r3->json('data.id').'/reject', ['reason' => 'No es necesario']);
    $this->assertMatchesOpenApi($no, 'post', '/overtime-requests/{id}/reject', 200);
    $bad = asic($this->employee, 'POST', '/overtime-requests', ['date' => '2026-10-15', 'minutes' => 0, 'reason' => 'x']);
    $this->assertMatchesOpenApi($bad, 'post', '/overtime-requests', 422);
    asic(F::user(ASIC_OTHER, 'admin_empresa'), 'GET', '/overtime-requests/'.$r2->json('data.id'))->assertNotFound();
});

test('ASI-8 · RN-ASI-13 · cerrar la asistencia del periodo bloquea correcciones; reabrir exige motivo y planilla abierta; la planilla toma lo calculado', function (): void {
    TenancyScope::runAs(ASIC_TENANT, function (): void {
        foreach (['faltas' => 'deduction', 'tardanzas' => 'deduction', 'trabajo_nocturno' => 'earning', 'he_tramo1' => 'earning', 'he_tramo2' => 'earning'] as $code => $kind) {
            PayrollFixtures::concept(['code' => $code, 'kind' => $kind]);
        }
    });
    $group = asic($this->admin, 'POST', '/payroll-groups', ['code' => 'MENS', 'name' => 'Mensual', 'legal_entity_id' => $this->org['entity'], 'payment_day' => 28, 'cutoff_day' => 25])->assertCreated();
    $oct = (string) asic($this->admin, 'POST', '/payroll-periods', ['payroll_group_id' => $group->json('data.id'), 'period_year' => 2026, 'period_number' => 10])->assertCreated()->json('data.id');
    TenancyScope::runAs(ASIC_TENANT, fn () => DB::table('payroll_periods')->where('id', $oct)->update(['attendance_from' => '2026-10-05', 'attendance_to' => '2026-10-11']));

    $close = asic($this->hr, 'POST', "/attendance-periods/{$oct}/close");
    $this->assertMatchesOpenApi($close, 'post', '/attendance-periods/{period}/close', 200);
    expect($close->json('data'))->toMatchArray(['status' => 'closed', 'from' => '2026-10-05', 'to' => '2026-10-11', 'employments' => 2])
        ->and($close->json('data.absences'))->toBeGreaterThanOrEqual(1);
    $twice = asic($this->hr, 'POST', "/attendance-periods/{$oct}/close");
    $this->assertMatchesOpenApi($twice, 'post', '/attendance-periods/{period}/close', 409);
    $summary = asic($this->boss, 'GET', "/attendance-periods/{$oct}");
    $this->assertMatchesOpenApi($summary, 'get', '/attendance-periods/{period}', 200);

    // Cerrado: no se admiten regularizaciones ni justificaciones.
    $blocked = asic($this->employee, 'POST', '/attendance-corrections', ['kind' => 'missing_punch', 'proposed_kind' => 'out', 'proposed_punched_at' => '2026-10-08T22:00:00Z', 'reason' => 'Tarde']);
    $this->assertMatchesOpenApi($blocked, 'post', '/attendance-corrections', 409);
    expect($blocked->json('error.code'))->toBe('attendance_period_closed');
    $tuesday = asicDays($this->hr)['2026-10-06'];
    expect($tuesday['is_locked'])->toBeTrue();
    asic($this->hr, 'POST', '/attendance-days/'.$tuesday['id'].'/justify', ['justification' => 'Tarde'])->assertStatus(409);

    // La planilla toma del cálculo la falta, la tardanza y las horas nocturnas.
    asic($this->admin, 'POST', "/payroll-periods/{$oct}/consume-time")->assertOk();
    $incidents = TenancyScope::runAs(ASIC_TENANT, fn () => DB::table('payroll_incidents as i')->join('payroll_concepts as c', 'c.id', '=', 'i.payroll_concept_id')
        ->where('i.payroll_period_id', $oct)->where('i.employment_id', $this->emp)->whereNull('i.deleted_at')->pluck('i.quantity', 'c.code')->map(fn ($q) => (float) $q)->all());
    expect($incidents)->toMatchArray(['faltas' => 1.0, 'tardanzas' => 20.0, 'trabajo_nocturno' => 1.5]);

    // Reabrir: sin permiso 403, sin motivo 422, con motivo vuelve a admitir correcciones.
    asic($this->boss, 'POST', "/attendance-periods/{$oct}/reopen", ['reason' => 'Revisión'])->assertForbidden();
    $noReason = asic($this->hr, 'POST', "/attendance-periods/{$oct}/reopen");
    $this->assertMatchesOpenApi($noReason, 'post', '/attendance-periods/{period}/reopen', 422);
    $reopen = asic($this->hr, 'POST', "/attendance-periods/{$oct}/reopen", ['reason' => 'Faltó una regularización']);
    $this->assertMatchesOpenApi($reopen, 'post', '/attendance-periods/{period}/reopen', 200);
    expect($reopen->json('data.status'))->toBe('reopened');
    asic($this->hr, 'POST', '/attendance-days/'.$tuesday['id'].'/justify', ['justification' => 'Trámite autorizado'])->assertOk();

    // Con la planilla ya cerrada, la asistencia no se reabre y lo que cambie llega como diferencia al siguiente periodo.
    asic($this->hr, 'POST', "/attendance-periods/{$oct}/close")->assertOk();
    TenancyScope::runAs(ASIC_TENANT, fn () => DB::table('payroll_periods')->where('id', $oct)->update(['status' => 'closed']));
    $late = asic($this->hr, 'POST', "/attendance-periods/{$oct}/reopen", ['reason' => 'Tarde']);
    $this->assertMatchesOpenApi($late, 'post', '/attendance-periods/{period}/reopen', 409);
    expect($late->json('error.code'))->toBe('payroll_period_closed');
    $nov = (string) asic($this->admin, 'POST', '/payroll-periods', ['payroll_group_id' => $group->json('data.id'), 'period_year' => 2026, 'period_number' => 11])->assertCreated()->json('data.id');
    asic($this->admin, 'POST', "/payroll-periods/{$nov}/consume-time")->assertOk();
    $retro = TenancyScope::runAs(ASIC_TENANT, fn () => DB::table('payroll_incidents')->where('payroll_period_id', $nov)->where('employment_id', $this->emp)
        ->where('source', 'retroactive')->where('source_type', 'attendance:absence')->first());
    expect($retro)->not->toBeNull()->and((float) $retro->quantity)->toBe(-1.0)->and($retro->retro_period_id)->toBe($oct);
    // El periodo cerrado no cambió.
    expect(TenancyScope::runAs(ASIC_TENANT, fn () => (float) DB::table('payroll_incidents')->where('payroll_period_id', $oct)->where('employment_id', $this->emp)->where('source_type', 'attendance:absence')->value('quantity')))->toBe(1.0);
});

test('ASI-10 · tablero del día por sede y registro legal con documento, horas y correcciones con su motivo, dentro del plazo de conservación', function (): void {
    // Hoy lunes 12: el colaborador ya entró tarde; su jefa todavía no marca.
    asicPunch($this->employee, '2026-10-12 08:25', 'in');
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    $board = asic($this->hr, 'GET', '/attendance-dashboard?site_id='.$this->org['site']);
    $this->assertMatchesOpenApi($board, 'get', '/attendance-dashboard', 200);
    expect($board->json('data.date'))->toBe('2026-10-12')
        ->and($board->json('data.totals'))->toMatchArray(['expected' => 2, 'present' => 1, 'late' => 1, 'not_arrived' => 1])
        ->and($board->json('data.sites.0.site_name'))->toBe('Sede Lima');
    expect(collect(asic($this->employee, 'GET', '/attendance-dashboard')->json('data.people'))->pluck('employment_id')->all())->toBe([$this->emp]);

    // Una corrección con motivo aparece en la bitácora del registro.
    $in = TenancyScope::runAs(ASIC_TENANT, fn () => (string) DB::table('attendance_punches')->where('employment_id', $this->emp)
        ->where('punched_at', CarbonImmutable::parse('2026-10-05 08:20', 'America/Lima')->utc())->value('id'));
    asic($this->hr, 'POST', "/time-punches/{$in}/correct", ['punched_at' => '2026-10-05T13:02:00Z', 'reason' => 'Reloj desfasado'])->assertCreated();

    $reg = asic($this->hr, 'GET', '/attendance-legal-register?from=2026-10-05&to=2026-10-09&employment_id='.$this->emp);
    $this->assertMatchesOpenApi($reg, 'get', '/attendance-legal-register', 200);
    $rows = collect($reg->json('data'))->keyBy('date');
    expect($rows)->toHaveCount(5)
        ->and($rows['2026-10-05'])->toMatchArray(['legal_name' => 'Asistencia Demo S.A.C.', 'tax_id' => $this->org['ruc'], 'document_type' => 'dni',
            'document_number' => '45678912', 'time_in' => '08:02', 'time_out' => '20:30', 'overtime_minutes' => 208])
        ->and($rows['2026-10-05']['corrections'][0])->toMatchArray(['original' => '08:20', 'corrected' => '08:02', 'reason' => 'Reloj desfasado'])
        ->and($reg->json('meta.retention_years'))->toBe(5);

    // Fuera del plazo de conservación o tramo demasiado largo → 422; sin permiso → 403.
    $old = asic($this->hr, 'GET', '/attendance-legal-register?from=2020-01-01&to=2020-01-15');
    $this->assertMatchesOpenApi($old, 'get', '/attendance-legal-register', 422);
    asic($this->hr, 'GET', '/attendance-legal-register?from=2026-08-01&to=2026-10-01')->assertStatus(422);
    $denied = asic($this->employee, 'GET', '/attendance-legal-register?from=2026-10-05&to=2026-10-09');
    $this->assertMatchesOpenApi($denied, 'get', '/attendance-legal-register', 403);

    // Exportable con el servicio común (UI-11).
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    $export = asic($this->admin, 'POST', '/exports', ['resource' => 'attendance_legal_register', 'format' => 'csv', 'filters' => ['from' => '2026-10-05', 'to' => '2026-10-09']]);
    $export->assertCreated();
    $csv = (string) asic($this->admin, 'GET', '/exports/'.$export->json('data.id').'/download')->assertOk()->getContent();
    expect($csv)->toContain('45678912')->toContain('Reloj desfasado')->toContain('RUC');
});
