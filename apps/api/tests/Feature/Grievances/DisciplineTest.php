<?php

/**
 * DIS-1 a DIS-4 · Caso disciplinario: registro vinculado a la norma interna, imputación y descargos, medida decidida
 * por una persona con sus efectos y el historial con vigencia de las sanciones.
 *
 * «Hoy» es el jueves 10 de diciembre de 2026. Marta es jefa de Juan. RRHH conduce el caso; el administrador decide.
 */

use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const DIS_TENANT = 'aaaaaaaa-d150-4000-8000-00000000000a';
const DIS_OTHER = 'bbbbbbbb-d150-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(DIS_TENANT, 'dis-org');
    F::tenant(DIS_OTHER, 'dis-otra');
    app(LegalParameters::class)->sync('PE');
    $this->org = F::organization(DIS_TENANT);
    $this->admin = F::user(DIS_TENANT, 'admin_empresa');
    $this->hr = F::user(DIS_TENANT, 'rrhh');
    $this->boss = F::user(DIS_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(DIS_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(DIS_OTHER, 'rrhh');
    Storage::fake((string) config('files.disk', 's3'));
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function dis($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function disFault(int $days = 3): string
{
    $r = dis(test()->hr, 'POST', '/disciplinary-fault-types', ['code' => 'TARD', 'name' => 'Tardanzas reiteradas', 'severity' => 'minor',
        'internal_rule_reference' => 'Reglamento interno art. 42', 'defense_days' => $days]);
    $r->assertCreated();

    return (string) $r->json('data.id');
}

function disCase(?string $fault = null): string
{
    $r = dis(test()->hr, 'POST', '/disciplinary-cases', ['employment_id' => test()->org['employment'], 'kind' => 'attendance', 'fault_type_id' => $fault ?? disFault(),
        'incident_on' => '2026-12-07', 'facts' => 'Llegó tarde cinco veces en noviembre.']);
    $r->assertCreated();

    return (string) $r->json('data.id');
}

function disSuspensionType(): void
{
    // El tipo «suspensión» es del paquete de país: la ausencia lo crea en la organización si aún no existe.
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('absence_types')->where('code', 'suspension')->exists())->toBeFalse());
}

it('DIS-1 · registra el caso vinculado a la norma interna y solo lo ven los roles autorizados', function () {
    $types = dis($this->hr, 'GET', '/disciplinary-fault-types');
    $this->assertMatchesOpenApi($types, 'get', '/disciplinary-fault-types', 200);
    $fault = dis($this->hr, 'POST', '/disciplinary-fault-types', ['code' => 'TARD', 'name' => 'Tardanzas reiteradas', 'severity' => 'minor', 'internal_rule_reference' => 'RIT art. 42']);
    $this->assertMatchesOpenApi($fault, 'post', '/disciplinary-fault-types', 201);
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', '/disciplinary-fault-types', ['code' => 'TARD', 'name' => 'x', 'severity' => 'minor', 'internal_rule_reference' => 'y']), 'post', '/disciplinary-fault-types', 409);
    $this->assertMatchesOpenApi(dis($this->hr, 'PATCH', '/disciplinary-fault-types/'.$fault->json('data.id'), ['defense_days' => 3]), 'patch', '/disciplinary-fault-types/{id}', 200);

    $this->assertMatchesOpenApi(dis($this->hr, 'POST', '/disciplinary-cases', ['employment_id' => $this->org['employment'], 'kind' => 'attendance']), 'post', '/disciplinary-cases', 422);
    $created = dis($this->hr, 'POST', '/disciplinary-cases', ['employment_id' => $this->org['employment'], 'kind' => 'attendance', 'fault_type_id' => $fault->json('data.id'),
        'incident_on' => '2026-12-07', 'facts' => 'Llegó tarde cinco veces en noviembre.']);
    $this->assertMatchesOpenApi($created, 'post', '/disciplinary-cases', 201);
    expect($created->json('data'))->toMatchArray(['number' => 'DIS-2026-0001', 'status' => 'open', 'origin' => 'hr', 'severity' => 'minor',
        'internal_rule_reference' => 'RIT art. 42', 'facts' => 'Llegó tarde cinco veces en noviembre.', 'owner_user_id' => $this->hr->id]);
    $id = (string) $created->json('data.id');

    $this->assertMatchesOpenApi(dis($this->hr, 'GET', '/disciplinary-cases'), 'get', '/disciplinary-cases', 200);
    $this->assertMatchesOpenApi(dis($this->hr, 'GET', "/disciplinary-cases/{$id}"), 'get', '/disciplinary-cases/{id}', 200);
    // Regla 3 · El estado no cambia por PATCH.
    $patch = dis($this->hr, 'PATCH', "/disciplinary-cases/{$id}", ['status' => 'closed', 'facts' => 'Llegó tarde seis veces en noviembre.']);
    $this->assertMatchesOpenApi($patch, 'patch', '/disciplinary-cases/{id}', 200);
    expect($patch->json('data'))->toMatchArray(['status' => 'open', 'facts' => 'Llegó tarde seis veces en noviembre.']);

    // RN-DIS-04 · Jefe y colaborador no ven casos; otra organización tampoco; módulo apagado.
    $this->assertMatchesOpenApi(dis($this->boss, 'GET', '/disciplinary-cases'), 'get', '/disciplinary-cases', 403);
    dis($this->employee, 'GET', "/disciplinary-cases/{$id}")->assertForbidden();
    dis($this->outsider, 'GET', "/disciplinary-cases/{$id}")->assertNotFound();
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('audit_events')->where('entity_type', 'disciplinary_case')->where('entity_id', $id)->count())->toBeGreaterThanOrEqual(2));
    IdentityFixtures::disableModule(DIS_TENANT, 'grievances');
    dis($this->hr, 'GET', '/disciplinary-cases')->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
});

