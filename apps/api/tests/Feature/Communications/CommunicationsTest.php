<?php

/**
 * CIN-1 a CIN-4 · Comunicación interna: publicaciones con revisión, programación y vigencia; segmento resuelto al
 * consultar; lectura obligatoria con pendientes, seguimiento, recordatorios y evidencia; versión nueva; cumpleaños y
 * aniversarios según la privacidad; eventos con inscripción en el calendario de RRHH.
 *
 * «Hoy» es el jueves 10 de diciembre de 2026. Marta (jefa) y Juan (su reporte) trabajan en Operaciones (Sede Lima).
 */

use App\Modules\Communications\Infrastructure\Subscribers\NotifyAnnouncementAudience;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const CIN_TENANT = 'aaaaaaaa-c1a0-4000-8000-00000000000a';
const CIN_OTHER = 'bbbbbbbb-c1a0-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(CIN_TENANT, 'cin-org');
    F::tenant(CIN_OTHER, 'cin-otra');
    $this->org = F::organization(CIN_TENANT);
    $this->hr = F::user(CIN_TENANT, 'rrhh');
    $this->hr2 = F::user(CIN_TENANT, 'rrhh');
    $this->boss = F::user(CIN_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(CIN_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
    $this->bossEmp = $this->org['bossEmployment'];
    TenancyScope::runAs(CIN_TENANT, function (): void {
        $this->unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        $this->sales = (string) DB::table('org_units')->insertGetId(['tenant_id' => CIN_TENANT, 'code' => 'VEN', 'name' => 'Ventas']);
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function cin($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Entrega al suscriptor de avisos los eventos de publicación pendientes. */
function cinDeliver(): void
{
    TenancyScope::runAs(CIN_TENANT, function (): void {
        foreach (OutboxEvent::query()->whereIn('event_type', [DomainEventTypes::ANNOUNCEMENT_PUBLISHED, DomainEventTypes::COMPANY_EVENT_CANCELLED])->get() as $e) {
            app(NotifyAnnouncementAudience::class)->handle($e);
        }
        OutboxEvent::query()->whereIn('event_type', [DomainEventTypes::ANNOUNCEMENT_PUBLISHED, DomainEventTypes::COMPANY_EVENT_CANCELLED])->delete();
    });
}

function cinNotifications(string $userId, string $category): int
{
    return TenancyScope::runAs(CIN_TENANT, fn (): int => DB::table('notifications')->where('recipient_user_id', $userId)->where('category', $category)->count());
}

test('CIN-1 · una publicación programada sale sola en su fecha y la vencida pasa al archivo', function (): void {
    $draft = cin($this->hr, 'POST', '/announcements', ['title' => 'Mantenimiento de planta', 'body' => 'El sábado no hay ingreso a planta.', 'kind' => 'news',
        'audience' => [['org_unit_id' => $this->unit]], 'publish_at' => '2026-12-12T08:00:00-05:00', 'expires_at' => '2026-12-20T00:00:00-05:00', 'channels' => ['in_app', 'email']]);
    $draft->assertCreated();
    $this->assertMatchesOpenApi($draft, 'post', '/announcements', 201);
    $id = $draft->json('data.id');
    expect($draft->json('data.status'))->toBe('draft')->and($draft->json('data.allowed_actions'))->toContain('publish');

    // Juan no ve un borrador.
    expect(cin($this->employee, 'GET', "/announcements/{$id}")->status())->toBe(404);

    $scheduled = cin($this->hr, 'POST', "/announcements/{$id}/publish");
    $this->assertMatchesOpenApi($scheduled, 'post', '/announcements/{id}/publish', 200);
    expect($scheduled->json('data.status'))->toBe('scheduled');
    expect(cin($this->employee, 'GET', '/me/announcements')->json('data'))->toBe([]);

    // Llega la fecha: la tarea la publica sola y avisa al segmento.
    $this->travelTo(CarbonImmutable::parse('2026-12-12 08:05:00', 'America/Lima'));
    Artisan::call('announcements:run', ['task' => 'due']);
    cinDeliver();
    $feed = cin($this->employee, 'GET', '/me/announcements');
    $this->assertMatchesOpenApi($feed, 'get', '/me/announcements', 200);
    expect(collect($feed->json('data'))->pluck('id')->all())->toBe([$id])
        ->and($feed->json('data.0.status'))->toBe('published')->and($feed->json('data.0.audience_size'))->toBe(2);
    expect(cinNotifications((string) $this->employee->id, 'announcements.published_email'))->toBe(1);

    // Vence: pasa al archivo y deja de mostrarse en el muro.
    $this->travelTo(CarbonImmutable::parse('2026-12-20 00:10:00', 'America/Lima'));
    Artisan::call('announcements:run', ['task' => 'due']);
    expect(cin($this->hr, 'GET', "/announcements/{$id}")->json('data.status'))->toBe('archived')
        ->and(cin($this->employee, 'GET', '/me/announcements')->json('data'))->toBe([]);

    // Archivada no admite más acciones (regla 3).
    $again = cin($this->hr, 'POST', "/announcements/{$id}/publish");
    $this->assertMatchesOpenApi($again, 'post', '/announcements/{id}/publish', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
});

test('CIN-1 · RN-CIN-05 · la publicación del jefe a su equipo pasa por revisión y nadie aprueba lo propio', function (): void {
    $preview = cin($this->boss, 'POST', '/announcement-audience/preview', []);
    $this->assertMatchesOpenApi($preview, 'post', '/announcement-audience/preview', 200);
    expect($preview->json('data'))->toMatchArray(['audience_size' => 1, 'team_only' => true]);

    $created = cin($this->boss, 'POST', '/team-announcements', ['title' => 'Turno del viernes', 'body' => 'Entramos a las 7:00.', 'audience_all' => true]);
    $this->assertMatchesOpenApi($created, 'post', '/team-announcements', 201);
    $id = $created->json('data.id');
    // El segmento es siempre su equipo, aunque pida «todos».
    expect($created->json('data.team_only'))->toBeTrue()->and($created->json('data.audience_all'))->toBeFalse()
        ->and($created->json('data.audience.0.manager_employment_id'))->toBe($this->bossEmp);

    $edit = cin($this->boss, 'PATCH', "/team-announcements/{$id}", ['title' => 'Turno del viernes 11']);
    $this->assertMatchesOpenApi($edit, 'patch', '/team-announcements/{id}', 200);

    // El jefe no puede publicar directo (no tiene el permiso).
    expect(cin($this->boss, 'POST', "/announcements/{$id}/publish")->status())->toBe(403);
    $submitted = cin($this->boss, 'POST', "/announcements/{$id}/submit");
    $this->assertMatchesOpenApi($submitted, 'post', '/announcements/{id}/submit', 200);
    expect($submitted->json('data.status'))->toBe('in_review');
    expect(cin($this->employee, 'GET', "/announcements/{$id}")->status())->toBe(404);

    // RRHH la devuelve con motivo; el jefe la corrige y la vuelve a enviar; otra persona la aprueba.
    $returned = cin($this->hr, 'POST', "/announcements/{$id}/return", ['reason' => 'Falta indicar la sede']);
    $this->assertMatchesOpenApi($returned, 'post', '/announcements/{id}/return', 200);
    expect($returned->json('data.status'))->toBe('draft')->and($returned->json('data.review_comment'))->toBe('Falta indicar la sede');
    cin($this->boss, 'PATCH', "/team-announcements/{$id}", ['body' => 'Entramos a las 7:00 en Sede Lima.'])->assertOk();
    cin($this->boss, 'POST', "/announcements/{$id}/submit")->assertOk();
    $approved = cin($this->hr, 'POST', "/announcements/{$id}/approve", ['comment' => 'Listo']);
    $this->assertMatchesOpenApi($approved, 'post', '/announcements/{id}/approve', 200);
    expect($approved->json('data.status'))->toBe('published');
    expect(cin($this->employee, 'GET', "/announcements/{$id}")->json('data.title'))->toBe('Turno del viernes 11');

    // Aprobar de nuevo no procede (409); RRHH no aprueba lo que ella misma redactó.
    $again = cin($this->hr, 'POST', "/announcements/{$id}/approve");
    $this->assertMatchesOpenApi($again, 'post', '/announcements/{id}/approve', 409);
    $own = cin($this->hr, 'POST', '/announcements', ['title' => 'Propia', 'body' => 'x', 'audience_all' => true])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$own}/submit")->assertOk();
    expect(cin($this->hr, 'POST', "/announcements/{$own}/approve")->json('error.code'))->toBe('self_approval_not_allowed');
    expect(cin($this->hr2, 'POST', "/announcements/{$own}/approve")->json('data.status'))->toBe('published');
});

test('CIN-2 · cada colaborador ve solo lo dirigido a su segmento, calculado con sus datos vigentes', function (): void {
    $sales = cin($this->hr, 'POST', '/announcements', ['title' => 'Metas de ventas', 'body' => 'Nuevas metas.', 'audience' => [['org_unit_id' => $this->sales]]]);
    $salesId = $sales->json('data.id');
    // El autor ve el tamaño antes de publicar: nadie está hoy en Ventas.
    expect(cin($this->hr, 'POST', '/announcement-audience/preview', ['audience' => [['org_unit_id' => $this->sales]]])->json('data.audience_size'))->toBe(0)
        ->and(cin($this->hr, 'POST', '/announcement-audience/preview', ['audience' => [['org_unit_id' => $this->unit]]])->json('data.audience_size'))->toBe(2)
        ->and(cin($this->hr, 'POST', '/announcement-audience/preview', ['audience' => [['employment_id' => $this->emp]]])->json('data.audience_size'))->toBe(1);
    cin($this->hr, 'POST', "/announcements/{$salesId}/publish")->assertOk();
    $ops = cin($this->hr, 'POST', '/announcements', ['title' => 'Operaciones', 'body' => 'Para planta.', 'audience' => [['org_unit_id' => $this->unit, 'site_id' => $this->org['site']]]])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$ops}/publish")->assertOk();

    expect(collect(cin($this->employee, 'GET', '/me/announcements')->json('data'))->pluck('id')->all())->toBe([$ops])
        ->and(cin($this->employee, 'GET', "/announcements/{$salesId}")->status())->toBe(404);

    // RN-CIN-03 · Juan se traslada a Ventas: desde hoy ve lo de Ventas (vigente) y deja de ver lo de Operaciones.
    TenancyScope::runAs(CIN_TENANT, function (): void {
        DB::table('employment_assignments')->where('employment_id', $this->emp)->update(['valid_to' => '2026-12-09']);
        DB::table('employment_assignments')->insert(['tenant_id' => CIN_TENANT, 'employment_id' => $this->emp, 'job_profile_id' => DB::table('job_profiles')->value('id'),
            'org_unit_id' => $this->sales, 'site_id' => $this->org['site'], 'manager_employment_id' => $this->bossEmp, 'valid_from' => '2026-12-10']);
    });
    expect(collect(cin($this->employee, 'GET', '/me/announcements')->json('data'))->pluck('id')->all())->toBe([$salesId]);
    // Su jefa sigue en Operaciones y no ve lo de Ventas.
    expect(cin($this->boss, 'GET', "/announcements/{$salesId}")->status())->toBe(404);
});

test('CIN-3 · el comunicado obligatorio queda en pendientes hasta confirmarse y el reporte se exporta como evidencia', function (): void {
    $id = cin($this->hr, 'POST', '/announcements', ['title' => 'Reglamento interno 2027', 'body' => 'Lee el reglamento adjunto.', 'kind' => 'policy',
        'requires_read_confirmation' => true, 'audience_all' => true])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$id}/publish")->assertOk();
    cinDeliver();
    expect(cinNotifications((string) $this->employee->id, 'announcements.ack_required'))->toBe(1);
    expect(TenancyScope::runAs(CIN_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::POLICY_PUBLISHED)->count()))->toBe(1);

    // Pendientes de Juan y de su jefa.
    $inbox = cin($this->employee, 'GET', '/inbox');
    expect(collect($inbox->json('data.items'))->where('kind', 'announcement')->pluck('id')->all())->toBe([$id]);

    $read = cin($this->employee, 'POST', "/announcements/{$id}/read");
    $this->assertMatchesOpenApi($read, 'post', '/announcements/{id}/read', 200);
    expect($read->json('data.my_read_at'))->not->toBeNull()->and($read->json('data.allowed_actions'))->toContain('acknowledge');
    $ack = cin($this->employee, 'POST', "/announcements/{$id}/acknowledge", ['via' => 'mobile']);
    $this->assertMatchesOpenApi($ack, 'post', '/announcements/{id}/acknowledge', 200);
    expect($ack->json('data.my_confirmed_at'))->toBe('2026-12-10T10:00:00+00:00');
    expect(collect(cin($this->employee, 'GET', '/inbox')->json('data.items'))->where('kind', 'announcement')->all())->toBe([]);

    // Marta firma el cargo en físico; RRHH lo registra. Una segunda vez no procede.
    $paper = cin($this->hr, 'POST', "/announcements/{$id}/acknowledgements", ['employment_id' => $this->bossEmp, 'via' => 'paper']);
    $this->assertMatchesOpenApi($paper, 'post', '/announcements/{id}/acknowledgements', 201);
    $twice = cin($this->hr, 'POST', "/announcements/{$id}/acknowledgements", ['employment_id' => $this->bossEmp, 'via' => 'paper']);
    $this->assertMatchesOpenApi($twice, 'post', '/announcements/{id}/acknowledgements', 409);
    expect(cin($this->hr, 'POST', "/announcements/{$id}/acknowledgements", ['employment_id' => $this->bossEmp, 'via' => 'fax'])->status())->toBe(422);

    $reads = cin($this->hr, 'GET', "/announcements/{$id}/reads");
    $this->assertMatchesOpenApi($reads, 'get', '/announcements/{id}/reads', 200);
    expect($reads->json('meta.summary'))->toMatchArray(['recipients' => 2, 'confirmed' => 2, 'pending' => 0])
        ->and(collect($reads->json('data'))->pluck('via')->sort()->values()->all())->toBe(['mobile', 'paper']);
    // El jefe y el colaborador no ven el seguimiento por persona.
    expect(cin($this->employee, 'GET', "/announcements/{$id}/reads")->status())->toBe(403);

    $export = cin($this->hr, 'POST', '/exports', ['resource' => 'announcement_reads', 'format' => 'csv', 'filters' => ['post_id' => $id]]);
    $csv = (string) cin($this->hr, 'GET', '/exports/'.$export->json('data.id').'/download')->assertOk()->getContent();
    expect($csv)->toContain('Reglamento interno 2027')->toContain('Físico con cargo')->toContain('Celular');
});

test('CIN-3 · RN-CIN-07 · sin confirmación se recuerda al destinatario y luego a su jefe, una sola vez', function (): void {
    $id = cin($this->hr, 'POST', '/announcements', ['title' => 'Política de seguridad', 'body' => 'Confirmar lectura.', 'requires_read_confirmation' => true,
        'audience' => [['employment_id' => $this->emp]]])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$id}/publish")->assertOk();

    $manual = cin($this->hr, 'POST', "/announcements/{$id}/remind");
    $this->assertMatchesOpenApi($manual, 'post', '/announcements/{id}/remind', 200);
    expect($manual->json('data.sent'))->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:10:00'));
    Artisan::call('announcements:run', ['task' => 'reminders']);
    Artisan::call('announcements:run', ['task' => 'reminders']);
    expect(cinNotifications((string) $this->employee->id, 'announcements.ack_reminder'))->toBe(2)
        ->and(cinNotifications((string) $this->boss->id, 'announcements.ack_escalated'))->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-19 09:10:00'));
    Artisan::call('announcements:run', ['task' => 'reminders']);
    Artisan::call('announcements:run', ['task' => 'reminders']);
    expect(cinNotifications((string) $this->boss->id, 'announcements.ack_escalated'))->toBe(1);
});

test('CIN-3 · RN-CIN-06 · editar un comunicado obligatorio publicado crea una versión nueva y pide confirmar de nuevo', function (): void {
    $v1 = cin($this->hr, 'POST', '/announcements', ['title' => 'Horario de verano', 'body' => 'Versión 1', 'requires_read_confirmation' => true,
        'audience_all' => true])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$v1}/publish")->assertOk();
    cin($this->employee, 'POST', "/announcements/{$v1}/acknowledge")->assertOk();

    // Un publicado no se edita (regla 3): se revisa.
    $patch = cin($this->hr, 'PATCH', "/announcements/{$v1}", ['body' => 'Cambio']);
    $this->assertMatchesOpenApi($patch, 'patch', '/announcements/{id}', 409);
    $revised = cin($this->hr, 'POST', "/announcements/{$v1}/revise");
    $this->assertMatchesOpenApi($revised, 'post', '/announcements/{id}/revise', 201);
    $v2 = $revised->json('data.id');
    expect($revised->json('data'))->toMatchArray(['status' => 'draft', 'version' => 2, 'previous_post_id' => $v1]);
    expect(cin($this->hr, 'POST', "/announcements/{$v1}/revise")->json('error.code'))->toBe('revision_in_progress');

    $updated = cin($this->hr, 'PATCH', "/announcements/{$v2}", ['body' => 'Versión 2: salida 17:00']);
    $this->assertMatchesOpenApi($updated, 'patch', '/announcements/{id}', 200);
    cin($this->hr, 'POST', "/announcements/{$v2}/publish")->assertOk();
    expect(cin($this->hr, 'GET', "/announcements/{$v1}")->json('data.status'))->toBe('archived');
    $mine = cin($this->employee, 'GET', "/announcements/{$v2}");
    expect($mine->json('data.my_confirmed_at'))->toBeNull()->and($mine->json('data.allowed_actions'))->toContain('acknowledge');
    expect(collect(cin($this->employee, 'GET', '/me/announcements?filter[pending]=1')->json('data'))->pluck('id')->all())->toBe([$v2]);
});

