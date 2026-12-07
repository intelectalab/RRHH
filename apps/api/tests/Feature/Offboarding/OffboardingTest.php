<?php

/**
 * OFF-1 a OFF-5 · Proceso de salida (ME-09). Hoy (travelTo): lunes 2 de marzo de 2026.
 * Marta (jefa, manager) dirige a Juan (empleado), que renuncia con último día el 12 de marzo.
 */

use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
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

const OFF_TENANT = 'aaaaaaaa-7584-4000-8000-00000000000a';
const OFF_OTHER = 'bbbbbbbb-7584-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    TenancyScope::clear();
    F::tenant(OFF_TENANT, 'off-org');
    F::tenant(OFF_OTHER, 'off-otra');
    $this->org = F::organization(OFF_TENANT);
    $this->admin = F::user(OFF_TENANT, 'admin_empresa');
    $this->hr = F::user(OFF_TENANT, 'rrhh');
    $this->boss = F::user(OFF_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(OFF_TENANT, 'empleado', $this->org['person']);
    $this->other = F::user(OFF_OTHER, 'rrhh');
    $reasons = off($this->hr, 'GET', '/termination-reasons')->json('data');
    $this->resignation = collect($reasons)->firstWhere('code', 'resignation')['id'];
    $this->dismissal = collect($reasons)->firstWhere('code', 'dismissal')['id'];
});

/**
 * @param  array<string, mixed>  $body
 */
function off(?User $user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, OFF_TENANT, $method, $path, $body);
}

