<?php

/**
 * TUR-1 a TUR-6 · Horarios y turnos: jornadas con vigencia y límites legales por parámetro, políticas por nivel,
 * catálogo de turnos (partido y nocturno), planificador con conflictos y borradores, asignación masiva y patrones,
 * publicación con aviso, cambios con historial e intercambios con aprobación (WFL-2); y el puerto ScheduledWork.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\ScheduledWork;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const TUR_TENANT = 'aaaaaaaa-07a1-4000-8000-00000000000a';
const TUR_OTHER = 'bbbbbbbb-07a1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Carbon::setTestNow('2026-12-04 12:00:00');
    TenancyScope::clear();
    foreach ([TUR_TENANT => 'tur-org', TUR_OTHER => 'tur-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    app(LegalParameters::class)->sync('PE');

    $this->admin = turUser(TUR_TENANT, 'admin_empresa');
    $org = TenancyScope::runAs(TUR_TENANT, function (): array {
        $entity = (string) LegalEntity::factory()->create(['timezone' => 'America/Lima'])->id;
        $calendar = (string) Str::uuid();
        DB::table('holiday_calendars')->insert(['id' => $calendar, 'tenant_id' => TUR_TENANT, 'code' => 'LIM', 'name' => 'Feriados Lima', 'country_code' => 'PE']);
        DB::table('holidays')->insert(['tenant_id' => TUR_TENANT, 'holiday_calendar_id' => $calendar, 'holiday_date' => '2026-12-08', 'name' => 'Feriado de prueba']);
        $sites = [];
        foreach (['LIM' => 'Lima', 'ARE' => 'Arequipa'] as $code => $name) {
            $sites[$code] = (string) Str::uuid();
            DB::table('sites')->insert(['id' => $sites[$code], 'tenant_id' => TUR_TENANT, 'legal_entity_id' => $entity, 'code' => $code, 'name' => $name, 'timezone' => 'America/Lima', 'holiday_calendar_id' => $calendar]);
        }
        $unit = (string) Str::uuid();
        DB::table('org_units')->insert(['id' => $unit, 'tenant_id' => TUR_TENANT, 'code' => 'OPE', 'name' => 'Operaciones']);
        $profile = (string) Str::uuid();
        DB::table('job_profiles')->insert(['id' => $profile, 'tenant_id' => TUR_TENANT, 'code' => 'OPE', 'name' => 'Operario']);

        $mk = function (string $name, ?string $manager, string $site) use ($entity, $unit, $profile): array {
            $person = (string) Str::uuid();
            $employment = (string) Str::uuid();
            DB::table('people')->insert(['id' => $person, 'tenant_id' => TUR_TENANT, 'first_names' => $name, 'paternal_surname' => 'Turno']);
            DB::table('employments')->insert(['id' => $employment, 'tenant_id' => TUR_TENANT, 'person_id' => $person, 'legal_entity_id' => $entity, 'employee_code' => strtoupper($name), 'hire_date' => '2025-01-01', 'status' => 'active']);
            DB::table('employment_labor_regimes')->insert(['tenant_id' => TUR_TENANT, 'employment_id' => $employment, 'labor_regime_code' => 'pe_general', 'valid_from' => '2025-01-01']);
            DB::table('employment_assignments')->insert(['tenant_id' => TUR_TENANT, 'employment_id' => $employment, 'job_profile_id' => $profile, 'org_unit_id' => $unit,
                'site_id' => $site, 'manager_employment_id' => $manager, 'valid_from' => '2025-01-01']);

            return [$person, $employment];
        };
        [$bossPerson, $bossEmployment] = $mk('Marta', null, $sites['LIM']);
        [$person, $employment] = $mk('Juan', $bossEmployment, $sites['LIM']);
        [$peerPerson, $peerEmployment] = $mk('Lucia', $bossEmployment, $sites['LIM']);
        [, $southEmployment] = $mk('Pedro', $bossEmployment, $sites['ARE']);

        return compact('entity', 'sites', 'unit', 'bossPerson', 'bossEmployment', 'person', 'employment', 'peerPerson', 'peerEmployment', 'southEmployment');
    });
    $this->org = $org;
    $this->boss = turUser(TUR_TENANT, 'manager', $org['bossPerson']);
    $this->employee = turUser(TUR_TENANT, 'empleado', $org['person']);
    $this->peer = turUser(TUR_TENANT, 'empleado', $org['peerPerson']);
    $this->emp = $org['employment'];
});

afterEach(function (): void {
    TenancyScope::clear();
    Carbon::setTestNow();
});

function turUser(string $tenant, string $role, ?string $personId = null): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $personId): User {
        $u = User::factory()->create(['person_id' => $personId]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/**
 * @param  array<string, mixed>  $body
 */
function turCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();

    return test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid()])->json($method, '/api/v1'.$path, $body);
}

/** Para la prueba: fija un límite legal verificado (en el catálogo real sigue «por validar»). */
function turLegal(string $code, string $hours): void
{
    DB::table('legal_parameters')->where('code', $code)->whereNull('labor_regime_code')->update(['value_numeric' => $hours, 'verified' => true, 'valid_from' => '2020-01-01']);
}

/**
 * @param  array<string, mixed>  $extra
 */
function turShift(User $user, string $code, string $start, string $end, array $extra = []): string
{
    $r = turCall($user, 'POST', '/shifts', $extra + ['code' => $code, 'name' => 'Turno '.$code, 'kind' => 'custom', 'start_time' => $start, 'end_time' => $end, 'break_minutes' => 0]);
    $r->assertCreated();

    return (string) $r->json('data.id');
}

function turWeekdays(string $start = '08:00', string $end = '17:00'): array
{
    return array_map(fn (int $d) => ['day_index' => $d, 'start_time' => $start, 'end_time' => $end], [1, 2, 3, 4, 5]);
}

test('TUR-1 · horarios con días y jornada legal por parámetro; asignación con vigencia sin sobrescribir', function (): void {
    // Para la prueba, la jornada semanal verificada; la diaria sigue «por validar».
    turLegal('jornada_maxima_semanal_horas', '48');
    $created = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'OFI', 'name' => 'Oficina', 'kind' => 'fixed', 'break_minutes' => 60, 'days' => turWeekdays()]);
    $created->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/work-schedules', 201);
    // 5 días × 8 h = 40 h; los límites legales siguen «por validar»: solo advierten.
    expect($created->json('data.weekly_hours'))->toBe('40')
        ->and($created->json('data.days.0.expected_minutes'))->toBe(480)
        ->and($created->json('data.days.5.is_working'))->toBeFalse()
        ->and(collect($created->json('meta.warnings'))->pluck('code')->unique()->all())->toBe(['legal_pending_validation'])
        // El aviso nombra el límite, no el código interno del parámetro.
        ->and((string) $created->json('meta.warnings.0.message'))->toContain('jornada semanal')->not->toContain('jornada_maxima');
    $office = (string) $created->json('data.id');

    $limits = turCall($this->admin, 'GET', '/work-schedule-legal-limits');
    $limits->assertOk();
    $this->assertMatchesOpenApi($limits, 'get', '/work-schedule-legal-limits', 200);
    expect($limits->json('data.daily_max.pending_validation'))->toBeTrue()
        ->and($limits->json('data.weekly_max.minutes'))->toBe(2880);

    // Con el límite verificado, superarlo es 422 (salvo jornada atípica, que advierte).
    $over = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'LARGO', 'name' => 'Largo', 'kind' => 'fixed', 'days' => turWeekdays('07:00', '18:00')]);
    $over->assertStatus(422)->assertJsonPath('error.details.0.field', 'weekly_hours');
    $this->assertMatchesOpenApi($over, 'post', '/work-schedules', 422);
    $atypical = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'MINA', 'name' => 'Minería', 'kind' => 'atypical', 'cycle_days' => 14,
        'days' => array_map(fn (int $d) => ['day_index' => $d, 'start_time' => '07:00', 'end_time' => '19:00'], range(1, 10))]);
    $atypical->assertCreated();
    expect(collect($atypical->json('meta.warnings'))->pluck('code')->all())->toContain('over_legal_weekly_max');

    // Asignación con vigencia: el cambio desde una fecha cierra la anterior.
    $assign = turCall($this->admin, 'POST', "/employments/{$this->emp}/work-schedules", ['work_schedule_id' => $office, 'effective_from' => '2026-12-01']);
    $assign->assertCreated();
    $this->assertMatchesOpenApi($assign, 'post', '/employments/{employment_id}/work-schedules', 201);
    $late = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'TARDE', 'name' => 'Tarde', 'kind' => 'fixed', 'days' => turWeekdays('13:00', '21:00')]);
    turCall($this->admin, 'POST', "/employments/{$this->emp}/work-schedules", ['work_schedule_id' => $late->json('data.id'), 'effective_from' => '2026-12-15'])->assertCreated();
    $dup = turCall($this->admin, 'POST', "/employments/{$this->emp}/work-schedules", ['work_schedule_id' => $office, 'effective_from' => '2026-12-15']);
    $dup->assertStatus(409);
    $this->assertMatchesOpenApi($dup, 'post', '/employments/{employment_id}/work-schedules', 409);

    $history = turCall($this->admin, 'GET', "/employments/{$this->emp}/work-schedules");
    $history->assertOk();
    $this->assertMatchesOpenApi($history, 'get', '/employments/{employment_id}/work-schedules', 200);
    expect($history->json('data.0.valid_from'))->toBe('2026-12-15')->and($history->json('data.1.valid_to'))->toBe('2026-12-14');

    // as_of: el día 14 rige el de oficina; el 15, el de tarde; el sábado es descanso; el feriado no espera asistencia.
    $days = turCall($this->admin, 'GET', "/employments/{$this->emp}/expected-days?from=2026-12-07&to=2026-12-15");
    $days->assertOk();
    $this->assertMatchesOpenApi($days, 'get', '/employments/{employment_id}/expected-days', 200);
    $byDate = collect($days->json('data'))->keyBy('date');
    expect($byDate['2026-12-14']['segments'][0]['starts_at'])->toBe('2026-12-14T08:00')
        ->and($byDate['2026-12-15']['segments'][0]['starts_at'])->toBe('2026-12-15T13:00')
        ->and($byDate['2026-12-12']['is_rest_day'])->toBeTrue()
        ->and($byDate['2026-12-08']['is_holiday'])->toBeTrue()
        ->and($byDate['2026-12-08']['attendance_expected'])->toBeFalse()
        ->and($byDate['2026-12-07']['source'])->toBe('schedule');

    // Horario en uso: sus horas no cambian (se crea otro), el nombre sí; el estado no se toca por PATCH.
    turCall($this->admin, 'PATCH', "/work-schedules/{$office}", ['days' => turWeekdays('09:00', '18:00')])->assertStatus(409);
    $renamed = turCall($this->admin, 'PATCH', "/work-schedules/{$office}", ['name' => 'Oficina central', 'status' => 'archived']);
    $renamed->assertOk();
    $this->assertMatchesOpenApi($renamed, 'patch', '/work-schedules/{id}', 200);
    expect($renamed->json('data.status'))->toBe('active')->and($renamed->json('data.in_use'))->toBeTrue();

    // Archivar / restaurar con transición inválida.
    turCall($this->admin, 'POST', "/work-schedules/{$office}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
    $again = turCall($this->admin, 'POST', "/work-schedules/{$office}/archive");
    $again->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $this->assertMatchesOpenApi($again, 'post', '/work-schedules/{id}/archive', 409);
    $restored = turCall($this->admin, 'POST', "/work-schedules/{$office}/restore");
    $restored->assertOk();
    $this->assertMatchesOpenApi($restored, 'post', '/work-schedules/{id}/restore', 200);

    TenancyScope::runAs(TUR_TENANT, function () use ($office): void {
        expect(DB::table('audit_events')->where('entity_id', $office)->pluck('action')->all())->toContain('work_schedule.created', 'work_schedule.updated', 'work_schedule.archive');
        expect(DB::table('outbox_events')->where('aggregate_id', $this->emp)->where('event_type', 'schedule.assigned.v1')->count())->toBe(2);
    });
});

