<?php

/**
 * CMP-1 · Catálogo de competencias · CMP-2 · Perfil por puesto · CMP-3 · Matriz de habilidades · CMP-4 · Brechas.
 *
 * «Hoy» es el lunes 12 de octubre de 2026. Marta (jefa) y Juan (Operario, su reporte) trabajan en Operaciones.
 */

use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Talent\CompetencyLevels;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const CMP_TENANT = 'aaaaaaaa-c0b1-4000-8000-00000000000a';
const CMP_OTHER = 'bbbbbbbb-c0b1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    TenancyScope::clear();
    F::tenant(CMP_TENANT, 'cmp-org');
    F::tenant(CMP_OTHER, 'cmp-otra');
    $this->org = F::organization(CMP_TENANT);
    $this->hr = F::user(CMP_TENANT, 'rrhh');
    $this->boss = F::user(CMP_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(CMP_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
    $this->profile = (string) TenancyScope::runAs(CMP_TENANT, fn () => DB::table('job_profiles')->where('code', 'OPE')->value('id'));

    $levels = fn (string $n) => [
        ['name' => 'Básico', 'behaviors' => "{$n}: cumple lo indicado."],
        ['name' => 'Intermedio', 'behaviors' => "{$n}: propone mejoras."],
        ['name' => 'Avanzado', 'behaviors' => "{$n}: guía a otros."],
    ];
    $this->teamwork = (string) cmp($this->hr, 'POST', '/competencies', ['code' => 'TEQ', 'name' => 'Trabajo en equipo', 'family' => 'Relacionales', 'scope' => 'transversal', 'kind' => 'core', 'levels' => $levels('Equipo')])
        ->assertCreated()->json('data.id');
    $this->safety = (string) cmp($this->hr, 'POST', '/competencies', ['code' => 'SEG', 'name' => 'Trabajo seguro', 'family' => 'Técnicas', 'scope' => 'specific', 'kind' => 'functional', 'levels' => $levels('Seguridad')])
        ->assertCreated()->json('data.id');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function cmp($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('CMP-1 · cada nivel tiene sus conductas y el catálogo distingue transversales y específicas', function (): void {
    $show = cmp($this->employee, 'GET', "/competencies/{$this->teamwork}");
    $this->assertMatchesOpenApi($show, 'get', '/competencies/{id}', 200);
    expect($show->json('data.levels'))->toHaveCount(3)
        ->and($show->json('data.levels.1'))->toBe(['level' => 2, 'name' => 'Intermedio', 'behaviors' => 'Equipo: propone mejoras.']);
    $transversal = cmp($this->employee, 'GET', '/competencies?filter[scope]=transversal');
    $this->assertMatchesOpenApi($transversal, 'get', '/competencies', 200);
    expect(collect($transversal->json('data'))->pluck('code')->all())->toBe(['TEQ']);

    // RN-CMP-01 · En uso se archiva (no se borra) y se puede restaurar; archivar dos veces es transición inválida.
    $archive = cmp($this->hr, 'POST', "/competencies/{$this->safety}/archive");
    $this->assertMatchesOpenApi($archive, 'post', '/competencies/{id}/archive', 200);
    expect($archive->json('data.status'))->toBe('archived');
    $twice = cmp($this->hr, 'POST', "/competencies/{$this->safety}/archive");
    $this->assertMatchesOpenApi($twice, 'post', '/competencies/{id}/archive', 409);
    cmp($this->hr, 'POST', "/competencies/{$this->safety}/restore")->assertOk()->assertJsonPath('data.status', 'active');

    // Permiso, validación, aislamiento y módulo apagado.
    expect(cmp($this->employee, 'POST', '/competencies', ['code' => 'X', 'name' => 'X', 'levels' => []])->status())->toBe(403);
    $bad = cmp($this->hr, 'POST', '/competencies', ['code' => 'TEQ', 'name' => 'Repetida', 'levels' => [['name' => 'a', 'behaviors' => 'b'], ['name' => 'c', 'behaviors' => 'd']]]);
    $this->assertMatchesOpenApi($bad, 'post', '/competencies', 422);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'GET', "/competencies/{$this->teamwork}")->status())->toBe(404);
    IdentityFixtures::disableModule(CMP_TENANT, 'performance');
    expect(cmp($this->hr, 'GET', '/competencies')->json('error.code'))->toBe('module_not_enabled');
});

test('CMP-2 · el perfil del puesto se versiona y un puesto sin perfil se identifica en un reporte', function (): void {
    $put = cmp($this->hr, 'PUT', "/job-profiles/{$this->profile}/competency-profile", ['requirements' => [
        ['competency_id' => $this->teamwork, 'required_level' => 2], ['competency_id' => $this->safety, 'required_level' => 3, 'weight' => 60],
    ], 'effective_on' => '2026-10-01', 'change_reason' => 'Perfil inicial']);
    $this->assertMatchesOpenApi($put, 'put', '/job-profiles/{id}/competency-profile', 200);
    expect($put->json('data.version'))->toBe(1)->and($put->json('data.requirements'))->toHaveCount(2);
    cmp($this->hr, 'PUT', "/job-profiles/{$this->profile}/competency-profile", ['requirements' => [['competency_id' => $this->safety, 'required_level' => 3]], 'change_reason' => 'Solo seguridad'])
        ->assertOk()->assertJsonPath('data.version', 2);
    $versions = cmp($this->employee, 'GET', "/job-profiles/{$this->profile}/competency-profile/versions");
    $this->assertMatchesOpenApi($versions, 'get', '/job-profiles/{id}/competency-profile/versions', 200);
    expect(collect($versions->json('data'))->pluck('version')->all())->toBe([2, 1])
        ->and($versions->json('data.1.requirements'))->toHaveCount(2);
    expect(TenancyScope::runAs(CMP_TENANT, fn () => OutboxEvent::query()->where('event_type', 'job_profile.requirements_changed.v1')->count()))->toBe(2);
    // Nivel fuera de la escala de la competencia (3 niveles).
    cmp($this->hr, 'PUT', "/job-profiles/{$this->profile}/competency-profile", ['requirements' => [['competency_id' => $this->safety, 'required_level' => 5]]])->assertStatus(422);
    expect(cmp($this->employee, 'PUT', "/job-profiles/{$this->profile}/competency-profile", ['requirements' => []])->status())->toBe(403);

    TenancyScope::runAs(CMP_TENANT, fn () => DB::table('job_profiles')->insert(['tenant_id' => CMP_TENANT, 'code' => 'ADM', 'name' => 'Administrativo']));
    $coverage = cmp($this->hr, 'GET', '/competency-profile-coverage?filter[missing]=1');
    $this->assertMatchesOpenApi($coverage, 'get', '/competency-profile-coverage', 200);
    expect(collect($coverage->json('data'))->pluck('code')->all())->toBe(['ADM'])
        ->and($coverage->json('meta.missing'))->toBe(1);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'GET', "/job-profiles/{$this->profile}/competency-profile")->status())->toBe(404);
});