it('DIS-1 · el jefe reporta un hecho de su equipo y ve solo lo que reportó', function () {
    $report = dis($this->boss, 'POST', '/disciplinary-reports', ['employment_id' => $this->org['employment'], 'incident_on' => '2026-12-09', 'facts' => 'Abandonó su puesto dos horas.']);
    $this->assertMatchesOpenApi($report, 'post', '/disciplinary-reports', 201);
    $this->assertMatchesOpenApi(dis($this->boss, 'POST', '/disciplinary-reports', ['employment_id' => $this->org['bossEmployment'], 'facts' => 'x']), 'post', '/disciplinary-reports', 422);
    $mine = dis($this->boss, 'GET', '/disciplinary-reports');
    $this->assertMatchesOpenApi($mine, 'get', '/disciplinary-reports', 200);
    expect($mine->json('data.0'))->toMatchArray(['stage' => 'in_progress', 'measure' => null])->not->toHaveKey('facts');
    $case = collect(dis($this->hr, 'GET', '/disciplinary-cases')->json('data'))->firstWhere('origin', 'manager_report');
    expect($case)->not->toBeNull();
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('notifications')->where('recipient_user_id', $this->hr->id)->where('category', 'discipline.reported')->exists())->toBeTrue());
    $this->assertMatchesOpenApi(dis($this->hr, 'GET', '/disciplinary-reports'), 'get', '/disciplinary-reports', 403);
});