test('TUR-1 · permisos, módulo, validación y aislamiento', function (): void {
    $denied = turCall($this->employee, 'POST', '/work-schedules', ['code' => 'X', 'name' => 'X', 'kind' => 'fixed']);
    $denied->assertForbidden();
    $this->assertMatchesOpenApi($denied, 'post', '/work-schedules', 403);
    // El trabajador ve su horario, no el de otro.
    turCall($this->employee, 'GET', "/employments/{$this->emp}/work-schedules")->assertOk();
    turCall($this->employee, 'GET', "/employments/{$this->org['peerEmployment']}/work-schedules")->assertNotFound();

    $invalid = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'MAL', 'name' => 'Mal', 'kind' => 'fixed', 'days' => [['day_index' => 1, 'start_time' => '25:00', 'end_time' => '08:00']]]);
    $invalid->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/work-schedules', 422);

    $mine = turCall($this->admin, 'POST', '/work-schedules', ['code' => 'OFI', 'name' => 'Oficina', 'kind' => 'fixed', 'days' => turWeekdays()]);
    $other = turUser(TUR_OTHER, 'admin_empresa');
    turCall($other, 'GET', '/work-schedules/'.$mine->json('data.id'))->assertNotFound();
    turCall($other, 'GET', "/employments/{$this->emp}/expected-days?from=2026-12-01&to=2026-12-02")->assertNotFound();
    expect(collect(turCall($other, 'GET', '/work-schedules')->json('data'))->pluck('id')->all())->not->toContain($mine->json('data.id'));

    IdentityFixtures::disableModule(TUR_TENANT, 'attendance');
    $off = turCall($this->admin, 'GET', '/work-schedules');
    $off->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
    $this->assertMatchesOpenApi($off, 'get', '/work-schedules', 403);
});

