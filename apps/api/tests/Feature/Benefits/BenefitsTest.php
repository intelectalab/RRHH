<?php

/**
 * BNF-1 a BNF-5 · Catálogo, elegibilidad, inscripción con dependientes, Mis beneficios y efecto en planilla.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Marta (jefa) y Juan (Operario, su reporte) trabajan en Operaciones;
 * Juan tiene registrada a su hija Ana como derechohabiente.
 */

use App\Modules\Benefits\Application\Enrollments;
use App\Modules\Payroll\Application\BenefitIncidents;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Payroll\BenefitPayrollCharges;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const BNF_TENANT = 'aaaaaaaa-b4f1-4000-8000-00000000000a';
const BNF_OTHER = 'bbbbbbbb-b4f1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(BNF_TENANT, 'bnf-org');
    F::tenant(BNF_OTHER, 'bnf-otra');
    $this->org = F::organization(BNF_TENANT);
    $this->hr = F::user(BNF_TENANT, 'rrhh');
    $this->boss = F::user(BNF_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(BNF_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(BNF_OTHER, 'rrhh');
    $this->emp = $this->org['employment'];

    TenancyScope::runAs(BNF_TENANT, function (): void {
        $this->unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        $this->otherUnit = (string) DB::table('org_units')->insertGetId(['tenant_id' => BNF_TENANT, 'code' => 'ADM', 'name' => 'Administración']);
        $this->deduction = (string) DB::table('payroll_concepts')->insertGetId(['tenant_id' => BNF_TENANT, 'code' => 'DSCTO_BENEFICIO', 'name' => 'Descuento por beneficio',
            'kind' => 'deduction', 'calculation_method' => 'input', 'sort_order' => 900]);
        $this->earning = (string) DB::table('payroll_concepts')->insertGetId(['tenant_id' => BNF_TENANT, 'code' => 'APORTE_BENEFICIO', 'name' => 'Beneficio otorgado',
            'kind' => 'earning', 'calculation_method' => 'input', 'sort_order' => 901]);
        $this->daughter = (string) DB::table('dependents')->insertGetId(['tenant_id' => BNF_TENANT, 'person_id' => $this->org['person'], 'full_name' => 'Ana Prueba',
            'relationship' => 'child', 'registry_status' => 'registered']);
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function bnf($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Seguro EPS con copago de 50 y aporte de la empresa de 300 al mes, para Operaciones.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function bnfEps(object $t, array $extra = []): array
{
    $r = bnf($t->hr, 'POST', '/benefits', array_merge([
        'code' => 'EPS', 'name' => 'Seguro EPS', 'category' => 'health_plan', 'cost_employee' => ['amount' => '50.00', 'currency' => 'PEN'],
        'cost_employer' => ['amount' => '300.00', 'currency' => 'PEN'], 'payroll_concept_id' => $t->deduction, 'employer_payroll_concept_id' => $t->earning,
        'allows_dependents' => true, 'max_dependents' => 3, 'rules' => [['org_unit_id' => $t->unit]],
    ], $extra));
    expect($r->status())->toBe(201, (string) $r->getContent());

    return (array) $r->json('data');
}

it('BNF-1 crea, edita, archiva y restaura un beneficio con su costo sensible', function (): void {
    $b = bnfEps($this);
    expect($b['cost_employer'])->toBe(['amount' => '300.00', 'currency' => 'PEN'])
        ->and($b['rules'])->toHaveCount(1)
        ->and($b['allowed_actions'])->toContain('archive');

    $list = bnf($this->hr, 'GET', '/benefits');
    $this->assertMatchesOpenApi($list, 'get', '/benefits', 200);
    expect(collect($list->json('data'))->pluck('code')->all())->toContain('EPS');

    // Regla 6 · Sin el permiso de costo, el aporte de la empresa no viaja.
    $asBoss = bnf($this->boss, 'GET', '/benefits/'.$b['id']);
    $this->assertMatchesOpenApi($asBoss, 'get', '/benefits/{id}', 200);
    expect($asBoss->json('data'))->not->toHaveKey('cost_employer');

    $upd = bnf($this->hr, 'PATCH', '/benefits/'.$b['id'], ['name' => 'Seguro EPS familiar']);
    $this->assertMatchesOpenApi($upd, 'patch', '/benefits/{id}', 200);
    expect($upd->json('data.name'))->toBe('Seguro EPS familiar');

    $noReason = bnf($this->hr, 'POST', '/benefits/'.$b['id'].'/archive');
    $this->assertMatchesOpenApi($noReason, 'post', '/benefits/{id}/archive', 422);
    $archived = bnf($this->hr, 'POST', '/benefits/'.$b['id'].'/archive', ['reason' => 'Cambio de proveedor']);
    $this->assertMatchesOpenApi($archived, 'post', '/benefits/{id}/archive', 200);
    expect($archived->json('data.status'))->toBe('archived');
    $again = bnf($this->hr, 'POST', '/benefits/'.$b['id'].'/archive', ['reason' => 'Otra vez']);
    $this->assertMatchesOpenApi($again, 'post', '/benefits/{id}/archive', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    $restored = bnf($this->hr, 'POST', '/benefits/'.$b['id'].'/restore');
    $this->assertMatchesOpenApi($restored, 'post', '/benefits/{id}/restore', 200);
    expect($restored->json('data.status'))->toBe('active');

    TenancyScope::runAs(BNF_TENANT, fn () => expect(DB::table('audit_events')->where('entity_id', $b['id'])->count())->toBeGreaterThanOrEqual(3));
});

it('BNF-1 valida datos, permisos, módulo y aislamiento', function (): void {
    $invalid = bnf($this->hr, 'POST', '/benefits', ['code' => 'X', 'category' => 'health_plan']);
    $this->assertMatchesOpenApi($invalid, 'post', '/benefits', 422);
    $wrongConcept = bnf($this->hr, 'POST', '/benefits', ['code' => 'X', 'name' => 'X', 'category' => 'food', 'payroll_concept_id' => $this->earning]);
    expect($wrongConcept->status())->toBe(422);

    $forbidden = bnf($this->employee, 'POST', '/benefits', ['code' => 'X', 'name' => 'X', 'category' => 'food']);
    $this->assertMatchesOpenApi($forbidden, 'post', '/benefits', 403);

    $b = bnfEps($this);
    $foreign = bnf($this->outsider, 'GET', '/benefits/'.$b['id']);
    $this->assertMatchesOpenApi($foreign, 'get', '/benefits/{id}', 404);

    TenancyScope::runAs(BNF_TENANT, fn () => IdentityFixtures::disableModule(BNF_TENANT, 'benefits'));
    $off = bnf($this->hr, 'GET', '/benefits');
    expect($off->status())->toBe(403)->and($off->json('error.code'))->toBe('module_not_enabled');
});

it('BNF-2 evalúa la elegibilidad con los datos vigentes de la ficha', function (): void {
    $eps = bnfEps($this);
    $admin = bnf($this->hr, 'POST', '/benefits', ['code' => 'ADM', 'name' => 'Vale de administración', 'category' => 'food',
        'rules' => [['org_unit_id' => $this->otherUnit]]])->json('data');

    $r = bnf($this->hr, 'GET', '/employments/'.$this->emp.'/benefit-eligibility');
    $this->assertMatchesOpenApi($r, 'get', '/employments/{employment_id}/benefit-eligibility', 200);
    $byId = collect($r->json('data'))->keyBy('benefit_id');
    expect($byId[$eps['id']]['eligible'])->toBeTrue()
        ->and($byId[$admin['id']]['eligible'])->toBeFalse()
        ->and($byId[$admin['id']]['reason'])->toBe('rules_not_met');

    $notEligible = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $admin['id'], 'employment_id' => $this->emp]);
    $this->assertMatchesOpenApi($notEligible, 'post', '/benefit-enrollments', 422);
    expect($notEligible->json('error.code'))->toBe('not_eligible');

    $foreign = bnf($this->outsider, 'GET', '/employments/'.$this->emp.'/benefit-eligibility');
    expect($foreign->status())->toBe(404);
});

it('BNF-3 inscribe con dependientes registrados, aprueba y termina', function (): void {
    $eps = bnfEps($this, ['requires_approval' => true]);

    $stranger = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $eps['id'], 'employment_id' => $this->emp,
        'dependent_ids' => ['00000000-0000-4000-8000-000000000001'], 'accept_cost' => true]);
    expect($stranger->status())->toBe(422);

    $created = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $eps['id'], 'employment_id' => $this->emp,
        'dependent_ids' => [$this->daughter], 'accept_cost' => true]);
    $this->assertMatchesOpenApi($created, 'post', '/benefit-enrollments', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('requested')
        ->and($created->json('data.dependents.0.full_name'))->toBe('Ana Prueba');

    $dup = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $eps['id'], 'employment_id' => $this->emp, 'accept_cost' => true]);
    $this->assertMatchesOpenApi($dup, 'post', '/benefit-enrollments', 409);
    expect($dup->json('error.code'))->toBe('already_enrolled');

    $forbidden = bnf($this->employee, 'POST', '/benefit-enrollments/'.$id.'/approve');
    $this->assertMatchesOpenApi($forbidden, 'post', '/benefit-enrollments/{id}/approve', 403);

    $approved = bnf($this->hr, 'POST', '/benefit-enrollments/'.$id.'/approve');
    $this->assertMatchesOpenApi($approved, 'post', '/benefit-enrollments/{id}/approve', 200);
    expect($approved->json('data.status'))->toBe('active');
    $twice = bnf($this->hr, 'POST', '/benefit-enrollments/'.$id.'/approve');
    $this->assertMatchesOpenApi($twice, 'post', '/benefit-enrollments/{id}/approve', 409);

    $foreign = bnf($this->outsider, 'GET', '/benefit-enrollments/'.$id);
    $this->assertMatchesOpenApi($foreign, 'get', '/benefit-enrollments/{id}', 404);

    $ofEmployment = bnf($this->hr, 'GET', '/employments/'.$this->emp.'/benefits');
    $this->assertMatchesOpenApi($ofEmployment, 'get', '/employments/{employment_id}/benefits', 200);
    expect(collect($ofEmployment->json('data'))->pluck('id')->all())->toContain($id);

    $noReason = bnf($this->hr, 'POST', '/benefit-enrollments/'.$id.'/end');
    $this->assertMatchesOpenApi($noReason, 'post', '/benefit-enrollments/{id}/end', 422);
    $ended = bnf($this->hr, 'POST', '/benefit-enrollments/'.$id.'/end', ['reason' => 'Renuncia al seguro', 'ends_on' => '2026-12-31']);
    $this->assertMatchesOpenApi($ended, 'post', '/benefit-enrollments/{id}/end', 200);
    expect($ended->json('data.status'))->toBe('ended');

    TenancyScope::runAs(BNF_TENANT, function () use ($id): void {
        expect(OutboxEvent::query()->where('event_type', DomainEventTypes::BENEFIT_ENROLLED)->where('aggregate_id', $id)->exists())->toBeTrue()
            ->and(OutboxEvent::query()->where('event_type', DomainEventTypes::BENEFIT_ENDED)->where('aggregate_id', $id)->exists())->toBeTrue();
    });
});