test('CIN-4 · un colaborador puede optar por no mostrar su cumpleaños y las celebraciones salen solas con la plantilla', function (): void {
    TenancyScope::runAs(CIN_TENANT, function (): void {
        DB::table('people')->where('id', $this->org['person'])->update(['birth_date' => '1990-12-14']);
        DB::table('people')->where('id', $this->org['bossPerson'])->update(['birth_date' => '1985-12-10']);
        DB::table('employments')->where('id', $this->emp)->update(['hire_date' => '2021-12-10']);
    });
    $list = cin($this->employee, 'GET', '/celebrations?from=2026-12-10&to=2026-12-20');
    $this->assertMatchesOpenApi($list, 'get', '/celebrations', 200);
    expect(collect($list->json('data'))->map(fn ($i) => $i['kind'].':'.$i['name'].':'.$i['date'])->all())
        ->toBe(['anniversary:Juan Prueba:2026-12-10', 'birthday:Marta Prueba:2026-12-10', 'birthday:Juan Prueba:2026-12-14']);
    expect($list->json('data.1'))->not->toHaveKey('birth_date')->and($list->json('data.2.years'))->toBeNull()->and($list->json('data.0.years'))->toBe(5);
    expect(cin($this->employee, 'GET', '/celebrations?from=2026-12-10&to=2027-06-10')->status())->toBe(422);

    $pref = cin($this->employee, 'PUT', '/me/celebration-preferences', ['show_birthday' => false]);
    $this->assertMatchesOpenApi($pref, 'put', '/me/celebration-preferences', 200);
    expect($pref->json('data'))->toMatchArray(['show_birthday' => false, 'chosen' => true]);
    $this->assertMatchesOpenApi(cin($this->employee, 'GET', '/me/celebration-preferences'), 'get', '/me/celebration-preferences', 200);
    expect(collect(cin($this->boss, 'GET', '/celebrations?from=2026-12-10&to=2026-12-20')->json('data'))->where('name', 'Juan Prueba')->pluck('kind')->all())->toBe(['anniversary']);

    // Plantilla editable: solo variables conocidas.
    $templates = cin($this->hr, 'GET', '/celebration-templates');
    $this->assertMatchesOpenApi($templates, 'get', '/celebration-templates', 200);
    $birthday = collect($templates->json('data'))->firstWhere('kind', 'birthday')['id'];
    expect(cin($this->hr, 'PUT', "/celebration-templates/{$birthday}", ['title_template' => 'Feliz día {apellido}'])->status())->toBe(422);
    $put = cin($this->hr, 'PUT', "/celebration-templates/{$birthday}", ['title_template' => '¡Feliz cumpleaños, {nombre}!', 'body_template' => 'Saludos de {empresa}.']);
    $this->assertMatchesOpenApi($put, 'put', '/celebration-templates/{id}', 200);
    expect(cin($this->employee, 'PUT', "/celebration-templates/{$birthday}", ['title_template' => 'x'])->status())->toBe(403);

    // Publicación automática del día, una sola vez: Marta cumple años y Juan cumple 5 años en la empresa.
    Artisan::call('announcements:run', ['task' => 'celebrations']);
    Artisan::call('announcements:run', ['task' => 'celebrations']);
    $titles = collect(cin($this->employee, 'GET', '/me/announcements')->json('data'))->pluck('title')->sort()->values()->all();
    expect($titles)->toBe(['5 años con nosotros', '¡Feliz cumpleaños, Marta Prueba!']);
});