test('TUR-2 · dos sedes con tolerancias distintas; la política se resuelve de lo específico a lo general', function (): void {
    $org = turCall($this->admin, 'POST', '/time-policies', ['name' => 'General', 'tolerance_minutes' => 10, 'effective_from' => '2026-01-01']);
    $org->assertCreated();
    $this->assertMatchesOpenApi($org, 'post', '/time-policies', 201);
    $lima = turCall($this->admin, 'POST', '/time-policies', ['name' => 'Lima', 'site_id' => $this->org['sites']['LIM'], 'tolerance_minutes' => 5, 'effective_from' => '2026-01-01']);
    $lima->assertCreated();
    turCall($this->admin, 'POST', '/time-policies', ['name' => 'Arequipa', 'site_id' => $this->org['sites']['ARE'], 'tolerance_minutes' => 15, 'effective_from' => '2026-01-01'])->assertCreated();
    // Un nivel tiene una sola política vigente.
    turCall($this->admin, 'POST', '/time-policies', ['name' => 'Otra', 'site_id' => $this->org['sites']['ARE'], 'effective_from' => '2026-06-01'])->assertStatus(409);
    turCall($this->admin, 'POST', '/time-policies', ['name' => 'Doble', 'site_id' => $this->org['sites']['ARE'], 'org_unit_id' => $this->org['unit']])->assertStatus(422);

    $juan = turCall($this->admin, 'GET', "/employments/{$this->emp}/time-policy?date=2026-12-04");
    $juan->assertOk();
    $this->assertMatchesOpenApi($juan, 'get', '/employments/{employment_id}/time-policy', 200);
    expect($juan->json('data.level'))->toBe('site')->and($juan->json('data.policy.tolerance_minutes'))->toBe(5);
    $pedro = turCall($this->admin, 'GET', "/employments/{$this->org['southEmployment']}/time-policy?date=2026-12-04");
    expect($pedro->json('data.policy.tolerance_minutes'))->toBe(15);

    // La unidad es más específica que la sede.
    turCall($this->admin, 'POST', '/time-policies', ['name' => 'Operaciones', 'org_unit_id' => $this->org['unit'], 'tolerance_minutes' => 0, 'limits_mode' => 'block', 'min_coverage' => 3, 'effective_from' => '2026-12-10'])->assertCreated();
    expect(turCall($this->admin, 'GET', "/employments/{$this->emp}/time-policy?date=2026-12-10")->json('data.level'))->toBe('org_unit')
        ->and(turCall($this->admin, 'GET', "/employments/{$this->emp}/time-policy?date=2026-12-09")->json('data.level'))->toBe('site');

    // Cambiar desde una fecha crea otra versión; la anterior se cierra.
    $changed = turCall($this->admin, 'PATCH', '/time-policies/'.$lima->json('data.id'), ['tolerance_minutes' => 7, 'effective_from' => '2026-12-20']);
    $changed->assertOk();
    $this->assertMatchesOpenApi($changed, 'patch', '/time-policies/{id}', 200);
    expect($changed->json('data.id'))->not->toBe($lima->json('data.id'))->and($changed->json('data.valid_from'))->toBe('2026-12-20');
    $versions = turCall($this->admin, 'GET', '/time-policies/'.$lima->json('data.id').'/versions');
    $this->assertMatchesOpenApi($versions, 'get', '/time-policies/{id}/versions', 200);
    expect(collect($versions->json('data'))->pluck('valid_to')->all())->toBe([null, '2026-12-19']);

    $archived = turCall($this->admin, 'POST', '/time-policies/'.$changed->json('data.id').'/archive', ['effective_to' => '2026-12-31']);
    $archived->assertOk();
    $this->assertMatchesOpenApi($archived, 'post', '/time-policies/{id}/archive', 200);
    $twice = turCall($this->admin, 'POST', '/time-policies/'.$changed->json('data.id').'/archive', ['effective_to' => '2026-12-31']);
    $twice->assertStatus(409);
    $this->assertMatchesOpenApi($twice, 'post', '/time-policies/{id}/archive', 409);

    // El puerto entrega la política vigente a asistencia.
    $policy = TenancyScope::runAs(TUR_TENANT, fn () => app(ScheduledWork::class)->policy($this->org['southEmployment'], '2026-12-04'));
    expect($policy['tolerance_minutes'])->toBe(15)->and($policy['resolved_from'])->toBe('site');
    turCall($this->employee, 'POST', '/time-policies', ['name' => 'Mía'])->assertForbidden();
});