/** Procesa el outbox de la organización como outbox:dispatch (consumo idempotente por evento). */
function offDispatch(): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(OFF_TENANT, fn () => OutboxEvent::query()->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

/** Relación activa adicional (en otra empresa del grupo): de la persona indicada o de una persona nueva. */
function offEmployment(?string $person = null): string
{
    return TenancyScope::runAs(OFF_TENANT, function () use ($person): string {
        $entity = (string) DB::table('legal_entities')->insertGetId(['tenant_id' => OFF_TENANT, 'legal_name' => 'Otra '.Str::random(4).' S.A.C.', 'country_code' => 'PE',
            'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
        $person ??= (string) DB::table('people')->insertGetId(['tenant_id' => OFF_TENANT, 'first_names' => 'Rosa', 'paternal_surname' => 'Sucesora']);

        return (string) DB::table('employments')->insertGetId(['tenant_id' => OFF_TENANT, 'person_id' => $person, 'legal_entity_id' => $entity,
            'employee_code' => 'E'.random_int(100000, 999999), 'hire_date' => '2025-01-01', 'status' => 'active']);
    });
}

function offDocument(string $employment, string $title): string
{
    return TenancyScope::runAs(OFF_TENANT, function () use ($employment, $title): string {
        $category = DB::table('document_categories')->where('code', 'OFFX')->value('id')
            ?? DB::table('document_categories')->insertGetId(['tenant_id' => OFF_TENANT, 'code' => 'OFFX', 'name' => 'Cartas de salida']);

        return (string) DB::table('documents')->insertGetId(['tenant_id' => OFF_TENANT, 'document_category_id' => $category, 'title' => $title,
            'employment_id' => $employment, 'status' => 'active']);
    });
}

/**
 * @return array{0: string, 1: string} proceso y cese
 */
function offTerminate(object $test, string $employment, string $reason, string $date, string $detail = 'Mejor oferta'): array
{
    $r = off($test->hr, 'POST', "/employments/{$employment}/terminate", ['termination_reason_id' => $reason, 'termination_date' => $date, 'notice_date' => '2026-03-02', 'detail' => $detail]);
    $r->assertOk();
    offDispatch();
    $process = TenancyScope::runAs(OFF_TENANT, fn () => DB::table('onboarding_processes')->where('kind', 'offboarding')->where('employment_id', $employment)->first());
    expect($process)->not->toBeNull();

    return [(string) $process->id, (string) $process->termination_id];
}

function offTask(string $process, string $kind): string
{
    return (string) TenancyScope::runAs(OFF_TENANT, fn () => DB::table('onboarding_tasks')->where('onboarding_process_id', $process)->where('task_kind', $kind)->value('id'));
}

test('OFF-1 · OFF-2 · OFF-4 · OFF-5 · renuncia: proceso desde el cese, lista de verificación, accesos al cese, liquidación y cierre', function (): void {
    [$id, $termination] = offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-12');
    // RN-OFF-01 · Una entrega doble del evento no abre otro proceso.
    offDispatch();
    expect(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('onboarding_processes')->where('kind', 'offboarding')->count()))->toBe(1);

    $list = off($this->hr, 'GET', '/offboarding-processes');
    $this->assertMatchesOpenApi($list, 'get', '/offboarding-processes', 200);
    expect($list->json('data.0.id'))->toBe($id)->and($list->json('data.0.status'))->toBe('not_started')
        ->and($list->json('data.0.termination_category'))->toBe('resignation')->and($list->json('data.0.last_working_day'))->toBe('2026-03-12');

    // OFF-1 · Sin la carta no se planifica.
    $missing = off($this->hr, 'POST', "/offboarding-processes/{$id}/start");
    $this->assertMatchesOpenApi($missing, 'post', '/offboarding-processes/{id}/start', 422);
    expect(array_column($missing->json('error.details'), 'field'))->toBe(['letter_missing']);

    $foreign = offDocument($this->org['bossEmployment'], 'Carta de otra persona');
    $this->assertMatchesOpenApi(off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['letter_document_id' => $foreign]), 'patch', '/offboarding-processes/{id}', 422);
    $letter = offDocument($this->org['employment'], 'Carta de renuncia');
    $upd = off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['letter_document_id' => $letter, 'is_rehire_eligible' => true]);
    $this->assertMatchesOpenApi($upd, 'patch', '/offboarding-processes/{id}', 200);
    expect($upd->json('data.is_rehire_eligible'))->toBeTrue();
    // Enviar status en un PATCH no cambia el estado (regla 3).
    expect(off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['status' => 'completed'])->json('data.status'))->toBe('not_started');

    $start = off($this->hr, 'POST', "/offboarding-processes/{$id}/start");
    $this->assertMatchesOpenApi($start, 'post', '/offboarding-processes/{id}/start', 200);
    expect($start->json('data.status'))->toBe('in_progress')
        ->and(array_column($start->json('data.tasks'), 'task_kind'))->toBe(['letter', 'handover', 'asset_return', 'access_revoke', 'settlement', 'termination_documents', 'survey', 'exit_interview']);
    $tasks = collect($start->json('data.tasks'))->keyBy('task_kind');
    // OFF-2 · Cada tarea con responsable y estado: la devolución de activos es del jefe; el resto, de RRHH o de TI.
    expect($tasks['asset_return']['assignee_user_id'])->toBe($this->boss->id)->and($tasks['letter']['assignee_role_id'])->not->toBeNull()
        ->and($tasks['letter']['due_on'])->toBe('2026-03-07')->and($tasks['settlement']['automatic'])->toBeTrue()
        ->and($tasks->every(fn (array $t): bool => $t['status'] === 'pending'))->toBeTrue();
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/start"), 'post', '/offboarding-processes/{id}/start', 409);

    // RN-OFF-05 · El jefe ve el tipo de salida, no el motivo detallado ni la marca de recontratable.
    $asBoss = off($this->boss, 'GET', "/offboarding-processes/{$id}");
    $this->assertMatchesOpenApi($asBoss, 'get', '/offboarding-processes/{id}', 200);
    expect($asBoss->json('data.termination_category'))->toBe('resignation')->and($asBoss->json('data'))->not->toHaveKeys(['reason_detail', 'reason_code', 'is_rehire_eligible']);
    $logs = fn () => TenancyScope::runAs(OFF_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'OffboardingProcess')->where('entity_id', $id)->count());
    $before = $logs();
    expect(off($this->hr, 'GET', "/offboarding-processes/{$id}")->json('data.reason_detail'))->toBe('Mejor oferta')->and($logs())->toBe($before + 1);
    $this->assertMatchesOpenApi(off($this->employee, 'GET', '/offboarding-processes'), 'get', '/offboarding-processes', 403);

    // RN-OFF-04 · La devolución de activos queda abierta con activos sin devolver.
    $assignment = TenancyScope::runAs(OFF_TENANT, function (): string {
        $cat = DB::table('asset_categories')->insertGetId(['tenant_id' => OFF_TENANT, 'code' => 'LAP', 'name' => 'Laptops', 'kind' => 'equipment']);
        $asset = DB::table('assets')->insertGetId(['tenant_id' => OFF_TENANT, 'asset_category_id' => $cat, 'code' => 'LAP-1', 'name' => 'Laptop', 'status' => 'assigned']);

        return (string) DB::table('asset_assignments')->insertGetId(['tenant_id' => OFF_TENANT, 'asset_id' => $asset, 'employment_id' => $this->org['employment'], 'assigned_on' => '2024-01-02']);
    });
    $assetTask = $tasks['asset_return']['id'];
    $pending = off($this->boss, 'POST', "/offboarding-processes/{$id}/tasks/{$assetTask}/complete");
    $this->assertMatchesOpenApi($pending, 'post', '/offboarding-processes/{id}/tasks/{task_id}/complete', 422);
    expect($pending->json('error.code'))->toBe('assets_pending');
    // Quien no es responsable no ve la tarea.
    $this->assertMatchesOpenApi(off($this->employee, 'POST', "/offboarding-processes/{$id}/tasks/{$assetTask}/complete"), 'post', '/offboarding-processes/{id}/tasks/{task_id}/complete', 404);
    TenancyScope::runAs(OFF_TENANT, fn () => DB::table('asset_assignments')->where('id', $assignment)->update(['status' => 'returned', 'returned_on' => '2026-03-02']));
    $mine = off($this->boss, 'GET', '/me/offboarding-tasks');
    $this->assertMatchesOpenApi($mine, 'get', '/me/offboarding-tasks', 200);
    // El jefe tiene el traspaso de funciones y la devolución de activos.
    expect(array_column($mine->json('data'), 'id'))->toBe([$tasks['handover']['id'], $assetTask]);
    $done = off($this->boss, 'POST', "/offboarding-processes/{$id}/tasks/{$assetTask}/complete", ['notes' => 'Laptop recibida']);
    $this->assertMatchesOpenApi($done, 'post', '/offboarding-processes/{id}/tasks/{task_id}/complete', 200);
    $this->assertMatchesOpenApi(off($this->boss, 'POST', "/offboarding-processes/{$id}/tasks/{$assetTask}/complete"), 'post', '/offboarding-processes/{id}/tasks/{task_id}/complete', 409);

    // La liquidación se completa sola; una obligatoria no se omite; una opcional se omite con motivo.
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/tasks/{$tasks['settlement']['id']}/complete"), 'post', '/offboarding-processes/{id}/tasks/{task_id}/complete', 409);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/tasks/{$tasks['letter']['id']}/skip", ['reason' => 'x']), 'post', '/offboarding-processes/{id}/tasks/{task_id}/skip', 409);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/tasks/{$tasks['handover']['id']}/skip"), 'post', '/offboarding-processes/{id}/tasks/{task_id}/skip', 422);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/tasks/{$tasks['handover']['id']}/skip", ['reason' => 'Sin pendientes']), 'post', '/offboarding-processes/{id}/tasks/{task_id}/skip', 200);
    off($this->hr, 'POST', "/offboarding-processes/{$id}/tasks/{$tasks['letter']['id']}/complete")->assertOk();

    // OFF-2 · RN-OFF-06 · No se cierra con obligatorias pendientes, liquidación sin pagar ni documentos sin entregar.
    $early = off($this->hr, 'POST', "/offboarding-processes/{$id}/complete");
    $this->assertMatchesOpenApi($early, 'post', '/offboarding-processes/{id}/complete', 422);
    expect(array_column($early->json('error.details'), 'field'))->toBe(['tasks_pending', 'settlement_unpaid', 'documents_undelivered']);

    // OFF-4 · RN-OFF-02 · El día del cese se desactivan los accesos y queda el acceso de ex colaborador.
    $this->travelTo(CarbonImmutable::parse('2026-03-12 06:00:00'));
    Artisan::call('employments:apply-terminations');
    offDispatch();
    $user = TenancyScope::runAs(OFF_TENANT, fn () => DB::table('users')->where('id', $this->employee->id)->first(['status', 'alumni_access_until']));
    expect($user->status)->toBe('alumni')->and(substr((string) $user->alumni_access_until, 0, 10))->toBe('2027-03-12')
        ->and(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('user_roles')->where('user_id', $this->employee->id)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', '2026-03-12'))->count()))->toBe(0)
        ->and(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('audit_events')->where('action', 'user.to_alumni')->where('entity_id', $this->employee->id)->exists()))->toBeTrue();
    $alumni = User::query()->withoutGlobalScopes()->find($this->employee->id);
    expect($alumni->canSignIn())->toBeTrue();
    // El usuario cesado no opera como colaborador activo, ni en rutas sin permiso de rol.
    $blocked = off($alumni, 'GET', '/me/projects');
    expect($blocked->status())->toBe(403)->and($blocked->json('error.code'))->toBe('former_employee');
    expect(off($alumni, 'GET', '/offboarding-processes')->json('error.code'))->toBe('former_employee');
    $process = off($this->hr, 'GET', "/offboarding-processes/{$id}");
    expect($process->json('data.access_revoked_at'))->not->toBeNull()
        ->and(collect($process->json('data.tasks'))->firstWhere('task_kind', 'access_revoke')['status'])->toBe('done');

    // OFF-5 · Documentos de cese firmados: la tarea se completa sola y el proceso espera la liquidación.
    $certificate = offDocument($this->org['employment'], 'Certificado de trabajo');
    TenancyScope::runAs(OFF_TENANT, function () use ($certificate): void {
        DB::table('termination_documents')->insert(['tenant_id' => OFF_TENANT, 'employment_id' => $this->org['employment'], 'kind' => 'work_certificate',
            'document_id' => $certificate, 'title' => 'Certificado de trabajo', 'status' => 'signed', 'signed_at' => now()]);
        app(OutboxWriter::class)->record(DomainEventTypes::SETTLEMENT_DOCUMENTS_ISSUED, 'settlement', (string) Str::uuid(),
            ['settlement_id' => (string) Str::uuid(), 'employment_id' => $this->org['employment'], 'document_ids' => [$certificate]]);
    });
    off($this->hr, 'PUT', "/offboarding-processes/{$id}/exit-interview", ['conducted_at' => '2026-03-11T10:00:00-05:00', 'main_reason_code' => 'compensation'])->assertOk();
    offDispatch();
    $waiting = off($this->hr, 'GET', "/offboarding-processes/{$id}");
    expect($waiting->json('data.status'))->toBe('pending_settlement')
        ->and(collect($waiting->json('data.tasks'))->firstWhere('task_kind', 'termination_documents')['status'])->toBe('done')
        ->and(collect($waiting->json('data.tasks'))->firstWhere('task_kind', 'exit_interview')['status'])->toBe('done')
        ->and($waiting->json('data.termination_documents.0.status'))->toBe('signed');

    // El ex colaborador descarga sus documentos de cese durante el plazo.
    $former = off($alumni, 'GET', '/me/former-employee-documents');
    $this->assertMatchesOpenApi($former, 'get', '/me/former-employee-documents', 200);
    expect($former->json('meta.access_until'))->toBe('2027-03-12')->and(array_column($former->json('data'), 'kind'))->toBe(['work_certificate']);

    // OFF-5 · La tarea de liquidación se completa sola cuando la liquidación se paga; entonces se cierra.
    TenancyScope::runAs(OFF_TENANT, function () use ($termination): void {
        // La liquidación (M-LIQ) nació en borrador con el cese; aquí se simula su pago.
        $settlement = (string) DB::table('settlements')->where('employment_id', $this->org['employment'])->value('id');
        DB::table('settlements')->where('id', $settlement)->update(['status' => 'paid', 'paid_on' => '2026-03-12', 'termination_id' => $termination]);
        app(OutboxWriter::class)->record(DomainEventTypes::SETTLEMENT_PAID, 'settlement', $settlement,
            ['settlement_id' => $settlement, 'employment_id' => $this->org['employment'], 'paid_on' => '2026-03-12', 'on_time' => true]);
    });
    offDispatch();
    $paid = off($this->hr, 'GET', "/offboarding-processes/{$id}");
    expect(collect($paid->json('data.tasks'))->firstWhere('task_kind', 'settlement')['status'])->toBe('done')->and($paid->json('data.settlement.status'))->toBe('paid');
    $closed = off($this->hr, 'POST', "/offboarding-processes/{$id}/complete");
    $this->assertMatchesOpenApi($closed, 'post', '/offboarding-processes/{id}/complete', 200);
    expect($closed->json('data.status'))->toBe('completed')->and($closed->json('data.allowed_actions'))->toBe([])
        ->and(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::OFFBOARDING_COMPLETED)->count()))->toBe(1);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/cancel"), 'post', '/offboarding-processes/{id}/cancel', 409);
});