test('CMP-3 · se busca quién tiene una habilidad y con qué nivel; las certificaciones con vencimiento generan alerta', function (): void {
    $excel = cmp($this->hr, 'POST', '/skills', ['code' => 'XLS', 'name' => 'Excel avanzado', 'category' => 'Ofimática', 'max_level' => 5]);
    $this->assertMatchesOpenApi($excel, 'post', '/skills', 201);
    $excel = (string) $excel->json('data.id');
    $forklift = (string) cmp($this->hr, 'POST', '/skills', ['code' => 'MON', 'name' => 'Licencia de montacargas', 'kind' => 'certification', 'max_level' => 3, 'validity_months' => 12])->assertCreated()->json('data.id');

    // RN-CMP-04 · Declarada hasta que la jefa la valide.
    $declared = cmp($this->employee, 'POST', '/me/skills', ['skill_id' => $excel, 'declared_level' => 4, 'evidence_note' => 'Curso 2025']);
    $this->assertMatchesOpenApi($declared, 'post', '/me/skills', 201);
    expect($declared->json('data.status'))->toBe('declared');
    $id = (string) $declared->json('data.id');
    cmp($this->employee, 'POST', '/me/skills', ['skill_id' => $excel, 'declared_level' => 2])->assertStatus(409);
    cmp($this->employee, 'POST', '/me/skills', ['skill_id' => $excel, 'declared_level' => 9])->assertStatus(422);
    expect(cmp($this->employee, 'POST', "/employment-skills/{$id}/validate")->status())->toBe(403);
    $valid = cmp($this->boss, 'POST', "/employment-skills/{$id}/validate", ['level' => 3, 'comment' => 'Comprobado en el reporte mensual']);
    $this->assertMatchesOpenApi($valid, 'post', '/employment-skills/{id}/validate', 200);
    expect($valid->json('data'))->toMatchArray(['status' => 'validated', 'level' => 3, 'revalidate_on' => '2028-10-12']);
    $again = cmp($this->boss, 'POST', "/employment-skills/{$id}/validate");
    $this->assertMatchesOpenApi($again, 'post', '/employment-skills/{id}/validate', 409);

    // Búsqueda: quién tiene Excel con nivel 3 o más.
    $who = cmp($this->hr, 'GET', "/skill-matrix?skill_id={$excel}&min_level=3");
    $this->assertMatchesOpenApi($who, 'get', '/skill-matrix', 200);
    expect($who->json('data.0'))->toMatchArray(['employment_id' => $this->emp, 'org_unit_name' => 'Operaciones'])
        ->and($who->json("data.0.skills.{$excel}.level"))->toBe(3);
    expect(cmp($this->hr, 'GET', "/skill-matrix?skill_id={$excel}&min_level=4")->json('data'))->toBe([]);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'GET', "/skill-matrix?skill_id={$excel}")->json('data'))->toBe([]);

    // Certificación que vence en 10 días: aparece en las alertas y la tarea diaria avisa una vez.
    cmp($this->employee, 'POST', '/me/skills', ['skill_id' => $forklift, 'declared_level' => 2])->assertStatus(422);
    cmp($this->employee, 'POST', '/me/skills', ['skill_id' => $forklift, 'declared_level' => 2, 'expires_on' => '2026-10-22', 'certificate_number' => 'MTC-123'])->assertCreated();
    $alerts = cmp($this->boss, 'GET', '/skill-alerts');
    $this->assertMatchesOpenApi($alerts, 'get', '/skill-alerts', 200);
    expect($alerts->json('data.0'))->toMatchArray(['skill_name' => 'Licencia de montacargas', 'alert_on' => '2026-10-22', 'days_left' => 10]);
    Artisan::call('skills:sweep-validity', ['--date' => '2026-10-12']);
    Artisan::call('skills:sweep-validity', ['--date' => '2026-10-13']);
    expect(TenancyScope::runAs(CMP_TENANT, fn () => OutboxEvent::query()->where('event_type', 'skill.certification_expiring.v1')->count()))->toBe(1);
    // Vencida: pasa a «vencida».
    Artisan::call('skills:sweep-validity', ['--date' => '2026-10-23']);
    expect(collect(cmp($this->employee, 'GET', '/me/skills')->json('data'))->firstWhere('skill_id', $forklift)['status'])->toBe('expired');

    // La matriz de un colaborador: solo lo propio o su alcance.
    $mine = cmp($this->employee, 'GET', "/employments/{$this->emp}/skills");
    $this->assertMatchesOpenApi($mine, 'get', '/employments/{employment_id}/skills', 200);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'GET', "/employments/{$this->emp}/skills")->status())->toBe(404);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'POST', "/employment-skills/{$id}/reject", ['comment' => 'No'])->status())->toBe(404);
});

