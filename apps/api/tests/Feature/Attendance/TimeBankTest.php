<?php

/**
 * BHO-3 · Bolsa de horas con saldos · BHO-4 · Compensación con descanso · BHO-5 · Vencimiento de saldos y reporte.
 *
 * Horario de oficina de lunes a viernes, 08:00–17:00 con una hora de refrigerio (480 minutos); la política permite
 * elegir el destino del sobretiempo y vence los abonos a los 30 días. Semana del lunes 5 de octubre de 2026 en Lima.
 */

use App\Modules\Attendance\Infrastructure\Subscribers\TimeBankCompensatoryAbsences;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\AttendanceRecords;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const TBK_TENANT = 'aaaaaaaa-7b0c-4000-8000-00000000000a';
const TBK_OTHER = 'bbbbbbbb-7b0c-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    TenancyScope::clear();
    F::tenant(TBK_TENANT, 'tbk-org');
    F::tenant(TBK_OTHER, 'tbk-otra');
    app(LegalParameters::class)->sync('PE');
    DB::table('legal_parameters')->where('code', 'sobretiempo_tramo1_horas')->whereNull('labor_regime_code')->update(['value_numeric' => '2', 'valid_from' => '2020-01-01']);
    $this->org = F::organization(TBK_TENANT);
    $this->admin = F::user(TBK_TENANT, 'admin_empresa');
    $this->hr = F::user(TBK_TENANT, 'rrhh');
    $this->boss = F::user(TBK_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(TBK_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];

    $this->travelTo(CarbonImmutable::parse('2026-10-01 15:00:00'));
    $schedule = tbk($this->admin, 'POST', '/work-schedules', ['code' => 'OFI', 'name' => 'Oficina', 'kind' => 'fixed', 'break_minutes' => 60,
        'days' => array_map(fn (int $d) => ['day_index' => $d, 'start_time' => '08:00', 'end_time' => '17:00'], [1, 2, 3, 4, 5])])->assertCreated();
    tbk($this->admin, 'POST', "/employments/{$this->emp}/work-schedules", ['work_schedule_id' => $schedule->json('data.id'), 'effective_from' => '2026-01-01'])->assertCreated();
    tbk($this->admin, 'POST', '/time-policies', ['name' => 'General', 'tolerance_minutes' => 10, 'min_overtime_minutes' => 30,
        'overtime_compensation' => 'choice', 'time_bank_expiry_days' => 30, 'effective_from' => '2026-01-01'])->assertCreated();

    // Lunes 5: dos horas de más. Martes 6: tres horas de más.
    foreach ([['2026-10-05 08:00', 'in'], ['2026-10-05 12:00', 'break_start'], ['2026-10-05 13:00', 'break_end'], ['2026-10-05 19:00', 'out'],
        ['2026-10-06 08:00', 'in'], ['2026-10-06 12:00', 'break_start'], ['2026-10-06 13:00', 'break_end'], ['2026-10-06 20:00', 'out']] as [$at, $kind]) {
        $this->travelTo(CarbonImmutable::parse($at, 'America/Lima')->utc());
        tbk($this->employee, 'POST', '/time-punches', ['kind' => $kind])->assertCreated();
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    tbk($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-06'])->assertOk();
    // El lunes se compensa con descanso; el martes se paga.
    tbk($this->boss, 'POST', '/overtime-records/approve', ['employment_id' => $this->emp, 'date' => '2026-10-05', 'compensation' => 'time_bank', 'reason' => 'Inventario'])->assertCreated();
    tbk($this->boss, 'POST', '/overtime-records/approve', ['employment_id' => $this->emp, 'date' => '2026-10-06', 'compensation' => 'pay', 'reason' => 'Cierre'])->assertCreated();
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function tbk($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('BHO-3 · lo aprobado para compensar se acredita en la bolsa y no se paga; el saldo se explica por sus movimientos', function (): void {
    $list = tbk($this->hr, 'GET', "/time-bank-movements?filter[employment_id]={$this->emp}");
    $this->assertMatchesOpenApi($list, 'get', '/time-bank-movements', 200);
    expect(collect($list->json('data'))->map(fn ($m) => $m['kind'].':'.$m['work_date'].':'.$m['tier'].':'.$m['minutes'].':'.$m['expires_on'])->all())
        ->toBe(['credit:2026-10-05:tier1:120:2026-11-04']);
    expect($list->json('data.0'))->toMatchArray(['source_type' => 'overtime_record', 'reason' => 'RN-BHO-03']);

    // Recalcular el día no duplica el abono (idempotente).
    tbk($this->hr, 'POST', '/attendance-days/recalculate', ['from' => '2026-10-05', 'to' => '2026-10-06'])->assertOk();
    expect(tbk($this->hr, 'GET', "/time-bank-movements?filter[employment_id]={$this->emp}")->json('data'))->toHaveCount(1);

    // Ninguna hora pagada y acumulada a la vez: a planilla va solo el martes (180 = 120 + 60), el lunes queda en la bolsa.
    TenancyScope::runAs(TBK_TENANT, function (): void {
        $items = collect(app(AttendanceRecords::class)->payrollItems($this->emp, '2026-10-01', '2026-10-31'))->keyBy('source_type');
        expect($items['overtime:he_tramo1']['quantity'])->toBe('2.0000')
            ->and($items['overtime:he_tramo2']['quantity'])->toBe('1.0000')
            ->and($items->keys()->filter(fn ($k) => str_starts_with((string) $k, 'time_bank:'))->all())->toBe([]);
    });

    // Ajuste manual con motivo; el saldo es la suma del libro.
    $adj = tbk($this->hr, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => -30, 'reason' => 'Corrección acordada']);
    $this->assertMatchesOpenApi($adj, 'post', '/time-bank-movements', 201);
    expect($adj->json('data'))->toMatchArray(['kind' => 'adjustment', 'minutes' => -30, 'created_by_user_id' => $this->hr->id]);
    $bal = tbk($this->boss, 'GET', "/time-bank-balances?filter[employment_id]={$this->emp}");
    $this->assertMatchesOpenApi($bal, 'get', '/time-bank-balances', 200);
    expect($bal->json('data.0'))->toMatchArray(['balance_minutes' => 90, 'available_minutes' => 90, 'expiring_minutes' => 90, 'next_expiry' => '2026-11-04']);
    expect($bal->json('data.0.lots.0'))->toMatchArray(['tier' => 'tier1', 'minutes' => 120, 'remaining' => 90]);
    $mine = tbk($this->employee, 'GET', '/me/time-bank');
    $this->assertMatchesOpenApi($mine, 'get', '/me/time-bank', 200);
    expect($mine->json('data.balance_minutes'))->toBe(90)->and($mine->json('data.movements'))->toHaveCount(2);

    // El ajuste no deja el saldo bajo cero, exige minutos distintos de cero y motivo; el auditor queda registrado.
    $neg = tbk($this->hr, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => -500, 'reason' => 'Demasiado']);
    $this->assertMatchesOpenApi($neg, 'post', '/time-bank-movements', 422);
    expect($neg->json('error.code'))->toBe('insufficient_time_bank');
    tbk($this->hr, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => 0, 'reason' => 'Nada'])->assertStatus(422);
    tbk($this->hr, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => 10])->assertStatus(422);
    expect(DB::table('audit_events')->where('action', 'time_bank.adjusted')->where('entity_id', $adj->json('data.id'))->exists())->toBeTrue();

    // Permisos, alcance y módulo: el colaborador ve lo suyo pero no ajusta; otra organización no ve nada.
    tbk($this->employee, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => 30, 'reason' => 'Mío'])->assertForbidden();
    expect(tbk($this->employee, 'GET', '/time-bank-movements')->json('data'))->toHaveCount(2);
    $other = F::user(TBK_OTHER, 'admin_empresa');
    expect(tbk($other, 'GET', '/time-bank-movements')->json('data'))->toBe([]);
    tbk($other, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => 30, 'reason' => 'Ajena'])->assertNotFound();
    IdentityFixtures::disableModule(TBK_TENANT, 'attendance');
    $off = tbk($this->hr, 'GET', '/time-bank-movements');
    $this->assertMatchesOpenApi($off, 'get', '/time-bank-movements', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('BHO-4 · el descanso compensatorio no supera el saldo, se descuenta al aprobarse, justifica el día y vuelve si se cancela', function (): void {
    $type = tbk($this->admin, 'POST', '/absence-types', ['code' => 'compensa', 'name' => 'Descanso compensatorio', 'category' => 'compensatory',
        'effective_from' => '2025-01-01', 'rules' => ['unit' => 'hours', 'requires_document' => false, 'requestable_by' => 'employee']])->assertCreated()->json('data.id');
    $day = tbk($this->admin, 'POST', '/absence-types', ['code' => 'compensa_dia', 'name' => 'Día compensatorio', 'category' => 'compensatory',
        'effective_from' => '2025-01-01', 'rules' => ['unit' => 'days', 'day_count' => 'working', 'requires_document' => false, 'requestable_by' => 'employee']])->assertCreated()->json('data.id');
    $flow = tbk($this->admin, 'POST', '/approval-flows', ['name' => 'Ausencias', 'subject_type' => 'absence_request',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'manager']]]]]])->assertCreated();
    tbk($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();

    // Un día completo pide 480 minutos y la bolsa tiene 120: no se puede.
    $sim = tbk($this->employee, 'POST', '/absences/simulate', ['employment_id' => $this->emp, 'absence_type_id' => $day, 'starts_on' => '2026-10-14']);
    expect(collect($sim->json('data.issues'))->pluck('code')->all())->toContain('insufficient_time_bank');
    $full = tbk($this->employee, 'POST', '/absences', ['employment_id' => $this->emp, 'absence_type_id' => $day, 'starts_on' => '2026-10-14', 'ends_on' => '2026-10-14']);
    $submitFull = tbk($this->employee, 'POST', '/absences/'.$full->json('data.id').'/submit');
    $submitFull->assertStatus(422);
    expect($submitFull->json('error.code'))->toBe('insufficient_time_bank');

    // Hora y media del miércoles 14 sí; mientras se tramita reserva el saldo para otra compensación.
    $req = tbk($this->employee, 'POST', '/absences', ['employment_id' => $this->emp, 'absence_type_id' => $type, 'starts_on' => '2026-10-14', 'start_time' => '15:30', 'end_time' => '17:00'])->assertCreated();
    tbk($this->employee, 'POST', '/absences/'.$req->json('data.id').'/submit')->assertOk();
    expect(tbk($this->employee, 'GET', '/me/time-bank')->json('data'))->toMatchArray(['balance_minutes' => 120, 'available_minutes' => 30]);
    $more = tbk($this->employee, 'POST', '/absences', ['employment_id' => $this->emp, 'absence_type_id' => $type, 'starts_on' => '2026-10-15', 'start_time' => '16:00', 'end_time' => '17:00']);
    tbk($this->employee, 'POST', '/absences/'.$more->json('data.id').'/submit')->assertStatus(422);

    // RRHH registra la aprobada: el evento descuenta 90 minutos una sola vez aunque llegue dos veces.
    tbk($this->hr, 'POST', '/absences/'.$req->json('data.id').'/cancel', ['reason' => 'Se pide otra vez'])->assertOk();
    $reg = tbk($this->hr, 'POST', '/absences', ['employment_id' => $this->emp, 'absence_type_id' => $type, 'starts_on' => '2026-10-14', 'start_time' => '15:30', 'end_time' => '17:00'])->assertCreated();
    tbk($this->hr, 'POST', '/absences/'.$reg->json('data.id').'/register')->assertOk();
    $approved = OutboxEvent::query()->where('event_type', 'absence.approved.v1')->where('aggregate_id', $reg->json('data.id'))->firstOrFail();
    app(TimeBankCompensatoryAbsences::class)->handle($approved);
    app(TimeBankCompensatoryAbsences::class)->handle($approved);
    $moves = collect(tbk($this->hr, 'GET', "/time-bank-movements?filter[employment_id]={$this->emp}&filter[kind]=debit")->json('data'));
    expect($moves->pluck('minutes')->all())->toBe([-90])->and($moves->first())->toMatchArray(['source_type' => 'absence_request', 'source_id' => $reg->json('data.id')]);
    expect(tbk($this->employee, 'GET', '/me/time-bank')->json('data'))->toMatchArray(['balance_minutes' => 30, 'available_minutes' => 30]);

    // Cancelada, el descanso vuelve a la bolsa (también una sola vez).
    tbk($this->hr, 'POST', '/absences/'.$reg->json('data.id').'/cancel', ['reason' => 'Ya no se toma'])->assertOk();
    $cancelled = OutboxEvent::query()->where('event_type', 'absence.cancelled.v1')->where('aggregate_id', $reg->json('data.id'))->firstOrFail();
    app(TimeBankCompensatoryAbsences::class)->handle($cancelled);
    app(TimeBankCompensatoryAbsences::class)->handle($cancelled);
    expect(tbk($this->employee, 'GET', '/me/time-bank')->json('data.balance_minutes'))->toBe(120);
});