test('OFF-1 · RN-OFF-07 · RN-OFF-03 · un despido exige sus documentos y la justificación; un jefe que sale necesita sucesor', function (): void {
    [$id] = offTerminate($this, $this->org['employment'], $this->dismissal, '2026-03-20', 'Falta grave');
    $res = off($this->hr, 'POST', "/offboarding-processes/{$id}/start");
    $this->assertMatchesOpenApi($res, 'post', '/offboarding-processes/{id}/start', 422);
    expect(array_column($res->json('error.details'), 'field'))->toBe(['letter_missing', 'charge_letter_missing', 'dismissal_basis_missing']);

    // La justificación es del permiso sensible: el jefe no la registra.
    $this->assertMatchesOpenApi(off($this->boss, 'PATCH', "/offboarding-processes/{$id}", ['dismissal_justification' => 'x']), 'patch', '/offboarding-processes/{id}', 403);
    off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['letter_document_id' => offDocument($this->org['employment'], 'Carta de despido'),
        'charge_letter_document_id' => offDocument($this->org['employment'], 'Carta de imputación de cargos'), 'dismissal_justification' => 'Procedimiento con descargos el 10/03'])->assertOk();
    expect(off($this->hr, 'POST', "/offboarding-processes/{$id}/start")->json('data.status'))->toBe('in_progress');
    expect(off($this->boss, 'GET', "/offboarding-processes/{$id}")->json('data'))->not->toHaveKey('dismissal_justification');

    // Marta tiene a Juan a su cargo: su salida exige designar sucesor antes de planificar.
    [$bossProcess] = offTerminate($this, $this->org['bossEmployment'], $this->resignation, '2026-03-31');
    off($this->hr, 'PATCH', "/offboarding-processes/{$bossProcess}", ['letter_document_id' => offDocument($this->org['bossEmployment'], 'Renuncia')])->assertOk();
    $noSuccessor = off($this->hr, 'POST', "/offboarding-processes/{$bossProcess}/start");
    expect(array_column($noSuccessor->json('error.details'), 'field'))->toBe(['successor_missing']);
    $this->assertMatchesOpenApi(off($this->hr, 'PATCH', "/offboarding-processes/{$bossProcess}", ['successor_employment_id' => $this->org['bossEmployment']]), 'patch', '/offboarding-processes/{id}', 422);
    $successor = offEmployment();
    $withSuccessor = off($this->hr, 'PATCH', "/offboarding-processes/{$bossProcess}", ['successor_employment_id' => $successor]);
    expect($withSuccessor->json('data.successor_employment_id'))->toBe($successor);
    expect(off($this->hr, 'POST', "/offboarding-processes/{$bossProcess}/start")->json('data.status'))->toBe('in_progress');
});