test('CMP-4 · la brecha se actualiza con el resultado de la última evaluación y la ficha muestra nivel actual y requerido', function (): void {
    cmp($this->hr, 'PUT', "/job-profiles/{$this->profile}/competency-profile", ['requirements' => [
        ['competency_id' => $this->teamwork, 'required_level' => 3], ['competency_id' => $this->safety, 'required_level' => 2],
    ]])->assertOk();

    // RN-CMP-03 · Sin nivel actual: «sin evaluar», no cero.
    $gaps = cmp($this->boss, 'GET', "/employments/{$this->emp}/competency-gaps");
    $this->assertMatchesOpenApi($gaps, 'get', '/employments/{employment_id}/competency-gaps', 200);
    expect(collect($gaps->json('data.items'))->pluck('state')->unique()->all())->toBe(['not_assessed'])
        ->and($gaps->json('data.items.0.current_level'))->toBeNull()
        ->and($gaps->json('data.job_profile_name'))->toBe('Operario');

    // La jefa registra lo que observa.
    $rec = cmp($this->boss, 'POST', "/employments/{$this->emp}/competency-levels", ['competency_id' => $this->teamwork, 'level' => 2, 'assessed_on' => '2026-10-01', 'comment' => 'Colabora cuando se le pide']);
    $this->assertMatchesOpenApi($rec, 'post', '/employments/{employment_id}/competency-levels', 201);
    $item = collect($rec->json('data.items'))->firstWhere('competency_id', $this->teamwork);
    expect($item)->toMatchArray(['required_level' => 3, 'current_level' => '2', 'gap' => '1', 'state' => 'below', 'source' => 'manager']);
    cmp($this->boss, 'POST', "/employments/{$this->emp}/competency-levels", ['competency_id' => $this->teamwork, 'level' => 7])->assertStatus(422);
    // Nadie registra su propio nivel.
    expect(cmp($this->boss, 'POST', "/employments/{$this->org['bossEmployment']}/competency-levels", ['competency_id' => $this->teamwork, 'level' => 3])->status())->toBe(404);

    // RN-CMP-02 · La evaluación publicada (fuente de mayor jerarquía) manda aunque el jefe registre después.
    TenancyScope::runAs(CMP_TENANT, fn () => app(CompetencyLevels::class)->record($this->emp, $this->teamwork, '3', 'review', '2026-10-05'));
    cmp($this->boss, 'POST', "/employments/{$this->emp}/competency-levels", ['competency_id' => $this->teamwork, 'level' => 1, 'assessed_on' => '2026-10-10'])->assertCreated();
    $after = collect(cmp($this->hr, 'GET', "/employments/{$this->emp}/competency-gaps")->json('data.items'))->firstWhere('competency_id', $this->teamwork);
    expect($after)->toMatchArray(['current_level' => '3', 'source' => 'review', 'state' => 'met', 'gap' => '0']);
    expect(TenancyScope::runAs(CMP_TENANT, fn () => OutboxEvent::query()->where('event_type', 'competency.level_recorded.v1')->count()))->toBe(3);

    // Brecha agregada por equipo; el colaborador no ve niveles (sin permiso de niveles).
    $team = cmp($this->boss, 'GET', '/competency-gaps');
    $this->assertMatchesOpenApi($team, 'get', '/competency-gaps', 200);
    expect(collect($team->json('data'))->firstWhere('competency_id', $this->safety))->toMatchArray(['people' => 1, 'not_assessed' => 1]);
    expect(cmp($this->employee, 'GET', "/employments/{$this->emp}/competency-gaps")->status())->toBe(403);
    expect(cmp(F::user(CMP_OTHER, 'admin_empresa'), 'GET', "/employments/{$this->emp}/competency-gaps")->status())->toBe(404);
});
