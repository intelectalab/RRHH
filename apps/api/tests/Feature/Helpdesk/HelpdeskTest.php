<?php

/**
 * HSD-1 · Catálogo de solicitudes con formulario, cola, prioridad y SLA por tipo.
 * HSD-2 · Estados solo por acciones; escalamiento y cierres automáticos.
 * HSD-3 · SLA configurable por prioridad con horario laboral, pausa al esperar al solicitante, aviso y escalamiento.
 * HSD-4 · Colas con agentes, turno rotativo, movimiento entre colas, respuestas predefinidas y carga por agente.
 * HSD-5 · HSD-6 · Base de conocimiento (categorías, preguntas frecuentes), buscador y artículos sugeridos.
 * HSD-7 · Satisfacción del solicitante, seguimiento y reportes sin lo confidencial.
 */

use App\Modules\Helpdesk\Application\HelpdeskSweeper;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\Site;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const HSD_TENANT = 'aaaaaaaa-0e53-4000-8000-0000000000d1';
const HSD_OTHER = 'bbbbbbbb-0e53-4000-8000-0000000000d2';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    // Lunes 16 de noviembre de 2026, 10:00 en Lima (sin feriados en la semana).
    $this->travelTo(CarbonImmutable::parse('2026-11-16 15:00:00', 'UTC'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    foreach ([HSD_TENANT => 'hsd-org', HSD_OTHER => 'hsd-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = hsdUser(HSD_TENANT, 'admin_empresa');
    $this->hr = hsdUser(HSD_TENANT, 'rrhh');
    $this->agentA = hsdUser(HSD_TENANT, 'payroll');
    $this->agentB = hsdUser(HSD_TENANT, 'payroll');
    $this->outsider = hsdUser(HSD_TENANT, 'payroll');
    $this->auditor = hsdUser(HSD_TENANT, 'auditor');
    $this->stranger = hsdUser(HSD_OTHER, 'admin_empresa');
    TenancyScope::runAs(HSD_TENANT, function (): void {
        $entity = LegalEntity::factory()->create(['legal_name' => 'Comercial Andina S.A.C.', 'tax_id' => '20999999922']);
        DB::table('legal_entity_regimes')->where('legal_entity_id', $entity->id)->update(['valid_from' => '2020-01-01']);
        $this->entity = $entity->id;
        $this->profile = JobProfile::factory()->create(['name' => 'Analista de compras'])->id;
        $this->unit = OrgUnit::factory()->create(['legal_entity_id' => $this->entity])->id;
        $this->site = Site::factory()->create(['legal_entity_id' => $this->entity])->id;
    });
    $options = hsdCall($this->admin, 'get', '/employment-options')->assertOk();
    $this->contract = collect($options->json('data.contract_types'))->firstWhere('code', 'indeterminado')['id'];
    $this->employee = hsdEmployee($this, 'Rosa', 'Quispe');
    $this->colleague = hsdEmployee($this, 'Luis', 'Huamán');
});

afterEach(fn () => TenancyScope::clear());

function hsdUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

function hsdEmployee(object $ctx, string $first, string $last): User
{
    $hire = hsdCall($ctx->admin, 'post', '/employments', [
        'person' => ['first_names' => $first, 'paternal_surname' => $last, 'document_type' => 'dni', 'document_number' => (string) random_int(10000000, 89999999),
            'birth_date' => '1990-05-04', 'personal_email' => strtolower($first).'@correo.pe'],
        'legal_entity_id' => $ctx->entity, 'hire_date' => '2025-03-10', 'job_profile_id' => $ctx->profile,
        'org_unit_id' => $ctx->unit, 'site_id' => $ctx->site, 'contract_type_id' => $ctx->contract,
    ])->assertCreated();
    $user = hsdUser(HSD_TENANT, 'empleado');
    TenancyScope::runAs(HSD_TENANT, fn () => DB::table('users')->where('id', $user->id)->update(['person_id' => (string) $hire->json('data.person_id')]));

    return $user->refresh();
}

/** @param array<string, mixed> $body */
function hsdCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    app(DataScope::class)->forget();

    return test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->json(strtoupper($method), '/api/v1'.$path, $body);
}

function hsdSweep(): array
{
    return TenancyScope::runAs(HSD_TENANT, fn () => app(HelpdeskSweeper::class)->run());
}

function hsdNotified(string $userId, string $category): int
{
    return TenancyScope::runAs(HSD_TENANT, fn () => DB::table('notifications')->where('recipient_user_id', $userId)->where('category', $category)->count());
}

function hsdLima(?string $iso): string
{
    return CarbonImmutable::parse((string) $iso)->setTimezone('America/Lima')->format('Y-m-d H:i');
}

/** Cola de planilla con turno rotativo, política de SLA y tipo de solicitud con formulario. */
function hsdSetup(object $ctx, bool $confidential = false): array
{
    $policy = hsdCall($ctx->hr, 'post', '/sla-policies', [
        'name' => 'Planilla', 'first_response_hours' => 4, 'resolution_hours' => 16, 'business_hours_only' => true, 'warn_before_pct' => 80,
        'targets' => [['priority' => 'high', 'first_response_hours' => 2, 'resolution_hours' => 8]],
    ])->assertCreated();
    $queue = hsdCall($ctx->hr, 'post', '/ticket-queues', [
        'name' => $confidential ? 'Casos reservados' : 'Planilla', 'assignment_mode' => 'round_robin', 'supervisor_user_id' => $ctx->hr->id,
        'is_confidential' => $confidential, 'member_user_ids' => [$ctx->agentA->id, $ctx->agentB->id],
    ])->assertCreated();
    $category = hsdCall($ctx->hr, 'post', '/ticket-categories', [
        'code' => $confidential ? 'reservado' : 'boleta', 'name' => $confidential ? 'Caso reservado' : 'Reclamo de boleta',
        'ticket_queue_id' => $queue->json('data.id'), 'sla_policy_id' => $policy->json('data.id'), 'default_priority' => 'normal',
        'form' => [
            ['key' => 'periodo', 'label' => 'Periodo', 'type' => 'select', 'options' => ['2026-10', '2026-11'], 'required' => true],
            ['key' => 'monto', 'label' => 'Monto observado', 'type' => 'number'],
        ],
    ])->assertCreated();

    return ['policy' => $policy, 'queue' => $queue, 'category' => (string) $category->json('data.id')];
}

test('HSD-1 · HSD-3 · HSD-4: el tipo define formulario, cola y SLA; la cola reparte por turno y el plazo corre en horario laboral', function (): void {
    $denied = hsdCall($this->employee, 'post', '/ticket-queues', ['name' => 'X'])->assertForbidden();
    $this->assertMatchesOpenApi($denied, 'post', '/ticket-queues', 403);
    $bad = hsdCall($this->hr, 'post', '/sla-policies', ['name' => 'Mal', 'first_response_hours' => 8, 'resolution_hours' => 4])->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/sla-policies', 422);

    $s = hsdSetup($this);
    $this->assertMatchesOpenApi($s['policy'], 'post', '/sla-policies', 201);
    $this->assertMatchesOpenApi($s['queue'], 'post', '/ticket-queues', 201);
    $queueId = (string) $s['queue']->json('data.id');
    expect($s['queue']->json('data.members'))->toHaveCount(2)->and($s['policy']->json('data.targets.0.priority'))->toBe('high');
    $dup = hsdCall($this->hr, 'post', '/ticket-queues', ['name' => 'Planilla'])->assertStatus(409);
    $this->assertMatchesOpenApi($dup, 'post', '/ticket-queues', 409);
    $this->assertMatchesOpenApi(hsdCall($this->hr, 'get', '/ticket-queues')->assertOk(), 'get', '/ticket-queues', 200);
    $this->assertMatchesOpenApi(hsdCall($this->hr, 'get', '/sla-policies')->assertOk(), 'get', '/sla-policies', 200);
    $editedPolicy = hsdCall($this->hr, 'patch', '/sla-policies/'.$s['policy']->json('data.id'), ['warn_before_pct' => 75])->assertOk();
    $this->assertMatchesOpenApi($editedPolicy, 'patch', '/sla-policies/{id}', 200);

    // El colaborador ve el formulario del tipo; los datos obligatorios e inválidos se validan en el servidor.
    $cat = collect(hsdCall($this->employee, 'get', '/ticket-categories')->json('data'))->firstWhere('id', $s['category']);
    expect($cat['form'])->toHaveCount(2)->and($cat['ticket_queue_id'])->toBe($queueId);
    $missing = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Descuento no reconocido'])->assertStatus(422);
    $this->assertMatchesOpenApi($missing, 'post', '/tickets', 422);
    hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Descuento', 'form_data' => ['periodo' => '2020-01']])->assertStatus(422);

    $first = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Descuento no reconocido',
        'form_data' => ['periodo' => '2026-10', 'monto' => '150.50']])->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/tickets', 201);
    $id = (string) $first->json('data.id');
    expect($first->json('data.queue_id'))->toBe($queueId)->and($first->json('data.priority'))->toBe('normal')
        ->and($first->json('data.status'))->toBe('new')->and($first->json('data.sla_state'))->toBe('on_track')
        ->and(collect($first->json('data.form_data'))->pluck('value')->all())->toBe(['2026-10', 150.5])
        // 4 h hábiles desde el lunes 10:00 → 14:00; 16 h hábiles (09:00–18:00) → martes 17:00.
        ->and(hsdLima($first->json('data.first_response_due_at')))->toBe('2026-11-16 14:00')
        ->and(hsdLima($first->json('data.resolution_due_at')))->toBe('2026-11-17 17:00');
    $assigned = [$first->json('data.assignee_user_id')];
    $second = hsdCall($this->colleague, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Otro descuento', 'form_data' => ['periodo' => '2026-11']])->assertCreated();
    $assigned[] = $second->json('data.assignee_user_id');
    expect($assigned)->toEqualCanonicalizing([$this->agentA->id, $this->agentB->id]);

    // El agente ve las solicitudes de su cola; un agente fuera de la cola y otra organización no.
    $agent = $first->json('data.assignee_user_id') === $this->agentA->id ? $this->agentA : $this->agentB;
    $queueList = hsdCall($agent, 'get', '/tickets?filter[queue_id]='.$queueId)->assertOk();
    $this->assertMatchesOpenApi($queueList, 'get', '/tickets', 200);
    expect(collect($queueList->json('data'))->pluck('id')->all())->toContain($id, (string) $second->json('data.id'));
    hsdCall($this->outsider, 'get', "/tickets/{$id}")->assertNotFound();
    hsdCall($this->stranger, 'get', "/tickets/{$id}")->assertNotFound();
    expect(collect(hsdCall($agent, 'get', '/inbox')->json('data.items'))->where('kind', 'ticket')->pluck('id')->all())->toContain($id);

    // Pedir información pausa el SLA; al responder el solicitante se reanuda y los plazos se corren lo pausado (2 h).
    $this->travel(1)->hours();
    $waiting = hsdCall($agent, 'post', "/tickets/{$id}/request-info", ['message' => 'Adjunta tu boleta de octubre.'])->assertOk();
    expect($waiting->json('data.sla_paused'))->toBeTrue()->and($waiting->json('data.sla_state'))->toBe('paused');
    $this->travel(2)->hours();
    $reply = hsdCall($this->employee, 'post', "/tickets/{$id}/messages", ['body' => 'Aquí está.'])->assertCreated();
    expect($reply->json('data.sla_paused'))->toBeFalse()->and(hsdLima($reply->json('data.resolution_due_at')))->toBe('2026-11-18 10:00');

    // RN-HSD-07 · nadie atiende su propia solicitud.
    $own = hsdCall($agent, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Mi propia boleta', 'form_data' => ['periodo' => '2026-11']])->assertCreated();
    expect($own->json('data.assignee_user_id'))->not->toBe($agent->id);

    // Mover de cola: solo con permiso de asignar; queda en el historial; sobre una solicitud cerrada es 409.
    $other = hsdCall($this->hr, 'post', '/ticket-queues', ['name' => 'Beneficios', 'member_user_ids' => [$this->outsider->id]])->assertCreated();
    $cant = hsdCall($agent, 'post', "/tickets/{$id}/move", ['ticket_queue_id' => $other->json('data.id')])->assertForbidden();
    $this->assertMatchesOpenApi($cant, 'post', '/tickets/{id}/move', 403);
    $moved = hsdCall($this->hr, 'post', "/tickets/{$id}/move", ['ticket_queue_id' => $other->json('data.id'), 'reason' => 'Es un tema de beneficios'])->assertOk();
    $this->assertMatchesOpenApi($moved, 'post', '/tickets/{id}/move', 200);
    expect($moved->json('data.queue_name'))->toBe('Beneficios')->and($moved->json('data.assignee_user_id'))->toBeNull()
        ->and(collect($moved->json('data.messages'))->pluck('event')->all())->toContain('queue_changed');
    hsdCall($this->outsider, 'get', "/tickets/{$id}")->assertOk();
    hsdCall($this->hr, 'post', "/tickets/{$id}/move", [])->assertStatus(422);

    // Respuestas predefinidas: el agente ve las generales y las de su cola.
    $tpl = hsdCall($this->hr, 'post', '/ticket-response-templates', ['name' => 'Pedir boleta', 'body' => 'Por favor adjunta tu boleta.', 'ticket_queue_id' => $queueId])->assertCreated();
    $this->assertMatchesOpenApi($tpl, 'post', '/ticket-response-templates', 201);
    $tpls = hsdCall($agent, 'get', '/ticket-response-templates')->assertOk();
    $this->assertMatchesOpenApi($tpls, 'get', '/ticket-response-templates', 200);
    expect(collect($tpls->json('data'))->pluck('name')->all())->toBe(['Pedir boleta']);
    expect(hsdCall($this->outsider, 'get', '/ticket-response-templates')->json('data'))->toBe([]);
    $tplEdit = hsdCall($this->hr, 'patch', '/ticket-response-templates/'.$tpl->json('data.id'), ['status' => 'archived'])->assertOk();
    $this->assertMatchesOpenApi($tplEdit, 'patch', '/ticket-response-templates/{id}', 200);

    $qEdit = hsdCall($this->hr, 'patch', "/ticket-queues/{$queueId}", ['member_user_ids' => [$this->agentA->id]])->assertOk();
    $this->assertMatchesOpenApi($qEdit, 'patch', '/ticket-queues/{id}', 200);
    expect($qEdit->json('data.members'))->toHaveCount(1);
    $load = hsdCall($this->hr, 'get', '/helpdesk/workload')->assertOk();
    $this->assertMatchesOpenApi($load, 'get', '/helpdesk/workload', 200);
    hsdCall($agent, 'get', '/helpdesk/workload')->assertForbidden();
    expect(TenancyScope::runAs(HSD_TENANT, fn () => DB::table('audit_events')->where('entity_id', $queueId)->count()))->toBeGreaterThanOrEqual(2);
});

test('HSD-2 · HSD-3: aviso antes del vencimiento, escalamiento al supervisor y cierre automático por días hábiles', function (): void {
    $s = hsdSetup($this);
    $t = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Urgente: no me pagaron', 'form_data' => ['periodo' => '2026-11']])->assertCreated();
    $id = (string) $t->json('data.id');
    $assignee = (string) $t->json('data.assignee_user_id');
    $high = hsdCall($this->hr, 'patch', "/tickets/{$id}", ['priority' => 'high'])->assertOk();
    expect(hsdLima($high->json('data.first_response_due_at')))->toBe('2026-11-16 12:00');

    // 80 % de 2 h = 96 min → aviso una sola vez al responsable y al supervisor.
    $this->travel(100)->minutes();
    expect(hsdSweep()['warned'])->toBe(1)->and(hsdSweep()['warned'])->toBe(0);
    expect(hsdNotified($assignee, 'tickets.sla_warning'))->toBe(1)->and(hsdNotified($this->hr->id, 'tickets.sla_warning'))->toBe(1);
    expect(hsdCall($this->hr, 'get', "/tickets/{$id}")->json('data.sla_state'))->toBe('at_risk');

    $this->travel(30)->minutes();
    expect(hsdSweep()['breached'])->toBe(1);
    $late = hsdCall($this->hr, 'get', "/tickets/{$id}")->assertOk();
    expect($late->json('data.first_response_breached'))->toBeTrue()->and($late->json('data.escalated_at'))->not->toBeNull()
        ->and($late->json('data.sla_state'))->toBe('breached')
        ->and(collect($late->json('data.messages'))->pluck('event')->all())->toContain('escalated');
    expect(hsdNotified($this->hr->id, 'tickets.sla_breached'))->toBe(1)
        ->and(TenancyScope::runAs(HSD_TENANT, fn () => DB::table('outbox_events')->where('aggregate_id', $id)->where('event_type', 'ticket.sla_breached.v1')->count()))->toBe(1);
    $breached = hsdCall($this->hr, 'get', '/tickets?filter[sla]=breached')->assertOk();
    expect(collect($breached->json('data'))->pluck('id')->all())->toBe([$id]);
    // El colaborador no ve la nota interna del escalamiento.
    expect(collect(hsdCall($this->employee, 'get', "/tickets/{$id}")->json('data.messages'))->pluck('event')->all())->not->toContain('escalated');

    // Resuelta y sin respuesta del solicitante: se cierra sola a los días hábiles del parámetro y se pide la valoración.
    hsdCall($this->hr, 'post', "/tickets/{$id}/resolve", ['message' => 'Se pagará mañana.'])->assertOk();
    $this->travel(1)->days();
    expect(hsdSweep()['closed'])->toBe(0);
    $this->travel(6)->days();
    expect(hsdSweep()['closed'])->toBe(1);
    $closed = hsdCall($this->employee, 'get', "/tickets/{$id}")->assertOk();
    expect($closed->json('data.status'))->toBe('closed')->and($closed->json('data.can_rate'))->toBeTrue();
    expect(hsdNotified($this->employee->id, 'tickets.auto_closed'))->toBe(1)->and(hsdNotified($this->employee->id, 'tickets.satisfaction'))->toBe(1);
    $reopen = hsdCall($this->hr, 'post', "/tickets/{$id}/resolve")->assertStatus(409);
    expect($reopen->json('error.code'))->toBe('invalid_transition');
});

test('HSD-5 · HSD-6: categorías de conocimiento, preguntas frecuentes, sugerencias al escribir y artículo usado en la respuesta', function (): void {
    $s = hsdSetup($this);
    $kb = hsdCall($this->hr, 'post', '/kb-categories', ['name' => 'Planilla y pagos', 'description' => 'Boletas, descuentos y pagos'])->assertCreated();
    $this->assertMatchesOpenApi($kb, 'post', '/kb-categories', 201);
    $dup = hsdCall($this->hr, 'post', '/kb-categories', ['name' => 'Planilla y pagos'])->assertStatus(409);
    $this->assertMatchesOpenApi($dup, 'post', '/kb-categories', 409);
    hsdCall($this->employee, 'post', '/kb-categories', ['name' => 'X'])->assertForbidden();
    $this->assertMatchesOpenApi(hsdCall($this->hr, 'get', '/kb-categories')->assertOk(), 'get', '/kb-categories', 200);

    $faq = hsdCall($this->hr, 'post', '/help/org-articles', ['title' => '¿Por qué tengo un descuento en mi boleta?', 'body' => 'Los descuentos de la boleta pueden ser por tardanzas o préstamos.',
        'owner_user_id' => $this->hr->id, 'kind' => 'faq', 'category_id' => $kb->json('data.id')])->assertCreated();
    expect($faq->json('data.kind'))->toBe('faq');
    $faqId = (string) $faq->json('data.id');
    hsdCall($this->hr, 'post', "/help/org-articles/{$faqId}/publish")->assertOk();
    $forManagers = hsdCall($this->hr, 'post', '/help/org-articles', ['title' => 'Descuentos para jefes', 'body' => 'Solo jefes: descuento de boleta.',
        'owner_user_id' => $this->hr->id, 'audience' => ['roles' => ['manager']]])->assertCreated();
    hsdCall($this->hr, 'post', '/help/org-articles/'.$forManagers->json('data.id').'/publish')->assertOk();
    hsdCall($this->hr, 'post', '/help/org-articles', ['title' => 'X', 'body' => 'Y', 'owner_user_id' => $this->hr->id, 'kind' => 'otro'])->assertStatus(422);

    // Al escribir el asunto se sugieren solo artículos que el solicitante puede ver (tildes y mayúsculas no importan).
    $sug = hsdCall($this->employee, 'get', '/helpdesk/suggestions?subject='.urlencode('DESCUENTO en mi boleta'))->assertOk();
    $this->assertMatchesOpenApi($sug, 'get', '/helpdesk/suggestions', 200);
    expect(collect($sug->json('data'))->pluck('id')->all())->toBe([$faqId]);
    expect($sug->json('data.0.category_name'))->toBe('Planilla y pagos')->and($sug->json('data.0.kind'))->toBe('faq');
    $this->assertMatchesOpenApi(hsdCall($this->employee, 'get', '/helpdesk/suggestions')->assertStatus(422), 'get', '/helpdesk/suggestions', 422);
    $search = hsdCall($this->employee, 'get', '/helpdesk/knowledge?q=prestamos&category_id='.$kb->json('data.id'))->assertOk();
    $this->assertMatchesOpenApi($search, 'get', '/helpdesk/knowledge', 200);
    expect(collect($search->json('data'))->pluck('id')->all())->toBe([$faqId]);

    $t = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Descuento en mi boleta',
        'form_data' => ['periodo' => '2026-11'], 'suggested_article_ids' => [$faqId]])->assertCreated();
    $id = (string) $t->json('data.id');
    $agent = $t->json('data.assignee_user_id') === $this->agentA->id ? $this->agentA : $this->agentB;

    // El agente busca con la audiencia del solicitante e inserta el artículo en su respuesta.
    $forReq = hsdCall($agent, 'get', "/helpdesk/knowledge?q=descuento&for_ticket_id={$id}")->assertOk();
    expect(collect($forReq->json('data'))->pluck('id')->all())->toBe([$faqId]);
    $answer = hsdCall($agent, 'post', "/tickets/{$id}/messages", ['body' => 'Revisa esta respuesta.', 'kb_article_id' => $faqId])->assertCreated();
    $this->assertMatchesOpenApi($answer, 'post', '/tickets/{id}/messages', 201);
    $msg = collect($answer->json('data.messages'))->last();
    expect($msg['kb_article_id'])->toBe($faqId)->and($msg['body'])->toContain('¿Por qué tengo un descuento en mi boleta?');
    expect(collect($answer->json('data.articles'))->firstWhere('id', $faqId)['kind'])->toBe('used_in_resolution');

    $notVisible = hsdCall($agent, 'post', "/tickets/{$id}/articles", ['kb_article_ids' => [$forManagers->json('data.id')]])->assertStatus(422);
    $this->assertMatchesOpenApi($notVisible, 'post', '/tickets/{id}/articles', 422);
    $linked = hsdCall($this->hr, 'post', "/tickets/{$id}/articles", ['kb_article_ids' => [$faqId]])->assertCreated();
    $this->assertMatchesOpenApi($linked, 'post', '/tickets/{id}/articles', 201);
    $ownLink = hsdCall($this->employee, 'post', "/tickets/{$id}/articles", ['kb_article_ids' => [$faqId]])->assertForbidden();
    $this->assertMatchesOpenApi($ownLink, 'post', '/tickets/{id}/articles', 403);

    $kbEdit = hsdCall($this->hr, 'patch', '/kb-categories/'.$kb->json('data.id'), ['status' => 'archived'])->assertOk();
    $this->assertMatchesOpenApi($kbEdit, 'patch', '/kb-categories/{id}', 200);
    hsdCall($this->stranger, 'patch', '/kb-categories/'.$kb->json('data.id'), ['name' => 'Otra'])->assertNotFound();
});