test('CIN-4 · los eventos con inscripción respetan el cupo y aparecen en el calendario de RRHH', function (): void {
    // Solo quien gestiona eventos crea eventos.
    expect(cin($this->boss, 'POST', '/team-announcements', ['title' => 'Almuerzo', 'body' => 'x', 'kind' => 'event', 'event' => ['starts_at' => '2026-12-18T13:00:00-05:00']])->status())->toBe(403);
    $bad = cin($this->hr, 'POST', '/announcements', ['title' => 'Fiesta', 'body' => 'x', 'kind' => 'event', 'audience_all' => true, 'event' => ['starts_at' => '2026-12-18T19:00:00-05:00', 'capacity' => 0]]);
    $this->assertMatchesOpenApi($bad, 'post', '/announcements', 422);

    $post = cin($this->hr, 'POST', '/announcements', ['title' => 'Fiesta de fin de año', 'body' => 'Te esperamos.', 'kind' => 'event', 'audience_all' => true,
        'event' => ['starts_at' => '2026-12-18T19:00:00-05:00', 'ends_at' => '2026-12-18T23:00:00-05:00', 'location_text' => 'Sede Lima', 'registration_required' => true, 'capacity' => 1]]);
    $post->assertCreated();
    $eventId = $post->json('data.event.id');
    expect(cin($this->employee, 'GET', "/company-events/{$eventId}")->status())->toBe(404);
    cin($this->hr, 'POST', '/announcements/'.$post->json('data.id').'/publish')->assertOk();
    expect(TenancyScope::runAs(CIN_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::COMPANY_EVENT_CREATED)->count()))->toBe(1);

    $list = cin($this->employee, 'GET', '/company-events');
    $this->assertMatchesOpenApi($list, 'get', '/company-events', 200);
    expect($list->json('data.0'))->toMatchArray(['id' => $eventId, 'can_register' => true, 'registered_count' => 0]);
    $this->assertMatchesOpenApi(cin($this->employee, 'GET', "/company-events/{$eventId}"), 'get', '/company-events/{id}', 200);

    $reg = cin($this->employee, 'POST', "/company-events/{$eventId}/register");
    $this->assertMatchesOpenApi($reg, 'post', '/company-events/{id}/register', 200);
    expect($reg->json('data'))->toMatchArray(['my_registration_status' => 'registered', 'registered_count' => 1, 'can_register' => false]);
    $full = cin($this->boss, 'POST', "/company-events/{$eventId}/register");
    $this->assertMatchesOpenApi($full, 'post', '/company-events/{id}/register', 409);
    expect($full->json('error.code'))->toBe('event_full');

    // Calendario de RRHH.
    $cal = cin($this->boss, 'GET', '/calendar?from=2026-12-01&to=2026-12-31&sources=company_events');
    $cal->assertOk();
    expect(collect($cal->json('data'))->firstWhere('source', 'company_events'))->toMatchArray(['starts_on' => '2026-12-19', 'title' => 'Fiesta de fin de año']);

    $cancelReg = cin($this->employee, 'POST', "/company-events/{$eventId}/cancel-registration");
    $this->assertMatchesOpenApi($cancelReg, 'post', '/company-events/{id}/cancel-registration', 200);
    cin($this->boss, 'POST', "/company-events/{$eventId}/register")->assertOk();
    $regs = cin($this->hr, 'GET', "/company-events/{$eventId}/registrations");
    $this->assertMatchesOpenApi($regs, 'get', '/company-events/{id}/registrations', 200);
    expect(collect($regs->json('data'))->pluck('status', 'user_id')->all())->toEqualCanonicalizing([(string) $this->employee->id => 'cancelled', (string) $this->boss->id => 'registered']);

    // La asistencia se registra desde el inicio.
    $early = cin($this->hr, 'POST', "/company-events/{$eventId}/attendance", ['items' => [['user_id' => $this->boss->id, 'attended' => true]]]);
    $this->assertMatchesOpenApi($early, 'post', '/company-events/{id}/attendance', 409);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 20:00:00', 'America/Lima'));
    $att = cin($this->hr, 'POST', "/company-events/{$eventId}/attendance", ['items' => [['user_id' => $this->boss->id, 'attended' => true]]]);
    $this->assertMatchesOpenApi($att, 'post', '/company-events/{id}/attendance', 200);
    expect(collect($att->json('data'))->firstWhere('user_id', (string) $this->boss->id)['status'])->toBe('attended');

    $cancel = cin($this->hr, 'POST', "/company-events/{$eventId}/cancel", ['reason' => 'Lluvia']);
    $this->assertMatchesOpenApi($cancel, 'post', '/company-events/{id}/cancel', 200);
    expect(cin($this->hr, 'POST', "/company-events/{$eventId}/cancel", ['reason' => 'x'])->json('error.code'))->toBe('invalid_transition');
});

