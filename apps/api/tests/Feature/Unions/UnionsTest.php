<?php

/**
 * SIN-1 a SIN-4 · Sindicatos y afiliación sensible, cuota sindical en planilla, licencias sindicales y convenios.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Juan (afiliado) y Marta (no afiliada) trabajan en la sede Lima.
 */

use App\Modules\Payroll\Application\UnionIncidents;
use App\Modules\Unions\Application\CollectiveAgreements;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const SIN_TENANT = 'aaaaaaaa-5a1d-4000-8000-00000000000a';
const SIN_OTHER = 'bbbbbbbb-5a1d-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(SIN_TENANT, 'sin-org');
    F::tenant(SIN_OTHER, 'sin-otra');
    $this->org = F::organization(SIN_TENANT);
    $this->hr = F::user(SIN_TENANT, 'rrhh');
    $this->auditor = F::user(SIN_TENANT, 'auditor');
    $this->employee = F::user(SIN_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(SIN_OTHER, 'admin_empresa');
    $this->entity = $this->org['entity'];
    $this->juan = $this->org['employment'];
    $this->marta = $this->org['bossEmployment'];
    TenancyScope::runAs(SIN_TENANT, function (): void {
        $cat = DB::table('document_categories')->value('id') ?? DB::table('document_categories')->insertGetId(['tenant_id' => SIN_TENANT, 'code' => 'sin', 'name' => 'Sindical']);
        $this->authDoc = (string) DB::table('documents')->insertGetId(['tenant_id' => SIN_TENANT, 'document_category_id' => $cat, 'title' => 'Autorización de descuento', 'status' => 'active']);
        $this->concept = (string) (DB::table('payroll_concepts')->where('code', 'cuota_sindical')->value('id')
            ?? DB::table('payroll_concepts')->insertGetId(['tenant_id' => SIN_TENANT, 'code' => 'cuota_sindical', 'name' => 'Cuota sindical', 'kind' => 'deduction']));
        $this->bonus = (string) DB::table('payroll_concepts')->insertGetId(['tenant_id' => SIN_TENANT, 'code' => 'bono_convenio', 'name' => 'Bono por convenio', 'kind' => 'earning']);
        $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => SIN_TENANT, 'code' => 'M1', 'name' => 'Mensual', 'legal_entity_id' => $this->entity, 'currency' => 'PEN']);
        $this->period = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => SIN_TENANT, 'payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => 12,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'kind' => 'regular', 'status' => 'open']);
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function sinCall($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function sinUnion(object $t, array $extra = []): string
{
    $r = sinCall($t->hr, 'POST', '/unions', ['legal_entity_id' => $t->entity, 'name' => 'Sindicato Único', 'registry_number' => 'RS-1', 'dues_calculation' => 'fixed', 'dues_amount' => '31.00', 'currency' => 'PEN'] + $extra);
    expect($r->status())->toBe(201, (string) $r->getContent());

    return (string) $r->json('data.id');
}

function sinDispatch(string $like): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(SIN_TENANT, fn () => OutboxEvent::query()->where('event_type', 'like', $like)->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

it('SIN-1 · registra el sindicato y la afiliación con vigencia; solo la ve quien tiene el permiso y cada lectura queda registrada', function (): void {
    $bad = sinCall($this->hr, 'POST', '/unions', ['legal_entity_id' => $this->entity, 'name' => 'S', 'dues_calculation' => 'percentage', 'dues_percentage' => '150']);
    $bad->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/unions', 422);
    $union = sinUnion($this);
    $this->assertMatchesOpenApi(sinCall($this->hr, 'GET', '/unions/'.$union), 'get', '/unions/{id}', 200);

    // La autorización de descuento exige el documento firmado.
    sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-06-01', 'dues_authorized' => true])->assertStatus(422);
    $m = sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-06-01', 'dues_authorized' => true, 'authorization_document_id' => $this->authDoc]);
    $m->assertCreated();
    $this->assertMatchesOpenApi($m, 'post', '/union-memberships', 201);
    expect($m->json('data.state'))->toBe('current');
    $dup = sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-09-01']);
    $dup->assertStatus(409);

    $list = sinCall($this->hr, 'GET', '/union-memberships?union_id='.$union);
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/union-memberships', 200);
    expect($list->json('data'))->toHaveCount(1);
    TenancyScope::runAs(SIN_TENANT, function (): void {
        $log = DB::table('data_access_logs')->where('user_id', $this->hr->id)->where('data_category', 'union')->where('entity_type', 'UnionMembership')->first();
        expect($log)->not->toBeNull()->and($log->subject_person_id)->toBe($this->org['person']);
        // El evento no lleva el sindicato (RN-SIN-03).
        $ev = json_decode((string) DB::table('outbox_events')->where('event_type', DomainEventTypes::UNION_MEMBERSHIP_STARTED)->value('payload'), true);
        expect($ev)->not->toHaveKey('union_id');
    });

    // El auditor ve los sindicatos pero no quién está afiliado.
    $forbidden = sinCall($this->auditor, 'GET', '/union-memberships');
    $forbidden->assertForbidden();
    $this->assertMatchesOpenApi($forbidden, 'get', '/union-memberships', 403);
    sinCall($this->auditor, 'GET', '/unions/'.$union)->assertOk();
    sinCall($this->employee, 'GET', '/unions')->assertForbidden();

    // Cambiar la autorización desde una fecha cierra la fila y abre otra; desafiliar cierra con motivo.
    $id = (string) $m->json('data.id');
    $changed = sinCall($this->hr, 'PATCH', '/union-memberships/'.$id, ['dues_authorized' => false, 'effective_on' => '2026-11-01']);
    $changed->assertOk();
    $this->assertMatchesOpenApi($changed, 'patch', '/union-memberships/{id}', 200);
    $newId = (string) $changed->json('data.id');
    expect($newId)->not->toBe($id)->and($changed->json('data.valid_from'))->toBe('2026-11-01');
    TenancyScope::runAs(SIN_TENANT, fn () => expect((string) DB::table('union_memberships')->where('id', $id)->value('valid_to'))->toBe('2026-10-31'));
    sinCall($this->hr, 'PATCH', '/union-memberships/'.$newId, ['valid_to' => '2026-12-15'])->assertStatus(422);
    $ended = sinCall($this->hr, 'PATCH', '/union-memberships/'.$newId, ['valid_to' => '2026-12-15', 'end_reason' => 'Renuncia al sindicato']);
    expect($ended->json('data.valid_to'))->toBe('2026-12-15');
    sinCall($this->hr, 'PATCH', '/union-memberships/'.$newId, ['dues_authorized' => true, 'authorization_document_id' => $this->authDoc])->assertStatus(409);

    // Con afiliación vigente no se archiva; archivar dos veces es transición inválida.
    $arch = sinCall($this->hr, 'POST', '/unions/'.$union.'/archive');
    $arch->assertStatus(409);
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00'));
    sinCall($this->hr, 'POST', '/unions/'.$union.'/archive')->assertOk();
    $again = sinCall($this->hr, 'POST', '/unions/'.$union.'/archive');
    $again->assertStatus(409);
    $this->assertMatchesOpenApi($again, 'post', '/unions/{id}/archive', 409);
});

it('SIN-2 · descuenta la cuota solo con autorización, proporcional a la afiliación, y exporta la relación de aportes', function (): void {
    $union = sinUnion($this);
    sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-12-16', 'dues_authorized' => true, 'authorization_document_id' => $this->authDoc])->assertCreated();
    sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->marta, 'valid_from' => '2026-01-01'])->assertCreated();

    TenancyScope::runAs(SIN_TENANT, function (): void {
        $prep = app(UnionIncidents::class);
        expect($prep->prepare($this->juan, $this->period))->toBe(1)
            ->and($prep->prepare($this->juan, $this->period))->toBe(0)
            ->and($prep->prepare($this->marta, $this->period))->toBe(0);
        $inc = DB::table('payroll_incidents')->where('employment_id', $this->juan)->where('source', 'union')->first();
        // 16 de 31 días del periodo: 31.00 × 16 / 31.
        expect((string) $inc->amount)->toBe('16.00')->and($inc->payroll_concept_id)->toBe($this->concept)->and($inc->source_type)->toBe('union_membership');
    });

    $report = sinCall($this->hr, 'GET', '/unions/'.$union.'/dues-report?period=2026-12');
    $report->assertOk();
    $this->assertMatchesOpenApi($report, 'get', '/unions/{id}/dues-report', 200);
    expect($report->json('data.items'))->toHaveCount(1)->and($report->json('data.total'))->toBe(['amount' => '16.00', 'currency' => 'PEN']);
    sinCall($this->hr, 'GET', '/unions/'.$union.'/dues-report?period=12-2026')->assertStatus(422);
    sinCall($this->auditor, 'GET', '/unions/'.$union.'/dues-report?period=2026-12')->assertForbidden();

    $export = sinCall($this->hr, 'POST', '/exports', ['resource' => 'union_dues', 'format' => 'csv', 'filters' => ['union_id' => $union, 'period' => '2026-12']]);
    expect($export->status())->toBeIn([200, 201, 202]);
});

it('SIN-3 · controla el cupo de licencia por dirigente y año; el convenio lo mejora y el exceso avisa', function (): void {
    TenancyScope::clear();
    DB::statement('RESET ROLE');
    DB::table('legal_parameters')->where('country_code', 'PE')->where('code', 'sindical_licencia_dias_anio')->delete();
    DB::table('legal_parameters')->insert(['country_code' => 'PE', 'code' => 'sindical_licencia_dias_anio', 'name' => 'Licencia sindical (prueba)', 'value_numeric' => '30', 'unit' => 'days', 'valid_from' => '2000-01-01', 'verified' => true]);
    $union = sinUnion($this);
    sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-01-01', 'is_representative' => true, 'representative_role' => 'Secretario general'])->assertCreated();

    $bal = sinCall($this->hr, 'GET', '/unions/'.$union.'/leave-balances?year=2026');
    $bal->assertOk();
    $this->assertMatchesOpenApi($bal, 'get', '/unions/{id}/leave-balances', 200);
    expect($bal->json('data.0.granted_days'))->toBe('30.00');

    $agr = sinCall($this->hr, 'POST', '/collective-agreements', ['union_id' => $union, 'title' => 'Convenio 2026', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31',
        'clauses' => [['title' => 'Licencia sindical', 'kind' => 'leave', 'leave_days_per_year' => 35]]]);
    $agr->assertCreated();
    sinCall($this->hr, 'POST', '/collective-agreements/'.$agr->json('data.id').'/activate')->assertOk();
    expect(sinCall($this->hr, 'GET', '/unions/'.$union.'/leave-balances?year=2026')->json('data.0.granted_days'))->toBe('35.00');

    TenancyScope::runAs(SIN_TENANT, function (): void {
        $type = (string) DB::table('absence_types')->insertGetId(['tenant_id' => SIN_TENANT, 'code' => 'LIC-SIN', 'name' => 'Licencia sindical', 'category' => 'union']);
        $abs = (string) DB::table('absence_requests')->insertGetId(['tenant_id' => SIN_TENANT, 'employment_id' => $this->juan, 'absence_type_id' => $type, 'starts_at' => '2026-03-01 00:00:00',
            'ends_at' => '2026-04-06 23:59:59', 'starts_on' => '2026-03-01', 'ends_on' => '2026-04-06', 'days' => '37', 'status' => 'approved']);
        app(OutboxService::class)->record(DomainEventTypes::ABSENCE_APPROVED, 'absence_request', $abs, ['absence_request_id' => $abs, 'employment_id' => $this->juan,
            'absence_type_id' => $type, 'starts_on' => '2026-03-01', 'ends_on' => '2026-04-06', 'affects_attendance' => true, 'status' => 'approved']);
    });
    sinDispatch('absence.%');
    sinDispatch('absence.%');
    $after = sinCall($this->hr, 'GET', '/unions/'.$union.'/leave-balances?year=2026');
    expect($after->json('data.0.used_days'))->toBe('37.00')->and($after->json('data.0.exceeded'))->toBeTrue();
    TenancyScope::runAs(SIN_TENANT, fn () => expect(DB::table('notifications')->where('category', 'unions.leave_exceeded')->where('recipient_user_id', $this->hr->id)->count())->toBe(1));
    sinCall($this->auditor, 'GET', '/unions/'.$union.'/leave-balances')->assertForbidden();
});

it('SIN-4 · la cláusula económica se paga solo al ámbito y en su vigencia; el vencimiento avisa y la continuidad se decide', function (): void {
    $union = sinUnion($this);
    sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-01-01'])->assertCreated();

    sinCall($this->hr, 'POST', '/collective-agreements', ['union_id' => $union, 'title' => 'C', 'valid_from' => '2026-01-01',
        'clauses' => [['title' => 'Bono', 'kind' => 'economic', 'payroll_concept_id' => $this->bonus]]])->assertStatus(422);
    $agr = sinCall($this->hr, 'POST', '/collective-agreements', ['union_id' => $union, 'title' => 'Convenio 2026', 'valid_from' => '2026-01-01', 'valid_to' => '2027-01-31', 'coverage' => 'members_only',
        'clauses' => [['title' => 'Bono por cierre de pliego', 'kind' => 'economic', 'payroll_concept_id' => $this->bonus, 'amount' => ['amount' => '500', 'currency' => 'PEN']]]]);
    $agr->assertCreated();
    $this->assertMatchesOpenApi($agr, 'post', '/collective-agreements', 201);
    $id = (string) $agr->json('data.id');

    // En negociación todavía no se paga.
    TenancyScope::runAs(SIN_TENANT, fn () => expect(app(UnionIncidents::class)->prepare($this->juan, $this->period))->toBe(0));
    $act = sinCall($this->hr, 'POST', '/collective-agreements/'.$id.'/activate');
    $act->assertOk();
    $this->assertMatchesOpenApi($act, 'post', '/collective-agreements/{id}/activate', 200);
    $twice = sinCall($this->hr, 'POST', '/collective-agreements/'.$id.'/activate');
    $twice->assertStatus(409);
    $this->assertMatchesOpenApi($twice, 'post', '/collective-agreements/{id}/activate', 409);

    TenancyScope::runAs(SIN_TENANT, function (): void {
        $prep = app(UnionIncidents::class);
        expect($prep->prepare($this->juan, $this->period))->toBe(1)->and($prep->prepare($this->marta, $this->period))->toBe(0);
        expect((string) DB::table('payroll_incidents')->where('employment_id', $this->juan)->where('source_type', 'collective_agreement_clause')->value('amount'))->toBe('500.00');
    });

    // Aviso con la anticipación configurada (60 días por defecto): una sola vez.
    $sweep = TenancyScope::runAs(SIN_TENANT, fn () => app(CollectiveAgreements::class)->sweep('2026-12-11'));
    expect($sweep['notified'])->toBe(1);
    expect(TenancyScope::runAs(SIN_TENANT, fn () => app(CollectiveAgreements::class)->sweep('2026-12-12'))['notified'])->toBe(0);
    // Al vencer deja de aplicarse y RR.HH. registra la continuidad (RN-SIN-06).
    expect(TenancyScope::runAs(SIN_TENANT, fn () => app(CollectiveAgreements::class)->sweep('2027-02-01'))['expired'])->toBe(1);
    $decided = sinCall($this->hr, 'PATCH', '/collective-agreements/'.$id, ['continuity_decision' => 'new_agreement', 'continuity_note' => 'Se negocia el pliego 2027']);
    $decided->assertOk();
    $this->assertMatchesOpenApi($decided, 'patch', '/collective-agreements/{id}', 200);
    expect($decided->json('data.status'))->toBe('expired')->and($decided->json('data.continuity_decision'))->toBe('new_agreement');
    sinCall($this->hr, 'PATCH', '/collective-agreements/'.$id, ['title' => 'Otro'])->assertStatus(409);
});

it('SIN-1 · el cese cierra la afiliación; módulo apagado y aislamiento', function (): void {
    $union = sinUnion($this);
    $m = sinCall($this->hr, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-01-01']);
    TenancyScope::runAs(SIN_TENANT, function (): void {
        DB::table('employments')->where('id', $this->juan)->update(['termination_date' => '2026-12-31']);
        app(OutboxService::class)->record(DomainEventTypes::EMPLOYEE_TERMINATED, 'employment', $this->juan, ['employee_id' => $this->juan, 'employment_id' => $this->juan, 'termination_date' => '2026-12-31', 'reason' => 'renuncia']);
    });
    sinDispatch('employee.terminated%');
    expect(sinCall($this->hr, 'GET', '/union-memberships/'.$m->json('data.id'))->json('data.valid_to'))->toBe('2026-12-31');

    sinCall($this->outsider, 'GET', '/unions/'.$union)->assertNotFound();
    sinCall($this->outsider, 'GET', '/union-memberships/'.$m->json('data.id'))->assertNotFound();
    sinCall($this->outsider, 'POST', '/union-memberships', ['union_id' => $union, 'employment_id' => $this->juan, 'valid_from' => '2026-01-01'])->assertStatus(422);

    IdentityFixtures::disableModule(SIN_TENANT, 'compliance');
    $off = sinCall($this->hr, 'GET', '/unions');
    $off->assertForbidden();
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