test('HSD-7 · RN-HSD-05: valoración única del solicitante, seguimiento de una cerrada y reporte sin lo confidencial', function (): void {
    $s = hsdSetup($this);
    $reserved = hsdSetup($this, true);
    $t = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Descuento', 'form_data' => ['periodo' => '2026-11']])->assertCreated();
    $id = (string) $t->json('data.id');
    $secret = hsdCall($this->colleague, 'post', '/tickets', ['category_id' => $reserved['category'], 'subject' => 'Caso reservado', 'form_data' => ['periodo' => '2026-11']])->assertCreated();
    $secretId = (string) $secret->json('data.id');
    expect($secret->json('data.is_confidential'))->toBeTrue();
    // La cola reservada solo la ven el solicitante, el responsable y sus agentes: RRHH fuera de la cola no la ve.
    hsdCall($this->hr, 'get', "/tickets/{$secretId}")->assertNotFound();
    hsdCall((string) $secret->json('data.assignee_user_id') === $this->agentA->id ? $this->agentA : $this->agentB, 'get', "/tickets/{$secretId}")->assertOk();

    $early = hsdCall($this->employee, 'post', "/tickets/{$id}/rate", ['rating' => 5])->assertStatus(409);
    $this->assertMatchesOpenApi($early, 'post', '/tickets/{id}/rate', 409);
    $this->travel(3)->hours();
    hsdCall($this->hr, 'post', "/tickets/{$id}/resolve", ['message' => 'Corregido.'])->assertOk();
    hsdCall($this->employee, 'post', "/tickets/{$id}/close")->assertOk();
    hsdCall($this->colleague, 'post', "/tickets/{$id}/rate", ['rating' => 5])->assertNotFound();
    hsdCall($this->employee, 'post', "/tickets/{$id}/rate", ['rating' => 9])->assertStatus(422);
    $rated = hsdCall($this->employee, 'post', "/tickets/{$id}/rate", ['rating' => 4, 'comment' => 'Rápido y claro'])->assertOk();
    $this->assertMatchesOpenApi($rated, 'post', '/tickets/{id}/rate', 200);
    expect($rated->json('data.satisfaction_rating'))->toBe(4)->and($rated->json('data.can_rate'))->toBeFalse()->and($rated->json('data.can_follow_up'))->toBeTrue();
    hsdCall($this->employee, 'post', "/tickets/{$id}/rate", ['rating' => 1])->assertStatus(409);
    hsdCall($this->stranger, 'post', "/tickets/{$id}/rate", ['rating' => 1])->assertNotFound();

    // Seguimiento: una nueva solicitud enlazada a la cerrada (solo de las propias).
    $follow = hsdCall($this->employee, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Sigue el descuento', 'form_data' => ['periodo' => '2026-11'], 'parent_ticket_id' => $id])->assertCreated();
    expect($follow->json('data.parent_number'))->toBe($t->json('data.number'));
    hsdCall($this->colleague, 'post', '/tickets', ['category_id' => $s['category'], 'subject' => 'Ajena', 'form_data' => ['periodo' => '2026-11'], 'parent_ticket_id' => $id])->assertStatus(422);
    expect(collect(hsdCall($this->employee, 'get', "/tickets/{$id}")->json('data.follow_ups'))->pluck('id')->all())->toBe([$follow->json('data.id')]);

    $report = hsdCall($this->hr, 'get', '/helpdesk/report?from=2026-11-01&to=2026-11-30')->assertOk();
    $this->assertMatchesOpenApi($report, 'get', '/helpdesk/report', 200);
    expect($report->json('data.total'))->toBe(2)
        ->and($report->json('data.satisfaction_count'))->toBe(1)
        ->and((float) $report->json('data.satisfaction_avg'))->toBe(4.0)
        ->and((float) $report->json('data.satisfaction_response_rate'))->toBe(100.0)
        ->and(collect($report->json('data.by_queue'))->pluck('name')->all())->not->toContain('Casos reservados');
    $this->assertMatchesOpenApi(hsdCall($this->hr, 'get', '/helpdesk/report?from=2026-11-30&to=2026-11-01')->assertStatus(422), 'get', '/helpdesk/report', 422);
    $agentReport = hsdCall($this->agentA, 'get', '/helpdesk/report')->assertForbidden();
    $this->assertMatchesOpenApi($agentReport, 'get', '/helpdesk/report', 403);
    hsdCall($this->auditor, 'get', '/helpdesk/report')->assertOk();

    // Sin el módulo helpdesk, las rutas propias de la mesa de ayuda responden 403 module_not_enabled; las solicitudes básicas siguen.
    IdentityFixtures::disableModule(HSD_TENANT, 'helpdesk');
    foreach ([['get', '/ticket-queues'], ['get', '/sla-policies'], ['get', '/helpdesk/report'], ['get', '/helpdesk/suggestions?subject=boleta'], ['post', "/tickets/{$id}/rate"]] as [$m, $p]) {
        $off = hsdCall($this->hr, $m, $p, ['rating' => 3])->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
    }
    $this->assertMatchesOpenApi($off, 'post', '/tickets/{id}/rate', 403);
    hsdCall($this->employee, 'get', '/tickets')->assertOk();
});