test('OFF-1 · RN-OFF-08 · el proceso se cancela solo cuando el cese se revierte antes de su fecha', function (): void {
    [$id] = offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-20');
    off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['letter_document_id' => offDocument($this->org['employment'], 'Carta')])->assertOk();
    off($this->hr, 'POST', "/offboarding-processes/{$id}/start")->assertOk();
    $refused = off($this->hr, 'POST', "/offboarding-processes/{$id}/cancel");
    $this->assertMatchesOpenApi($refused, 'post', '/offboarding-processes/{id}/cancel', 409);

    off($this->admin, 'POST', "/employments/{$this->org['employment']}/cancel-termination", ['reason' => 'Se quedó con una contraoferta'])->assertOk();
    offDispatch();
    $process = off($this->hr, 'GET', "/offboarding-processes/{$id}");
    expect($process->json('data.status'))->toBe('cancelled')
        ->and(collect($process->json('data.tasks'))->pluck('status')->unique()->values()->all())->toBe(['skipped']);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-processes/{$id}/start"), 'post', '/offboarding-processes/{id}/start', 409);
});

test('OFF-2 · la plantilla publicada más específica según motivo y puesto genera las tareas', function (): void {
    $bad = off($this->hr, 'POST', '/offboarding-templates', ['name' => 'Sin tareas', 'tasks' => [['task_kind' => 'nada', 'assignee_kind' => 'hr']]]);
    $this->assertMatchesOpenApi($bad, 'post', '/offboarding-templates', 422);
    $generic = off($this->hr, 'POST', '/offboarding-templates', ['name' => 'Salida general', 'tasks' => [['task_kind' => 'letter', 'assignee_kind' => 'hr']]]);
    $this->assertMatchesOpenApi($generic, 'post', '/offboarding-templates', 201);
    $specific = off($this->hr, 'POST', '/offboarding-templates', ['name' => 'Renuncia', 'termination_category' => 'resignation', 'tasks' => [
        ['task_kind' => 'letter', 'assignee_kind' => 'hr', 'offset_days' => -2],
        ['task_kind' => 'asset_return', 'assignee_kind' => 'manager'],
        ['task_kind' => 'task', 'assignee_kind' => 'new_hire', 'title' => 'Dejar manual de funciones', 'is_required' => false],
    ]]);
    $tid = (string) $specific->json('data.id');
    foreach ([(string) $generic->json('data.id'), $tid] as $t) {
        $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-templates/{$t}/publish"), 'post', '/offboarding-templates/{id}/publish', 200);
    }
    $this->assertMatchesOpenApi(off($this->hr, 'PATCH', "/offboarding-templates/{$tid}", ['tasks' => [['task_kind' => 'letter', 'assignee_kind' => 'hr']]]), 'patch', '/offboarding-templates/{id}', 409);
    $this->assertMatchesOpenApi(off($this->hr, 'POST', "/offboarding-templates/{$tid}/publish"), 'post', '/offboarding-templates/{id}/publish', 409);
    $this->assertMatchesOpenApi(off($this->hr, 'GET', '/offboarding-templates'), 'get', '/offboarding-templates', 200);
    $this->assertMatchesOpenApi(off($this->employee, 'GET', '/offboarding-templates'), 'get', '/offboarding-templates', 403);

    [$id] = offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-20');
    off($this->hr, 'PATCH', "/offboarding-processes/{$id}", ['letter_document_id' => offDocument($this->org['employment'], 'Carta')])->assertOk();
    $start = off($this->hr, 'POST', "/offboarding-processes/{$id}/start");
    expect($start->json('data.template_id'))->toBe($tid)->and(array_column($start->json('data.tasks'), 'title'))->toContain('Dejar manual de funciones')
        ->and(collect($start->json('data.tasks'))->firstWhere('task_kind', 'task')['assignee_user_id'])->toBe($this->employee->id);
    // Quien sale completa su propia tarea.
    $own = collect($start->json('data.tasks'))->firstWhere('task_kind', 'task')['id'];
    expect(off($this->employee, 'POST', "/offboarding-processes/{$id}/tasks/{$own}/complete")->status())->toBe(200);
});