test('TUR-3 · turno partido con dos tramos y nocturno que cruza la medianoche imputado al día de inicio', function (): void {
    $split = turCall($this->admin, 'POST', '/shifts', ['code' => 'PART', 'name' => 'Partido', 'kind' => 'split', 'start_time' => '08:00', 'end_time' => '12:00',
        'second_start_time' => '16:00', 'second_end_time' => '20:00', 'site_id' => $this->org['sites']['LIM'], 'color' => '#2266AA']);
    $split->assertCreated();
    $this->assertMatchesOpenApi($split, 'post', '/shifts', 201);
    expect($split->json('data.duration_minutes'))->toBe(480)->and($split->json('data.site_name'))->toBe('Lima');
    turCall($this->admin, 'POST', '/shifts', ['code' => 'MAL', 'name' => 'Mal', 'kind' => 'split', 'start_time' => '08:00', 'end_time' => '12:00'])->assertStatus(422);

    $night = turCall($this->admin, 'POST', '/shifts', ['code' => 'NOC', 'name' => 'Noche', 'kind' => 'night', 'start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => 30, 'generates_night_hours' => true]);
    $night->assertCreated();
    expect($night->json('data.crosses_midnight'))->toBeTrue()->and($night->json('data.duration_minutes'))->toBe(450);

    // Por sede: los de Lima y los comunes.
    $list = turCall($this->admin, 'GET', '/shifts?filter[site_id]='.$this->org['sites']['ARE']);
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/shifts', 200);
    expect(collect($list->json('data'))->pluck('code')->all())->toBe(['NOC']);

    // Publicado el nocturno, el día 10 empieza a las 22:00 y termina el 11 a las 06:00.
    $a = turCall($this->admin, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-10', 'shift_id' => $night->json('data.id')]);
    $a->assertCreated();
    turCall($this->admin, 'POST', '/shift-assignments/'.$a->json('data.id').'/publish')->assertOk();
    $day = TenancyScope::runAs(TUR_TENANT, fn () => app(ScheduledWork::class)->day($this->emp, '2026-12-10'));
    expect($day['source'])->toBe('shift')->and($day['segments'])->toBe([['starts_at' => '2026-12-10T22:00', 'ends_at' => '2026-12-11T06:00']])
        ->and($day['expected_minutes'])->toBe(450)->and($day['generates_night_hours'])->toBeTrue();

    // Con planificación publicada, las horas del turno ya no cambian; el color sí.
    turCall($this->admin, 'PATCH', '/shifts/'.$night->json('data.id'), ['end_time' => '07:00'])->assertStatus(409);
    turCall($this->admin, 'PATCH', '/shifts/'.$night->json('data.id'), ['color' => '#112233'])->assertOk();
    $arch = turCall($this->admin, 'POST', '/shifts/'.$split->json('data.id').'/archive');
    $this->assertMatchesOpenApi($arch, 'post', '/shifts/{id}/archive', 200);
    turCall($this->admin, 'POST', '/shifts/'.$split->json('data.id').'/restore')->assertOk();
    turCall($this->boss, 'POST', '/shifts', ['code' => 'J', 'name' => 'J', 'kind' => 'custom', 'start_time' => '08:00', 'end_time' => '09:00'])->assertForbidden();
});

test('TUR-4 · conflictos con vacaciones y descanso mínimo; borrador hasta publicar; cambios con aviso e historial', function (): void {
    turLegal('descanso_minimo_entre_jornadas_horas', '12');
    $night = turShift($this->admin, 'NOC', '22:00', '06:00');
    $morning = turShift($this->admin, 'MAN', '07:00', '15:00');

    // Vacaciones aprobadas: no se asigna turno (RN-TUR-03).
    TenancyScope::runAs(TUR_TENANT, fn () => DB::table('vacation_requests')->insert([
        'tenant_id' => TUR_TENANT, 'employment_id' => $this->emp, 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-23', 'days' => '3', 'kind' => 'leave', 'status' => 'approved',
    ]));
    $blocked = turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-22', 'shift_id' => $morning]);
    $blocked->assertStatus(422)->assertJsonPath('error.details.0.rule', 'absence_conflict');
    $this->assertMatchesOpenApi($blocked, 'post', '/shift-assignments', 422);

    // Descanso mínimo con el parámetro verificado: la política «warn» advierte.
    $first = turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-14', 'shift_id' => $night]);
    $first->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/shift-assignments', 201);
    expect($first->json('data.status'))->toBe('planned');
    $second = turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-15', 'shift_id' => $morning]);
    $second->assertCreated();
    expect(collect($second->json('meta.warnings'))->pluck('code')->all())->toContain('min_rest');
    // Con la política en «block», el mismo caso se rechaza.
    turCall($this->admin, 'POST', '/time-policies', ['name' => 'Estricta', 'limits_mode' => 'block', 'effective_from' => '2026-01-01'])->assertCreated();
    turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->org['peerEmployment'], 'date' => '2026-12-14', 'shift_id' => $night])->assertCreated();
    turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->org['peerEmployment'], 'date' => '2026-12-15', 'shift_id' => $morning])
        ->assertStatus(422)->assertJsonPath('error.details.0.rule', 'min_rest');

    // Planificador: conflictos, horas y cobertura.
    $board = turCall($this->boss, 'GET', '/shift-planner?from=2026-12-14&to=2026-12-22&filter[org_unit_id]='.$this->org['unit']);
    $board->assertOk();
    $this->assertMatchesOpenApi($board, 'get', '/shift-planner', 200);
    $juan = collect($board->json('data'))->firstWhere('employment_id', $this->emp);
    expect($juan['planned_minutes'])->toBe(960)
        ->and(collect($juan['days'])->firstWhere('date', '2026-12-22')['absence'])->toBe('vacation')
        ->and(collect(collect($juan['days'])->firstWhere('date', '2026-12-15')['issues'])->pluck('code')->all())->toContain('min_rest');

    // Borrador: no rige ni se ve en el portal (RN-TUR-04).
    $mine = turCall($this->employee, 'GET', '/me/schedule?from=2026-12-14&to=2026-12-15');
    $mine->assertOk();
    $this->assertMatchesOpenApi($mine, 'get', '/me/schedule', 200);
    expect(collect($mine->json('data'))->pluck('source')->unique()->all())->toBe(['none']);

    $publish = turCall($this->boss, 'POST', '/shift-assignments/publish', ['from' => '2026-12-14', 'to' => '2026-12-15', 'employment_ids' => [$this->emp]]);
    $publish->assertOk();
    $this->assertMatchesOpenApi($publish, 'post', '/shift-assignments/publish', 200);
    expect($publish->json('data.published'))->toBe(2)->and($publish->json('data.people'))->toBe(1);
    expect(collect(turCall($this->employee, 'GET', '/me/schedule?from=2026-12-14&to=2026-12-15')->json('data'))->pluck('shift_name')->all())->toBe(['Turno NOC', 'Turno MAN']);

    // Cambiar el publicado: queda «changed», con aviso y auditoría (RN-TUR-05). El estado no se cambia por PATCH.
    $changed = turCall($this->boss, 'PATCH', '/shift-assignments/'.$second->json('data.id'), ['is_rest_day' => true, 'reason' => 'Cobertura', 'status' => 'planned']);
    $changed->assertOk();
    $this->assertMatchesOpenApi($changed, 'patch', '/shift-assignments/{id}', 200);
    expect($changed->json('data.status'))->toBe('changed')->and($changed->json('data.is_rest_day'))->toBeTrue();
    $republish = turCall($this->boss, 'POST', '/shift-assignments/'.$second->json('data.id').'/publish');
    $republish->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $this->assertMatchesOpenApi($republish, 'post', '/shift-assignments/{id}/publish', 409);
    $deleted = turCall($this->boss, 'DELETE', '/shift-assignments/'.$first->json('data.id'));
    $deleted->assertNoContent();
    $this->assertMatchesOpenApi($deleted, 'delete', '/shift-assignments/{id}', 204);

    TenancyScope::runAs(TUR_TENANT, function () use ($second, $first): void {
        expect(DB::table('notifications')->where('recipient_user_id', $this->employee->id)->pluck('category')->all())->toContain('shifts.published', 'shifts.changed');
        expect(DB::table('audit_events')->where('entity_id', $second->json('data.id'))->pluck('action')->all())->toContain('shift_assignment.planned', 'shift_assignment.changed');
        expect(DB::table('shift_assignments')->where('id', $first->json('data.id'))->value('status'))->toBe('cancelled');
        expect(DB::table('outbox_events')->whereIn('event_type', ['shifts.published.v1', 'shift.changed.v1'])->count())->toBe(3);
    });

    // Alcance: el jefe planifica a su equipo; el trabajador no planifica; otra organización no ve nada.
    turCall($this->employee, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-16', 'shift_id' => $morning])->assertForbidden();
    $other = turUser(TUR_OTHER, 'admin_empresa');
    turCall($other, 'GET', '/shift-assignments/'.$second->json('data.id'))->assertNotFound();
    $list = turCall($this->employee, 'GET', '/shift-assignments?from=2026-12-14&to=2026-12-20');
    $this->assertMatchesOpenApi($list, 'get', '/shift-assignments', 200);
    expect(collect($list->json('data'))->pluck('employment_id')->unique()->all())->toBe([$this->emp]);
    turCall($this->employee, 'GET', '/shift-assignments?from=2026-01-01&to=2026-12-31')->assertStatus(400);
});