it('BNF-3 ventanas de inscripción: fuera de ventana se rechaza salvo evento de vida', function (): void {
    $eps = bnfEps($this);
    TenancyScope::runAs(BNF_TENANT, fn () => app(ParameterResolver::class)->set('beneficios.inscripcion_exige_ventana', true, 'organization', null, '2026-01-01', 'Campañas'));

    $closed = bnf($this->employee, 'POST', '/me/benefit-enrollments', ['benefit_id' => $eps['id'], 'accept_cost' => true]);
    $this->assertMatchesOpenApi($closed, 'post', '/me/benefit-enrollments', 422);
    expect($closed->json('error.code'))->toBe('outside_enrollment_window');

    $window = bnf($this->hr, 'POST', '/benefit-enrollment-windows', ['name' => 'Campaña diciembre', 'opens_on' => '2026-12-01', 'closes_on' => '2026-12-20']);
    $this->assertMatchesOpenApi($window, 'post', '/benefit-enrollment-windows', 201);
    $bad = bnf($this->hr, 'POST', '/benefit-enrollment-windows', ['name' => 'Mal', 'opens_on' => '2026-12-20', 'closes_on' => '2026-12-01']);
    $this->assertMatchesOpenApi($bad, 'post', '/benefit-enrollment-windows', 422);

    $open = bnf($this->employee, 'POST', '/me/benefit-enrollments', ['benefit_id' => $eps['id'], 'accept_cost' => true]);
    $this->assertMatchesOpenApi($open, 'post', '/me/benefit-enrollments', 201);

    $archived = bnf($this->hr, 'POST', '/benefit-enrollment-windows/'.$window->json('data.id').'/archive', ['reason' => 'Fin de campaña']);
    $this->assertMatchesOpenApi($archived, 'post', '/benefit-enrollment-windows/{id}/archive', 200);
    $foreign = bnf($this->outsider, 'POST', '/benefit-enrollment-windows/'.$window->json('data.id').'/archive', ['reason' => 'x']);
    expect($foreign->status())->toBe(404);
});