test('OFF-3 · entrevista confidencial con registro de acceso y motivos en la analítica de rotación', function (): void {
    [$id] = offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-20');
    $put = off($this->hr, 'PUT', "/offboarding-processes/{$id}/exit-interview", ['interviewer_user_id' => $this->hr->id, 'scheduled_at' => '2026-03-18T09:00:00-05:00',
        'main_reason_code' => 'growth', 'would_recommend' => 8, 'answers' => [['question' => '¿Volverías?', 'answer' => 'Sí']], 'notes' => 'Buen clima, poca línea de carrera']);
    $this->assertMatchesOpenApi($put, 'put', '/offboarding-processes/{id}/exit-interview', 200);
    $raw = TenancyScope::runAs(OFF_TENANT, fn () => DB::table('exit_interviews')->value('answers_enc'));
    expect($raw)->not->toContain('poca línea');
    $this->assertMatchesOpenApi(off($this->hr, 'PUT', "/offboarding-processes/{$id}/exit-interview", ['would_recommend' => 15]), 'put', '/offboarding-processes/{id}/exit-interview', 422);

    // Las notas solo las ve RRHH con permiso; el jefe no.
    $get = off($this->hr, 'GET', "/offboarding-processes/{$id}/exit-interview");
    $this->assertMatchesOpenApi($get, 'get', '/offboarding-processes/{id}/exit-interview', 200);
    expect($get->json('data.notes'))->toBe('Buen clima, poca línea de carrera')->and($get->json('data.answers.0.answer'))->toBe('Sí')
        ->and(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'ExitInterview')->where('user_id', $this->hr->id)->exists()))->toBeTrue();
    $this->assertMatchesOpenApi(off($this->boss, 'GET', "/offboarding-processes/{$id}/exit-interview"), 'get', '/offboarding-processes/{id}/exit-interview', 403);

    // Los motivos alimentan la rotación: RRHH los ve por motivo; el jefe, solo por tipo.
    $hr = off($this->hr, 'GET', '/offboarding-turnover-reasons?from=2026-01-01&to=2026-12-31');
    $this->assertMatchesOpenApi($hr, 'get', '/offboarding-turnover-reasons', 200);
    expect($hr->json('data.total'))->toBe(1)->and($hr->json('data.voluntary'))->toBe(1)->and($hr->json('data.by_category.0.category'))->toBe('resignation')
        ->and($hr->json('data.by_interview_reason.0.main_reason_code'))->toBe('growth');
    $boss = off($this->boss, 'GET', '/offboarding-turnover-reasons?from=2026-01-01&to=2026-12-31');
    expect($boss->json('data'))->not->toHaveKeys(['by_reason', 'by_interview_reason']);
    $this->assertMatchesOpenApi(off($this->hr, 'GET', '/offboarding-turnover-reasons?from=2026-12-31&to=2026-01-01'), 'get', '/offboarding-turnover-reasons', 422);
});