test('TUR-5 · la asignación masiva y el patrón informan personas y días antes de confirmar', function (): void {
    $morning = turShift($this->admin, 'MAN', '07:00', '15:00');
    $night = turShift($this->admin, 'NOC', '22:00', '06:00');

    $preview = turCall($this->boss, 'POST', '/shift-assignments/bulk', ['org_unit_id' => $this->org['unit'], 'from' => '2026-12-14', 'to' => '2026-12-20', 'shift_id' => $morning, 'weekdays' => [1, 2, 3, 4, 5]]);
    $preview->assertOk();
    $this->assertMatchesOpenApi($preview, 'post', '/shift-assignments/bulk', 200);
    // El jefe ve a su equipo (Juan, Lucía, Pedro): 3 personas × 5 días.
    expect($preview->json('data.people'))->toBe(3)->and($preview->json('data.days'))->toBe(5)->and($preview->json('data.assignments'))->toBe(15)
        ->and($preview->json('data.confirmed'))->toBeFalse();
    TenancyScope::runAs(TUR_TENANT, fn () => expect(DB::table('shift_assignments')->count())->toBe(0));

    $done = turCall($this->boss, 'POST', '/shift-assignments/bulk', ['org_unit_id' => $this->org['unit'], 'from' => '2026-12-14', 'to' => '2026-12-20', 'shift_id' => $morning, 'weekdays' => [1, 2, 3, 4, 5], 'confirm' => true]);
    $done->assertOk();
    expect($done->json('data.created'))->toBe(15);

    // Patrón rotativo: 2 mañanas, 2 noches, 2 descansos, aplicado a dos personas en dos semanas.
    $pattern = turCall($this->admin, 'POST', '/shift-patterns', ['code' => 'ROT', 'name' => 'Rotativo 6', 'days' => [
        ['shift_id' => $morning], ['shift_id' => $morning], ['shift_id' => $night], ['shift_id' => $night], ['shift_id' => null], ['shift_id' => null]]]);
    $pattern->assertCreated();
    $this->assertMatchesOpenApi($pattern, 'post', '/shift-patterns', 201);
    expect($pattern->json('data.cycle_length'))->toBe(6)->and($pattern->json('data.days.4.is_rest_day'))->toBeTrue();
    $apply = turCall($this->boss, 'POST', '/shift-patterns/'.$pattern->json('data.id').'/apply', ['employment_ids' => [$this->emp, $this->org['peerEmployment']], 'from' => '2026-12-28', 'to' => '2027-01-08', 'confirm' => true]);
    $apply->assertOk();
    $this->assertMatchesOpenApi($apply, 'post', '/shift-patterns/{id}/apply', 200);
    expect($apply->json('data.people'))->toBe(2)->and($apply->json('data.days'))->toBe(12)->and($apply->json('data.created'))->toBe(24);
    TenancyScope::runAs(TUR_TENANT, function (): void {
        $juan = DB::table('shift_assignments')->where('employment_id', $this->emp)->whereBetween('work_date', ['2026-12-28', '2027-01-08'])->orderBy('work_date')->get();
        expect($juan->pluck('is_rest_day')->all())->toBe([false, false, false, false, true, true, false, false, false, false, true, true]);
    });

    // Copiar la semana a la siguiente (en borrador).
    $copy = turCall($this->boss, 'POST', '/shift-assignments/copy', ['org_unit_id' => $this->org['unit'], 'source_from' => '2026-12-14', 'source_to' => '2026-12-20', 'target_from' => '2026-12-21']);
    $copy->assertOk();
    $this->assertMatchesOpenApi($copy, 'post', '/shift-assignments/copy', 200);
    expect($copy->json('data.assignments'))->toBe(15);

    turCall($this->employee, 'POST', '/shift-assignments/bulk', ['employment_ids' => [$this->emp], 'from' => '2026-12-14', 'to' => '2026-12-14', 'shift_id' => $morning])->assertForbidden();
    $empty = turCall($this->boss, 'POST', '/shift-assignments/bulk', ['from' => '2026-12-14', 'to' => '2026-12-14', 'shift_id' => $morning]);
    $empty->assertStatus(422);
    $this->assertMatchesOpenApi($empty, 'post', '/shift-assignments/bulk', 422);
});