test('CIN · permisos, módulo apagado, datos inválidos y aislamiento entre organizaciones', function (): void {
    expect(cin($this->employee, 'POST', '/announcements', ['title' => 'x', 'body' => 'y', 'audience_all' => true])->status())->toBe(403);
    expect(cin($this->employee, 'POST', '/team-announcements', ['title' => 'x', 'body' => 'y'])->status())->toBe(403);
    $bad = cin($this->hr, 'POST', '/announcements', ['title' => '', 'body' => 'y']);
    $this->assertMatchesOpenApi($bad, 'post', '/announcements', 422);
    expect(cin($this->hr, 'POST', '/announcements', ['title' => 'x', 'audience' => [['org_unit_id' => '019a0000-0000-7000-8000-000000000999']]])->status())->toBe(422);
    $noAudience = cin($this->hr, 'POST', '/announcements', ['title' => 'Sin segmento', 'body' => 'y'])->json('data.id');
    expect(cin($this->hr, 'POST', "/announcements/{$noAudience}/publish")->status())->toBe(422);

    $id = cin($this->hr, 'POST', '/announcements', ['title' => 'Privado', 'body' => 'y', 'audience_all' => true])->json('data.id');
    cin($this->hr, 'POST', "/announcements/{$id}/publish")->assertOk();
    $list = cin($this->hr, 'GET', '/announcements');
    $this->assertMatchesOpenApi($list, 'get', '/announcements', 200);
    $this->assertMatchesOpenApi(cin($this->hr, 'GET', "/announcements/{$id}"), 'get', '/announcements/{id}', 200);
    $other = F::user(CIN_OTHER, 'admin_empresa');
    expect(cin($other, 'GET', "/announcements/{$id}")->status())->toBe(404)
        ->and(cin($other, 'POST', "/announcements/{$id}/archive")->status())->toBe(404)
        ->and(collect(cin($other, 'GET', '/me/announcements')->json('data'))->pluck('id')->all())->not->toContain($id);

    $archived = cin($this->hr, 'POST', "/announcements/{$id}/archive", ['reason' => 'Ya no aplica']);
    $this->assertMatchesOpenApi($archived, 'post', '/announcements/{id}/archive', 200);
    $this->assertMatchesOpenApi(cin($this->boss, 'GET', '/team-announcements'), 'get', '/team-announcements', 200);

    IdentityFixtures::disableModule(CIN_TENANT, 'engagement');
    expect(cin($this->hr, 'GET', '/announcements')->json('error.code'))->toBe('module_not_enabled');
});