test('OFF-4 · quien sigue con otra relación conserva el acceso; con el módulo apagado los ceses igual desactivan accesos', function (): void {
    // Juan tiene una segunda relación activa en otra empresa del grupo.
    offEmployment($this->org['person']);
    offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-02');
    expect(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('users')->where('id', $this->employee->id)->value('status')))->toBe('active');

    IdentityFixtures::disableModule(OFF_TENANT, 'onboarding');
    $off = off($this->hr, 'GET', '/offboarding-processes');
    $this->assertMatchesOpenApi($off, 'get', '/offboarding-processes', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    off($this->hr, 'POST', "/employments/{$this->org['bossEmployment']}/terminate", ['termination_reason_id' => $this->resignation, 'termination_date' => '2026-03-02'])->assertOk();
    offDispatch();
    expect(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('users')->where('id', $this->boss->id)->value('status')))->toBe('alumni')
        ->and(TenancyScope::runAs(OFF_TENANT, fn () => DB::table('onboarding_processes')->where('employment_id', $this->org['bossEmployment'])->exists()))->toBeFalse();
});

test('OFF · aislamiento: otra organización no ve ni actúa sobre los procesos', function (): void {
    [$id] = offTerminate($this, $this->org['employment'], $this->resignation, '2026-03-20');
    foreach ([['GET', "/offboarding-processes/{$id}"], ['POST', "/offboarding-processes/{$id}/start"], ['GET', "/offboarding-processes/{$id}/exit-interview"]] as [$m, $p]) {
        expect(F::call($this->other, OFF_OTHER, $m, $p)->status())->toBe(404);
    }
    expect(F::call($this->other, OFF_OTHER, 'GET', '/offboarding-processes')->json('data'))->toBe([]);
});