test('BHO-5 · lo vencido se envía a planilla con su tramo y el reporte compara pagado, compensado y pendiente por unidad', function (): void {
    // Antes del vencimiento no pasa nada; al día siguiente del 4 de noviembre se paga el saldo del lote.
    tbk($this->hr, 'POST', '/time-bank-movements', ['employment_id' => $this->emp, 'minutes' => -20, 'reason' => 'Uso parcial'])->assertCreated();
    Artisan::call('time-bank:expire', ['--date' => '2026-11-04']);
    expect(tbk($this->hr, 'GET', "/time-bank-movements?filter[employment_id]={$this->emp}&filter[kind]=payout")->json('data'))->toBe([]);
    Artisan::call('time-bank:expire', ['--date' => '2026-11-05']);
    Artisan::call('time-bank:expire', ['--date' => '2026-11-06']);
    $payouts = collect(tbk($this->hr, 'GET', "/time-bank-movements?filter[employment_id]={$this->emp}&filter[kind]=payout")->json('data'));
    expect($payouts->map(fn ($p) => $p['date'].':'.$p['tier'].':'.$p['minutes'])->all())->toBe(['2026-11-05:tier1:-100']);
    expect(tbk($this->hr, 'GET', "/time-bank-balances?filter[employment_id]={$this->emp}")->json('data.0.balance_minutes'))->toBe(0);
    TenancyScope::runAs(TBK_TENANT, function (): void {
        $items = collect(app(AttendanceRecords::class)->payrollItems($this->emp, '2026-11-01', '2026-11-30'))->keyBy('source_type');
        expect($items['time_bank:he_tramo1'])->toMatchArray(['concept_code' => 'he_tramo1', 'quantity' => '1.6667', 'explanation' => 'RN-BHO-04']);
    });

    // Reporte por unidad del mes de octubre.
    $report = tbk($this->hr, 'GET', '/overtime-report?from=2026-10-01&to=2026-10-31&group_by=org_unit');
    $this->assertMatchesOpenApi($report, 'get', '/overtime-report', 200);
    expect($report->json('data.0'))->toMatchArray(['people' => 1, 'paid_minutes' => 180, 'banked_minutes' => 120, 'pending_minutes' => 0, 'bank_balance_minutes' => 100]);
    tbk($this->hr, 'GET', '/overtime-report?from=2026-10-01&to=2026-10-31&group_by=nada')->assertStatus(422);
    tbk($this->hr, 'GET', '/overtime-report?from=2026-10-01')->assertStatus(422);
    expect(tbk(F::user(TBK_OTHER, 'admin_empresa'), 'GET', '/overtime-report?from=2026-10-01&to=2026-10-31')->json('data'))->toBe([]);

    // Se exporta con el servicio común.
    Storage::fake('s3');
    $export = tbk($this->hr, 'POST', '/exports', ['resource' => 'overtime_report', 'format' => 'csv', 'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'group_by' => 'legal_entity']]);
    $export->assertCreated();
    $csv = (string) tbk($this->hr, 'GET', '/exports/'.$export->json('data.id').'/download')->assertOk()->getContent();
    expect($csv)->toContain('3:00')->toContain('2:00');
});
