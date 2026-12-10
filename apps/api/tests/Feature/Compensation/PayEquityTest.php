<?php

/**
 * COM-7 · Cuadro de categorías y política remunerativa (Ley 30709) · COM-8 · Reporte de brecha salarial.
 *
 * «Hoy» es el lunes 2 de marzo de 2026. La categoría «Operaciones A» tiene tres mujeres (Marta 6,000; Rosa 2,800;
 * Ana 3,000) y tres hombres (Juan 2,500; Luis 3,000; Pedro 3,200). «Operaciones B» tiene una persona de cada sexo
 * y por debajo del grupo mínimo sus promedios no se muestran.
 */

use App\Modules\Compensation\Infrastructure\Subscribers\CommunicateSalaryPolicy;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\CompensationFixtures as C;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const PEQ_TENANT = 'aaaaaaaa-0c07-4000-8000-00000000000a';
const PEQ_OTHER = 'bbbbbbbb-0c07-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(PEQ_TENANT, 'peq-org');
    F::tenant(PEQ_OTHER, 'peq-otra');
    $this->org = F::organization(PEQ_TENANT);
    $this->ref = C::seed(PEQ_TENANT, $this->org);
    $e = $this->org['entity'];
    $b = $this->org['bossEmployment'];
    $this->rosa = C::employee(PEQ_TENANT, $e, $b, 'Rosa', 'female', '2800.00');
    C::employee(PEQ_TENANT, $e, $b, 'Ana', 'female', '3000.00');
    C::employee(PEQ_TENANT, $e, $b, 'Luis', 'male', '3000.00');
    C::employee(PEQ_TENANT, $e, $b, 'Pedro', 'male', '3200.00');
    // Operaciones B: perfil «Almacenero» con una mujer y un hombre.
    TenancyScope::runAs(PEQ_TENANT, function (): void {
        $cat = (string) Str::uuid();
        DB::table('job_categories')->insert(['id' => $cat, 'tenant_id' => PEQ_TENANT, 'code' => 'OPE-B', 'name' => 'Operaciones B',
            'functions' => 'Almacén', 'responsibility_level' => 'Ejecución', 'requirements' => 'Secundaria', 'rank' => 2]);
        DB::table('job_profiles')->insert(['tenant_id' => PEQ_TENANT, 'code' => 'ALM', 'name' => 'Almacenero', 'job_category_id' => $cat]);
        DB::table('job_profiles')->insert(['tenant_id' => PEQ_TENANT, 'code' => 'PRA', 'name' => 'Practicante']);
    });
    foreach ([['Lucia', 'female', '2000.00'], ['Mario', 'male', '2400.00']] as [$name, $sex, $salary]) {
        $emp = C::employee(PEQ_TENANT, $e, $b, $name, $sex, $salary);
        TenancyScope::runAs(PEQ_TENANT, fn () => DB::table('employment_assignments')->where('employment_id', $emp)
            ->update(['job_profile_id' => DB::table('job_profiles')->where('code', 'ALM')->value('id')]));
    }
    $this->hr = F::user(PEQ_TENANT, 'rrhh');
    $this->boss = F::user(PEQ_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(PEQ_TENANT, 'empleado', $this->org['person']);
    $this->stranger = F::user(PEQ_OTHER, 'rrhh');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function peq($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function peqPolicy(object $t): string
{
    $r = peq($t->hr, 'POST', '/salary-policies', ['legal_entity_id' => $t->org['entity'], 'title' => 'Política remunerativa 2026',
        'criteria' => 'Remuneración por categoría, desempeño y antigüedad; sin distinción por sexo.', 'valid_from' => '2026-03-01']);
    test()->assertMatchesOpenApi($r, 'post', '/salary-policies', 201);

    return (string) $r->json('data.id');
}

it('muestra el cuadro de categorías con los perfiles sin categoría como observación (COM-7)', function (): void {
    $r = peq($this->hr, 'GET', '/pay-equity/category-chart');
    $this->assertMatchesOpenApi($r, 'get', '/pay-equity/category-chart', 200);
    expect(collect($r->json('data.categories'))->pluck('code')->all())->toBe(['OPE-A', 'OPE-B']);
    expect(collect($r->json('data.profiles_without_category'))->pluck('code')->all())->toBe(['PRA']);
    $r->assertJsonPath('data.compliant', false);
});

it('publica la política, la comunica y registra el acuse con firma simple (COM-7)', function (): void {
    $id = peqPolicy($this);
    $u = peq($this->hr, 'PATCH', "/salary-policies/{$id}", ['title' => 'Política remunerativa 2026 (v1)']);
    $this->assertMatchesOpenApi($u, 'patch', '/salary-policies/{id}', 200);

    $p = peq($this->hr, 'POST', "/salary-policies/{$id}/publish");
    $this->assertMatchesOpenApi($p, 'post', '/salary-policies/{id}/publish', 200);
    $p->assertJsonPath('data.status', 'published');
    $again = peq($this->hr, 'POST', "/salary-policies/{$id}/publish");
    $this->assertMatchesOpenApi($again, 'post', '/salary-policies/{id}/publish', 409);
    peq($this->hr, 'PATCH', "/salary-policies/{$id}", ['title' => 'Cambio tardío'])->assertStatus(409);

    $list = peq($this->hr, 'GET', '/salary-policy-communications');
    $this->assertMatchesOpenApi($list, 'get', '/salary-policy-communications', 200);
    expect($list->json('meta.total'))->toBe(8);

    $mine = peq($this->employee, 'GET', '/me/salary-policy-communications');
    $this->assertMatchesOpenApi($mine, 'get', '/me/salary-policy-communications', 200);
    expect($mine->json('data'))->toHaveCount(1);
    $comm = (string) $mine->json('data.0.id');

    $bad = peq($this->employee, 'POST', "/me/salary-policy-communications/{$comm}/acknowledge", []);
    $this->assertMatchesOpenApi($bad, 'post', '/me/salary-policy-communications/{id}/acknowledge', 422);
    $ack = peq($this->employee, 'POST', "/me/salary-policy-communications/{$comm}/acknowledge", ['full_name' => 'Juan Prueba']);
    $this->assertMatchesOpenApi($ack, 'post', '/me/salary-policy-communications/{id}/acknowledge', 200);
    expect($ack->json('data.acknowledged_at'))->not->toBeNull();
    $twice = peq($this->employee, 'POST', "/me/salary-policy-communications/{$comm}/acknowledge", ['full_name' => 'Juan Prueba']);
    $this->assertMatchesOpenApi($twice, 'post', '/me/salary-policy-communications/{id}/acknowledge', 409);

    // Nadie acusa la comunicación de otra persona.
    $rosaComm = TenancyScope::runAs(PEQ_TENANT, fn () => (string) DB::table('salary_policy_communications')->where('employment_id', $this->rosa)->value('id'));
    peq($this->employee, 'POST', "/me/salary-policy-communications/{$rosaComm}/acknowledge", ['full_name' => 'Juan Prueba'])->assertNotFound();
});

it('comunica la política vigente ante un cambio de sueldo una sola vez por evento (RN-COM-08)', function (): void {
    $id = peqPolicy($this);
    peq($this->hr, 'POST', "/salary-policies/{$id}/publish")->assertOk();
    TenancyScope::runAs(PEQ_TENANT, function (): void {
        $event = new OutboxEvent;
        $event->forceFill(['id' => (string) Str::uuid(), 'tenant_id' => PEQ_TENANT, 'event_type' => DomainEventTypes::EMPLOYEE_COMPENSATION_CHANGED,
            'aggregate_type' => 'employment', 'aggregate_id' => $this->org['employment'], 'payload' => ['employment_id' => $this->org['employment']]]);
        $subscriber = app(CommunicateSalaryPolicy::class);
        $subscriber->handle($event);
        $subscriber->handle($event);
    });
    $n = TenancyScope::runAs(PEQ_TENANT, fn () => DB::table('salary_policy_communications')->where('employment_id', $this->org['employment'])->where('trigger_kind', 'salary_change')->count());
    expect($n)->toBe(1);
});

it('calcula la brecha por categoría y sexo, suprime grupos pequeños y exige justificación (COM-8)', function (): void {
    $live = peq($this->hr, 'GET', "/pay-equity/report?legal_entity_id={$this->org['entity']}");
    $this->assertMatchesOpenApi($live, 'get', '/pay-equity/report', 200);

    $r = peq($this->hr, 'POST', '/pay-equity-reports', ['legal_entity_id' => $this->org['entity'], 'reference_date' => '2026-03-02']);
    $this->assertMatchesOpenApi($r, 'post', '/pay-equity-reports', 201);
    $id = (string) $r->json('data.id');
    $lines = collect($r->json('data.lines'))->keyBy('job_category_name');
    expect($lines['Operaciones A']['avg_salary_female']['amount'])->toBe('3933.33');
    expect($lines['Operaciones A']['avg_salary_male']['amount'])->toBe('2900.00');
    expect($lines['Operaciones A']['requires_justification'])->toBeTrue();
    expect($lines['Operaciones B']['is_suppressed'])->toBeTrue();
    expect($lines['Operaciones B']['avg_salary_female'])->toBeNull();
    expect($r->json('data.aggregated_line'))->not->toBeNull();

    $fin = peq($this->hr, 'POST', "/pay-equity-reports/{$id}/finalize");
    $this->assertMatchesOpenApi($fin, 'post', '/pay-equity-reports/{id}/finalize', 422);

    $line = (string) $lines['Operaciones A']['id'];
    $empty = peq($this->hr, 'PATCH', "/pay-equity-report-lines/{$line}", ['justification' => 'Antigüedad', 'objective_criteria' => ['zodiac']]);
    $this->assertMatchesOpenApi($empty, 'patch', '/pay-equity-report-lines/{id}', 422);
    $j = peq($this->hr, 'PATCH', "/pay-equity-report-lines/{$line}", ['justification' => 'La jefatura de la categoría tiene mayor antigüedad y personal a cargo.', 'objective_criteria' => ['tenure', 'responsibility']]);
    $this->assertMatchesOpenApi($j, 'patch', '/pay-equity-report-lines/{id}', 200);

    $ok = peq($this->hr, 'POST', "/pay-equity-reports/{$id}/finalize");
    $this->assertMatchesOpenApi($ok, 'post', '/pay-equity-reports/{id}/finalize', 200);
    $ok->assertJsonPath('data.status', 'final');
    peq($this->hr, 'PATCH', "/pay-equity-report-lines/{$line}", ['justification' => 'Otra'])->assertStatus(409);
    peq($this->hr, 'POST', "/pay-equity-reports/{$id}/finalize")->assertStatus(409);

    $show = peq($this->hr, 'GET', "/pay-equity-reports/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/pay-equity-reports/{id}', 200);
    $index = peq($this->hr, 'GET', '/pay-equity-reports');
    $this->assertMatchesOpenApi($index, 'get', '/pay-equity-reports', 200);

    $noEntity = peq($this->hr, 'POST', '/pay-equity-reports', ['reference_date' => '2026-03-02']);
    $this->assertMatchesOpenApi($noEntity, 'post', '/pay-equity-reports', 422);
});

it('exige permiso (403) y módulo contratado (403 module_not_enabled)', function (): void {
    $r = peq($this->boss, 'GET', '/pay-equity/category-chart');
    $this->assertMatchesOpenApi($r, 'get', '/pay-equity/category-chart', 403);
    peq($this->employee, 'POST', '/salary-policies', ['title' => 'X'])->assertForbidden();

    IdentityFixtures::disableModule(PEQ_TENANT, 'compensation');
    $off = peq($this->hr, 'GET', '/salary-policies');
    $this->assertMatchesOpenApi($off, 'get', '/salary-policies', 403);
    $off->assertJsonPath('error.code', 'module_not_enabled');
    peq($this->employee, 'GET', '/me/salary-policy-communications')->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
});

it('aísla políticas y reportes entre organizaciones (404)', function (): void {
    $policy = peqPolicy($this);
    $report = (string) peq($this->hr, 'POST', '/pay-equity-reports', ['legal_entity_id' => $this->org['entity'], 'reference_date' => '2026-03-02'])->json('data.id');
    $line = TenancyScope::runAs(PEQ_TENANT, fn () => (string) DB::table('pay_equity_report_lines')->where('pay_equity_report_id', $report)->value('id'));

    $r = peq($this->stranger, 'GET', "/pay-equity-reports/{$report}");
    $this->assertMatchesOpenApi($r, 'get', '/pay-equity-reports/{id}', 404);
    peq($this->stranger, 'PATCH', "/pay-equity-report-lines/{$line}", ['justification' => 'x'])->assertNotFound();
    peq($this->stranger, 'POST', "/salary-policies/{$policy}/publish")->assertNotFound();
    peq($this->stranger, 'POST', '/pay-equity-reports', ['legal_entity_id' => $this->org['entity'], 'reference_date' => '2026-03-02'])->assertStatus(422);
});