it('DIS-2 · imputación con cargo, plazo de descargos del tipo de falta, aviso previo y descargos del trabajador', function () {
    $id = disCase();
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt']), 'post', '/disciplinary-cases/{id}/notify', 422);
    $notified = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt', 'notified_on' => '2026-12-10',
        'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n%cargo\n")]);
    $this->assertMatchesOpenApi($notified, 'post', '/disciplinary-cases/{id}/notify', 200);
    expect($notified->json('data'))->toMatchArray(['status' => 'awaiting_defense', 'charge_notified_on' => '2026-12-10', 'defense_due_on' => '2026-12-13', 'charge_notification_method' => 'physical_receipt'])
        ->and($notified->json('data.charge_document_id'))->not->toBeNull();
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt']), 'post', '/disciplinary-cases/{id}/notify', 409);

    // El trabajador ve su imputación y el barrido le avisa un día antes de vencer.
    $mine = dis($this->employee, 'GET', '/me/disciplinary-cases');
    $this->assertMatchesOpenApi($mine, 'get', '/me/disciplinary-cases', 200);
    expect($mine->json('data.0'))->toMatchArray(['status' => 'awaiting_defense', 'defense_due_on' => '2026-12-13', 'can_submit_defense' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 07:00:00'));
    Artisan::call('grievances:sweep');
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('notifications')->where('recipient_user_id', $this->employee->id)->where('category', 'discipline.defense_reminder')->exists())->toBeTrue());

    $this->assertMatchesOpenApi(dis($this->employee, 'POST', "/me/disciplinary-cases/{$id}/defense", []), 'post', '/me/disciplinary-cases/{id}/defense', 422);
    $defense = dis($this->employee, 'POST', "/me/disciplinary-cases/{$id}/defense", ['statement' => 'El transporte público estuvo en huelga.']);
    $this->assertMatchesOpenApi($defense, 'post', '/me/disciplinary-cases/{id}/defense', 200);
    $show = dis($this->hr, 'GET', "/disciplinary-cases/{$id}");
    expect($show->json('data'))->toMatchArray(['status' => 'under_review', 'defense_submitted_on' => '2026-12-12', 'defense_submitted_by' => 'employee', 'statement' => 'El transporte público estuvo en huelga.']);
    $this->assertMatchesOpenApi(dis($this->employee, 'POST', "/me/disciplinary-cases/{$id}/defense", ['statement' => 'otra']), 'post', '/me/disciplinary-cases/{id}/defense', 409);
    dis($this->boss, 'POST', "/me/disciplinary-cases/{$id}/defense", ['statement' => 'x'])->assertNotFound();
});

it('DIS-2 · sin descargos al vencer el plazo, el caso pasa a evaluación; RRHH también puede registrarlos', function () {
    $id = disCase();
    dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")])->assertOk();
    dis($this->hr, 'POST', "/disciplinary-cases/{$id}/record-statement", ['none_submitted' => true])->assertStatus(422);
    $rec = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/record-statement", ['statement' => 'Presentó escrito en mesa de partes.', 'submitted_on' => '2026-12-10']);
    $this->assertMatchesOpenApi($rec, 'post', '/disciplinary-cases/{id}/record-statement', 200);
    expect($rec->json('data.defense_submitted_by'))->toBe('hr');

    $other = disCase(disFaultFor('LEVE'));
    dis($this->hr, 'POST', "/disciplinary-cases/{$other}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")])->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 07:00:00'));
    Artisan::call('grievances:sweep');
    expect(dis($this->hr, 'GET', "/disciplinary-cases/{$other}")->json('data'))->toMatchArray(['status' => 'under_review', 'defense_submitted_by' => 'none']);
});

function disFaultFor(string $code): string
{
    return (string) dis(test()->hr, 'POST', '/disciplinary-fault-types', ['code' => $code, 'name' => 'Falta '.$code, 'severity' => 'minor', 'internal_rule_reference' => 'RIT', 'defense_days' => 2])->json('data.id');
}

it('DIS-2 · RN-DIS-02 · el parámetro legal «por validar» sin valor no fija el plazo: se exige configurar los días del tipo de falta', function () {
    // El parámetro de falta grave (TUO DL 728 art. 31) está «por validar» en el catálogo: sin valor confirmado no se inventa el plazo.
    $param = app(LegalParameters::class)->at('PE', 'disciplina_descargos_falta_grave_dias', '2026-12-10');
    expect($param)->not->toBeNull()->and($param['pending_validation'])->toBeTrue();
    $grave = (string) dis($this->hr, 'POST', '/disciplinary-fault-types', ['code' => 'GRAV', 'name' => 'Falta grave', 'severity' => 'serious', 'internal_rule_reference' => 'TUO DL 728 art. 25'])->json('data.id');
    $id = disCase($grave);
    dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")])
        ->assertStatus(422)->assertJsonPath('error.details.0.rule', 'defense_days');
    // Con los días del tipo de falta, el plazo sale de ahí (RN-DIS-02).
    dis($this->hr, 'PATCH', "/disciplinary-fault-types/{$grave}", ['defense_days' => 6])->assertOk();
    $r = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")]);
    expect($r->json('data.defense_due_on'))->toBe('2026-12-16');
});