it('BNF-4 Mis beneficios: ve lo disponible, acepta el copago, se inscribe y anula', function (): void {
    $eps = bnfEps($this);

    $mine = bnf($this->employee, 'GET', '/me/benefits');
    $this->assertMatchesOpenApi($mine, 'get', '/me/benefits', 200);
    $available = collect($mine->json('data.employments.0.available'));
    expect($available->pluck('id')->all())->toContain($eps['id']);

    $noAccept = bnf($this->employee, 'POST', '/me/benefit-enrollments', ['benefit_id' => $eps['id']]);
    $this->assertMatchesOpenApi($noAccept, 'post', '/me/benefit-enrollments', 422);
    expect($noAccept->json('error.code'))->toBe('cost_acceptance_required');

    $ok = bnf($this->employee, 'POST', '/me/benefit-enrollments', ['benefit_id' => $eps['id'], 'accept_cost' => true, 'dependent_ids' => [$this->daughter]]);
    $this->assertMatchesOpenApi($ok, 'post', '/me/benefit-enrollments', 201);
    expect($ok->json('data.status'))->toBe('active')
        ->and((string) $ok->json('data.cost_acceptance_text'))->toContain('50.00');

    $cancel = bnf($this->employee, 'POST', '/me/benefit-enrollments/'.$ok->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/me/benefit-enrollments/{id}/cancel', 409);
    expect($cancel->json('error.code'))->toBe('invalid_transition');

    $foreign = bnf($this->outsider, 'POST', '/me/benefit-enrollments/'.$ok->json('data.id').'/cancel');
    expect($foreign->status())->toBe(404);
});

it('BNF-4 un colaborador anula su solicitud pendiente', function (): void {
    $eps = bnfEps($this, ['requires_approval' => true]);
    $req = bnf($this->employee, 'POST', '/me/benefit-enrollments', ['benefit_id' => $eps['id'], 'accept_cost' => true]);
    expect($req->json('data.status'))->toBe('requested');
    $cancel = bnf($this->employee, 'POST', '/me/benefit-enrollments/'.$req->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/me/benefit-enrollments/{id}/cancel', 200);
    expect($cancel->json('data.status'))->toBe('cancelled');
});

it('BNF-5 el copago y el aporte llegan al periodo como incidencias, sin duplicar', function (): void {
    $eps = bnfEps($this);
    $enrollment = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $eps['id'], 'employment_id' => $this->emp, 'accept_cost' => true,
        'starts_on' => '2026-12-01'])->json('data.id');

    TenancyScope::runAs(BNF_TENANT, function () use ($enrollment): void {
        $charges = app(BenefitPayrollCharges::class)->charges($this->emp, '2026-12-01', '2026-12-31');
        expect(collect($charges)->firstWhere('kind', 'employee'))->toMatchArray(['amount' => '50.00', 'concept_id' => $this->deduction, 'enrollment_id' => $enrollment])
            ->and(collect($charges)->firstWhere('kind', 'employer'))->toMatchArray(['amount' => '300.00', 'concept_id' => $this->earning]);

        $period = (string) PayrollPeriod::factory()->create(['kind' => 'regular', 'status' => 'open', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
            'period_year' => 2026, 'period_number' => 12])->getKey();
        $incidents = app(BenefitIncidents::class);
        expect($incidents->prepare($this->emp, $period))->toBe(2)
            ->and($incidents->prepare($this->emp, $period))->toBe(0);
        $rows = DB::table('payroll_incidents')->where('payroll_period_id', $period)->where('source', 'benefit')->get();
        expect($rows)->toHaveCount(2)
            ->and($rows->firstWhere('payroll_concept_id', $this->deduction)->amount)->toBe('50.00');

        // Media quincena: termina el 15 → el siguiente cálculo prorratea y no duplica.
        DB::table('benefit_enrollments')->where('id', $enrollment)->update(['status' => 'ended', 'ends_on' => '2026-12-15']);
        expect($incidents->prepare($this->emp, $period))->toBe(2);
        expect(DB::table('payroll_incidents')->where('payroll_period_id', $period)->where('source', 'benefit')->where('payroll_concept_id', $this->deduction)->value('amount'))
            ->toBe('24.19');
    });

    $costs = bnf($this->hr, 'GET', '/benefit-costs?as_of=2026-12-10');
    $this->assertMatchesOpenApi($costs, 'get', '/benefit-costs', 200);
    $forbidden = bnf($this->boss, 'GET', '/benefit-costs');
    $this->assertMatchesOpenApi($forbidden, 'get', '/benefit-costs', 403);
});

it('RN-BNF-04 el cese termina las inscripciones activas', function (): void {
    $eps = bnfEps($this);
    $id = bnf($this->hr, 'POST', '/benefit-enrollments', ['benefit_id' => $eps['id'], 'employment_id' => $this->emp, 'accept_cost' => true])->json('data.id');
    TenancyScope::runAs(BNF_TENANT, function () use ($id): void {
        app(Enrollments::class)->reevaluate($this->emp, '2026-12-20', 'termination');
        $row = DB::table('benefit_enrollments')->where('id', $id)->first();
        expect($row->status)->toBe('ended')->and(substr((string) $row->ends_on, 0, 10))->toBe('2026-12-20')->and($row->ended_by)->toBe('termination');
    });
});