test('TUR-6 · intercambio entre compañeros: acepta el compañero, aprueba el jefe y se actualizan ambos turnos', function (): void {
    $morning = turShift($this->admin, 'MAN', '07:00', '15:00');
    $late = turShift($this->admin, 'TAR', '15:00', '23:00');
    $flow = turCall($this->admin, 'POST', '/approval-flows', ['name' => 'Intercambios', 'subject_type' => 'shift_swap',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'manager']]]]]]);
    $flow->assertCreated();
    turCall($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();

    $mine = turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->emp, 'date' => '2026-12-17', 'shift_id' => $morning]);
    $theirs = turCall($this->boss, 'POST', '/shift-assignments', ['employment_id' => $this->org['peerEmployment'], 'date' => '2026-12-17', 'shift_id' => $late]);
    // Un borrador no se intercambia.
    turCall($this->employee, 'POST', '/shift-swap-requests', ['requester_assignment_id' => $mine->json('data.id'), 'counterpart_assignment_id' => $theirs->json('data.id')])->assertStatus(422);
    turCall($this->boss, 'POST', '/shift-assignments/publish', ['from' => '2026-12-17', 'to' => '2026-12-17', 'org_unit_id' => $this->org['unit']])->assertOk();

    $candidates = turCall($this->employee, 'GET', '/me/schedule/swap-candidates?shift_assignment_id='.$mine->json('data.id'));
    $candidates->assertOk();
    $this->assertMatchesOpenApi($candidates, 'get', '/me/schedule/swap-candidates', 200);
    expect(collect($candidates->json('data'))->pluck('employment_id')->all())->toBe([$this->org['peerEmployment']]);

    // Solo se propone el intercambio del propio turno.
    turCall($this->peer, 'POST', '/shift-swap-requests', ['requester_assignment_id' => $mine->json('data.id'), 'counterpart_assignment_id' => $theirs->json('data.id')])->assertForbidden();
    $swap = turCall($this->employee, 'POST', '/shift-swap-requests', ['requester_assignment_id' => $mine->json('data.id'), 'counterpart_assignment_id' => $theirs->json('data.id'), 'reason' => 'Cita médica']);
    $swap->assertCreated();
    $this->assertMatchesOpenApi($swap, 'post', '/shift-swap-requests', 201);
    $id = $swap->json('data.id');
    $dup = turCall($this->employee, 'POST', '/shift-swap-requests', ['requester_assignment_id' => $mine->json('data.id'), 'counterpart_assignment_id' => $theirs->json('data.id')]);
    $dup->assertStatus(409);
    $this->assertMatchesOpenApi($dup, 'post', '/shift-swap-requests', 409);

    // Quien pidió no puede aceptar por el compañero; el compañero acepta y entra al flujo.
    turCall($this->employee, 'POST', "/shift-swap-requests/{$id}/accept")->assertForbidden();
    $accepted = turCall($this->peer, 'POST', "/shift-swap-requests/{$id}/accept");
    $accepted->assertOk();
    $this->assertMatchesOpenApi($accepted, 'post', '/shift-swap-requests/{id}/accept', 200);
    expect($accepted->json('data.status'))->toBe('accepted')->and($accepted->json('data.approval_request_id'))->not->toBeNull();
    $again = turCall($this->peer, 'POST', "/shift-swap-requests/{$id}/decline");
    $again->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $this->assertMatchesOpenApi($again, 'post', '/shift-swap-requests/{id}/decline', 409);

    turCall($this->boss, 'POST', '/approval-requests/'.$accepted->json('data.approval_request_id').'/approve')->assertOk();
    $show = turCall($this->employee, 'GET', "/shift-swap-requests/{$id}");
    $show->assertOk();
    $this->assertMatchesOpenApi($show, 'get', '/shift-swap-requests/{id}', 200);
    expect($show->json('data.status'))->toBe('approved');

    // Ambos calendarios cambiaron, con historial y aviso.
    TenancyScope::runAs(TUR_TENANT, function () use ($mine, $theirs, $morning, $late): void {
        expect(DB::table('shift_assignments')->where('id', $mine->json('data.id'))->first(['shift_id', 'status']))->toEqual((object) ['shift_id' => $late, 'status' => 'changed']);
        expect(DB::table('shift_assignments')->where('id', $theirs->json('data.id'))->value('shift_id'))->toBe($morning);
        expect(DB::table('audit_events')->where('action', 'shift_assignment.swapped')->count())->toBe(2);
        expect(DB::table('notifications')->where('recipient_user_id', $this->peer->id)->pluck('category')->all())->toContain('shifts.swap_requested', 'shifts.swap_decided');
    });
    $list = turCall($this->peer, 'GET', '/shift-swap-requests');
    $this->assertMatchesOpenApi($list, 'get', '/shift-swap-requests', 200);
    expect($list->json('data.0.id'))->toBe($id);
    turUser(TUR_OTHER, 'admin_empresa');
    turCall(turUser(TUR_OTHER, 'admin_empresa'), 'GET', "/shift-swap-requests/{$id}")->assertNotFound();
});