it('DIS-3 · DIS-4 · la medida la decide otra persona con motivación; la suspensión crea su ausencia y el historial marca la vigencia', function () {
    disSuspensionType();
    $id = disCase();
    dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")])->assertOk();
    $this->assertMatchesOpenApi(dis($this->admin, 'POST', "/disciplinary-cases/{$id}/resolve", ['measure' => 'written_warning', 'decision' => 'x']), 'post', '/disciplinary-cases/{id}/resolve', 409);
    dis($this->employee, 'POST', "/me/disciplinary-cases/{$id}/defense", ['statement' => 'Hubo huelga.'])->assertOk();

    // RRHH no tiene permiso para resolver; el administrador sí, pero no puede si condujo el caso.
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/resolve", []), 'post', '/disciplinary-cases/{id}/resolve', 403);
    dis($this->admin, 'POST', "/disciplinary-cases/{$id}/resolve", ['measure' => 'suspension', 'suspension_days' => 2])->assertStatus(422)->assertJsonPath('error.details.0.field', 'decision');
    TenancyScope::runAs(DIS_TENANT, fn () => DB::table('disciplinary_cases')->where('id', $id)->update(['owner_user_id' => $this->admin->id]));
    dis($this->admin, 'POST', "/disciplinary-cases/{$id}/resolve", ['measure' => 'suspension', 'suspension_days' => 2, 'decision' => 'Reincidencia.'])
        ->assertStatus(422)->assertJsonPath('error.details.0.rule', 'different_decider');
    TenancyScope::runAs(DIS_TENANT, fn () => DB::table('disciplinary_cases')->where('id', $id)->update(['owner_user_id' => $this->hr->id]));

    $decided = dis($this->admin, 'POST', "/disciplinary-cases/{$id}/resolve", ['measure' => 'suspension', 'suspension_days' => 2, 'effective_on' => '2026-12-14', 'decision' => 'Tardanzas reiteradas sin justificación suficiente.']);
    $this->assertMatchesOpenApi($decided, 'post', '/disciplinary-cases/{id}/resolve', 200);
    // Vigencia de la suspensión como antecedente: 24 meses (parámetro de política).
    expect($decided->json('data'))->toMatchArray(['status' => 'decided', 'decided_on' => '2026-12-10'])
        ->and($decided->json('data.measure'))->toMatchArray(['kind' => 'suspension', 'effective_on' => '2026-12-14', 'suspension_days' => 2, 'expires_on' => '2028-12-14']);

    $notified = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify-measure");
    $this->assertMatchesOpenApi($notified, 'post', '/disciplinary-cases/{id}/notify-measure', 200);
    expect($notified->json('data.status'))->toBe('sanctioned');
    $absence = (string) $notified->json('data.measure.absence_request_id');
    TenancyScope::runAs(DIS_TENANT, function () use ($absence, $id): void {
        $a = DB::table('absence_requests')->where('id', $absence)->first();
        expect($a)->not->toBeNull()->and(substr((string) $a->starts_on, 0, 10))->toBe('2026-12-14')->and(substr((string) $a->ends_on, 0, 10))->toBe('2026-12-15')
            ->and($a->status)->toBeIn(['approved', 'in_progress']);
        expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::DISCIPLINARY_MEASURE_NOTIFIED)->where('aggregate_id', $id)->exists())->toBeTrue();
    });
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify-measure"), 'post', '/disciplinary-cases/{id}/notify-measure', 409);
    $closed = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/close");
    $this->assertMatchesOpenApi($closed, 'post', '/disciplinary-cases/{id}/close', 200);
    expect(dis($this->employee, 'GET', '/me/disciplinary-cases')->json('data.0.measure'))->toMatchArray(['kind' => 'suspension']);

    // DIS-4 · Historial: vigente hoy, histórica después de su vigencia; el jefe no lo ve.
    $history = dis($this->hr, 'GET', "/employments/{$this->org['employment']}/disciplinary-history");
    $this->assertMatchesOpenApi($history, 'get', '/employments/{employment_id}/disciplinary-history', 200);
    expect($history->json('data'))->toMatchArray(['current_sanctions' => 1, 'recurrence' => false])->and($history->json('data.sanctions.0.validity'))->toBe('current');
    $this->assertMatchesOpenApi(dis($this->boss, 'GET', "/employments/{$this->org['employment']}/disciplinary-history"), 'get', '/employments/{employment_id}/disciplinary-history', 403);
    dis($this->outsider, 'GET', "/employments/{$this->org['employment']}/disciplinary-history")->assertNotFound();
    $this->travelTo(CarbonImmutable::parse('2029-01-05 10:00:00'));
    $later = dis($this->hr, 'GET', "/employments/{$this->org['employment']}/disciplinary-history");
    expect($later->json('data.current_sanctions'))->toBe(0)->and($later->json('data.sanctions.0.validity'))->toBe('historical');
    // El jefe recibió el aviso solo de lo que reportó: este caso no lo reportó él.
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('notifications')->where('recipient_user_id', $this->boss->id)->where('category', 'like', 'discipline.%')->exists())->toBeFalse());
});

it('DIS-3 · archivar exige motivo y, tras los descargos, permiso para resolver; el despido sale por el outbox', function () {
    $id = disCase();
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/archive", []), 'post', '/disciplinary-cases/{id}/archive', 422);
    $arch = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/archive", ['reason' => 'Los hechos no se acreditaron.']);
    $this->assertMatchesOpenApi($arch, 'post', '/disciplinary-cases/{id}/archive', 200);
    expect($arch->json('data.status'))->toBe('dismissed');
    $this->assertMatchesOpenApi(dis($this->hr, 'POST', "/disciplinary-cases/{$id}/archive", ['reason' => 'x']), 'post', '/disciplinary-cases/{id}/archive', 409);

    $other = disCase(disFaultFor('ABAN'));
    dis($this->hr, 'POST', "/disciplinary-cases/{$other}/notify", ['method' => 'physical_receipt', 'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n")])->assertOk();
    dis($this->employee, 'POST', "/me/disciplinary-cases/{$other}/defense", ['statement' => 'No es cierto.'])->assertOk();
    dis($this->hr, 'POST', "/disciplinary-cases/{$other}/archive", ['reason' => 'x'])->assertForbidden();
    dis($this->admin, 'POST', "/disciplinary-cases/{$other}/resolve", ['measure' => 'dismissal', 'decision' => 'Falta grave acreditada.'])->assertOk();
    dis($this->hr, 'POST', "/disciplinary-cases/{$other}/notify-measure")->assertOk();
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::DISCIPLINARY_DISMISSAL_DECIDED)->where('aggregate_id', $other)->exists())->toBeTrue());
    // OFF-1 · La salida reconoce el caso cerrado como sustento del despido.
    TenancyScope::runAs(DIS_TENANT, fn () => expect(DB::table('disciplinary_cases')->where('id', $other)->whereIn('status', ['sanctioned', 'closed', 'decided'])->exists())->toBeTrue());
});

it('DIS-2 · la notificación por firma electrónica abre los descargos cuando el trabajador firma', function () {
    $id = disCase();
    $r = dis($this->hr, 'POST', "/disciplinary-cases/{$id}/notify", ['method' => 'e_signature']);
    $this->assertMatchesOpenApi($r, 'post', '/disciplinary-cases/{id}/notify', 200);
    expect($r->json('data'))->toMatchArray(['status' => 'charges_notified', 'charge_notification_method' => 'e_signature', 'defense_due_on' => null]);
    TenancyScope::runAs(DIS_TENANT, function () use ($id): void {
        $req = DB::table('disciplinary_cases')->where('id', $id)->value('charge_signature_request_id');
        expect($req)->not->toBeNull();
        DB::table('signature_request_signers')->where('signature_request_id', $req)->orderBy('sort_order')->limit(1)->update(['status' => 'signed', 'signed_at' => now()]);
    });
    Artisan::call('grievances:sweep');
    expect(dis($this->hr, 'GET', "/disciplinary-cases/{$id}")->json('data'))->toMatchArray(['status' => 'awaiting_defense', 'charge_notified_on' => '2026-12-10', 'defense_due_on' => '2026-12-13']);
});
