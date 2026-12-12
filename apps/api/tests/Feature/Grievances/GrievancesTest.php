<?php

/**
 * DEN-1 a DEN-8 · Canal público de denuncias con anonimato real, gestión del caso con acceso restringido, procedimiento
 * de hostigamiento sexual con plazos legales, comité y comunicaciones a la autoridad.
 *
 * «Hoy» es el jueves 10 de diciembre de 2026. La empresa descansa sábado y domingo (parámetro por defecto). Ana es
 * receptora del canal e investigadora; Beto es investigador; Juan (colaborador) también tiene el rol de investigación,
 * pero será mencionado en una denuncia.
 */

use App\Modules\Grievances\Application\MetadataStripper;
use App\Modules\Grievances\Application\TrackingCodes;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const DEN_TENANT = 'aaaaaaaa-de01-4000-8000-00000000000a';
const DEN_OTHER = 'bbbbbbbb-de01-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(DEN_TENANT, 'den-org');
    F::tenant(DEN_OTHER, 'den-otra');
    app(LegalParameters::class)->sync('PE');
    $this->org = F::organization(DEN_TENANT);
    $this->admin = F::user(DEN_TENANT, 'admin_empresa');
    $this->hr = F::user(DEN_TENANT, 'rrhh');
    $this->employee = F::user(DEN_TENANT, 'empleado');
    [$anaPerson] = denPerson('Ana');
    [$betoPerson, $this->betoEmployment] = denPerson('Beto');
    $this->ana = F::user(DEN_TENANT, 'investigador_denuncias', $anaPerson);
    $this->beto = F::user(DEN_TENANT, 'investigador_denuncias', $betoPerson);
    $this->juanInvestigator = F::user(DEN_TENANT, 'investigador_denuncias', $this->org['person']);
    $this->outsider = F::user(DEN_OTHER, 'investigador_denuncias');
    Storage::fake((string) config('files.disk', 's3'));

    $channel = den($this->admin, 'POST', '/complaint-channels', ['name' => 'Canal ético', 'public_slug' => 'etica', 'allow_anonymous' => true,
        'legal_entity_id' => $this->org['entity'], 'receiver_user_ids' => [$this->ana->id]]);
    $this->assertMatchesOpenApi($channel, 'post', '/complaint-channels', 201);
    $this->channel = (string) $channel->json('data.id');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function den($user, string $method, string $path, array $body = [], string $tenant = DEN_TENANT): TestResponse
{
    return F::call($user, $user === null ? $tenant : (string) $user->tenant_id, $method, $path, $body);
}

/**
 * @return array{0: string, 1: string}
 */
function denPerson(string $name): array
{
    return TenancyScope::runAs(DEN_TENANT, function () use ($name): array {
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => DEN_TENANT, 'first_names' => $name, 'paternal_surname' => 'Prueba', 'sex' => in_array($name, ['Ana', 'Carla'], true) ? 'female' : 'male']);
        $employment = (string) DB::table('employments')->insertGetId(['tenant_id' => DEN_TENANT, 'person_id' => $person, 'legal_entity_id' => test()->org['entity'],
            'employee_code' => strtoupper($name).random_int(100, 999), 'hire_date' => '2024-01-01', 'status' => 'active']);
        DB::table('employment_assignments')->insert(['tenant_id' => DEN_TENANT, 'employment_id' => $employment, 'site_id' => test()->org['site'], 'valid_from' => '2024-01-01',
            'job_profile_id' => DB::table('job_profiles')->value('id'), 'org_unit_id' => DB::table('org_units')->value('id')]);

        return [$person, $employment];
    });
}

/** PNG de 1×1 con autor y fecha de edición en sus metadatos. */
function denPng(): string
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)).$chunk('tEXt', "Author\0Ana Perez Secreta")
        .$chunk('tIME', pack('nCCCCC', 2026, 12, 9, 22, 41, 7)).$chunk('IDAT', (string) gzcompress("\0\0\0\0")).$chunk('IEND', '');
}

/**
 * @param  array<string, mixed>  $extra
 */
function denSubmit(array $extra = []): TestResponse
{
    return den(null, 'POST', '/public/grievance-channels/etica/complaints', $extra + ['category' => 'ethics', 'description' => 'Mi jefe cobra comisiones a proveedores.',
        'involved_people' => 'Juan del área de compras', 'password' => 'clave-segura-1', 'anonymous' => true]);
}

function denCase(?string $category = null): string
{
    $r = denSubmit($category === null ? [] : ['category' => $category]);
    $r->assertCreated();
    test()->code = (string) $r->json('data.tracking_code');

    return (string) TenancyScope::runAs(DEN_TENANT, fn () => DB::table('complaints')->where('tracking_code_hash', TrackingCodes::hash(test()->code))->value('id'));
}

// ---------------------------------------------------------------------------- DEN-1 · Canal

it('DEN-1 · configura el canal y lo publica sin sesión con sus categorías', function () {
    $list = den($this->admin, 'GET', '/complaint-channels');
    $this->assertMatchesOpenApi($list, 'get', '/complaint-channels', 200);
    expect($list->json('data.0.public_path'))->toBe('/denuncias/etica');

    $patch = den($this->admin, 'PATCH', "/complaint-channels/{$this->channel}", ['categories' => ['ethics', 'fraud', 'sexual_harassment'], 'intro_text' => 'Tu denuncia es confidencial.']);
    $this->assertMatchesOpenApi($patch, 'patch', '/complaint-channels/{id}', 200);

    $form = den(null, 'GET', '/public/grievance-channels/etica');
    $this->assertMatchesOpenApi($form, 'get', '/public/grievance-channels/{slug}', 200);
    expect($form->json('data'))->toMatchArray(['name' => 'Canal ético', 'allow_anonymous' => true, 'categories' => ['sexual_harassment', 'fraud', 'ethics']]);

    // Enlace inválido o repetido, receptor sin permiso para admitir.
    den($this->admin, 'POST', '/complaint-channels', ['name' => 'Otro', 'public_slug' => 'Etica Mal'])->assertStatus(422);
    $this->assertMatchesOpenApi(den($this->admin, 'POST', '/complaint-channels', ['name' => 'Otro', 'public_slug' => 'etica']), 'post', '/complaint-channels', 409);
    den($this->admin, 'PATCH', "/complaint-channels/{$this->channel}", ['receiver_user_ids' => [$this->hr->id]])->assertStatus(422);
    // Sin permiso de configuración y con el módulo apagado.
    $this->assertMatchesOpenApi(den($this->employee, 'GET', '/complaint-channels'), 'get', '/complaint-channels', 403);
    den(null, 'GET', '/public/grievance-channels/no-existe')->assertNotFound();
    IdentityFixtures::disableModule(DEN_TENANT, 'grievances');
    den($this->admin, 'GET', '/complaint-channels')->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
    den(null, 'GET', '/public/grievance-channels/etica')->assertNotFound();
});

it('DEN-1 · RN-DEN-09 · limpia los metadatos de los adjuntos y rechaza el formato que no puede limpiar', function () {
    $png = denPng();
    expect(MetadataStripper::strip($png, 'image/png'))->not->toContain('Ana Perez')->not->toContain('tIME');
    $r = denSubmit(['files' => [UploadedFile::fake()->createWithContent('foto-de-ana-perez.png', $png)]]);
    $this->assertMatchesOpenApi($r, 'post', '/public/grievance-channels/{slug}/complaints', 201);
    expect($r->json('data.tracking_code'))->toMatch('/^DN(-[A-Z2-9]{5}){4}$/');

    TenancyScope::runAs(DEN_TENANT, function (): void {
        $file = DB::table('complaint_attachments as a')->join('stored_files as f', 'f.id', '=', 'a.stored_file_id')->first(['f.storage_key', 'f.original_name', 'f.uploaded_by_user_id', 'a.metadata_stripped']);
        expect($file->original_name)->toBe('evidencia-1.png')->and($file->uploaded_by_user_id)->toBeNull()->and($file->metadata_stripped)->toBeTrue();
        $stored = (string) Storage::disk((string) config('files.disk', 's3'))->get($file->storage_key);
        expect($stored)->not->toContain('Ana Perez')->and(str_starts_with($stored, "\x89PNG"))->toBeTrue();
    });
    $zip = denSubmit(['files' => [UploadedFile::fake()->createWithContent('pruebas.zip', "PK\x03\x04datos")]]);
    $this->assertMatchesOpenApi($zip, 'post', '/public/grievance-channels/{slug}/complaints', 422);
    denSubmit(['password' => 'corta'])->assertStatus(422);
    denSubmit(['category' => 'inventada'])->assertStatus(422);
});

// ---------------------------------------------------------------------------- DEN-2 · Anonimato

it('DEN-2 · regla 14 · las tablas de la denuncia no tienen columnas de identidad técnica', function () {
    $forbidden = '/(^|_)(ip|ip_address|user_agent|device|session|user_id|employment_id|created_at|updated_at)$/';
    $allowed = ['complaint_messages' => ['investigator_user_id']];
    foreach (['complaints', 'complaint_messages', 'complaint_attachments', 'complaint_identities'] as $table) {
        $columns = collect(DB::select('SELECT column_name FROM information_schema.columns WHERE table_name = ?', [$table]))->pluck('column_name')->all();
        foreach ($columns as $c) {
            if (preg_match($forbidden, $c) === 1) {
                expect(in_array($c, $allowed[$table] ?? [], true))->toBeTrue("{$table}.{$c} no debería existir");
            }
        }
    }
});

it('DEN-2 · una denuncia anónima no deja IP, usuario ni hora en ningún almacén', function () {
    $ip = '203.0.113.77';
    $r = test()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['X-Tenant-Id' => DEN_TENANT, 'Idempotency-Key' => (string) Str::uuid(), 'User-Agent' => 'NavegadorDelDenunciante/9'])
        ->postJson('/api/v1/public/grievance-channels/etica/complaints', ['category' => 'fraud', 'description' => 'Relato', 'password' => 'clave-segura-1', 'anonymous' => true]);
    $r->assertCreated();
    $code = (string) $r->json('data.tracking_code');

    TenancyScope::runAs(DEN_TENANT, function () use ($ip, $code): void {
        $c = DB::table('complaints')->where('tracking_code_hash', TrackingCodes::hash($code))->first();
        expect($c)->not->toBeNull()->and($c->access_secret_hash)->not->toContain('clave')
            ->and(DB::table('complaint_identities')->where('complaint_id', $c->id)->exists())->toBeFalse();
        // El identificador es aleatorio (v4), no lleva la hora.
        expect(substr((string) $c->id, 14, 1))->toBe('4');
        // Ningún almacén guarda la IP, el agente ni el código en claro.
        foreach (['audit_events', 'data_access_logs', 'user_activity_logs', 'idempotency_keys', 'outbox_events', 'complaint_events', 'complaint_messages', 'compliance_ledger_entries'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            $dump = json_encode(DB::table($table)->get()->all());
            expect($dump)->not->toContain($ip)->not->toContain('NavegadorDelDenunciante')->not->toContain($code);
        }
        // RN-DEN-05 · El administrador ve que hubo actividad en el canal: sin contenido, sin actor, sin IP y sin hora.
        $activity = DB::table('audit_events')->where('entity_type', 'grievance_channel')->get();
        expect($activity)->toHaveCount(1);
        expect($activity[0]->actor_user_id)->toBeNull()->and($activity[0]->ip)->toBeNull()->and($activity[0]->before_data)->toBeNull()->and($activity[0]->after_data)->toBeNull()
            ->and(substr((string) $activity[0]->occurred_at, 11, 8))->toBe('00:00:00');
        expect(DB::table('audit_events')->where('entity_type', 'complaint')->exists())->toBeFalse();
        expect(DB::table('complaint_events')->where('complaint_id', $c->id)->value('actor_user_id'))->toBeNull();
    });
});

// ---------------------------------------------------------------------------- DEN-3 · Seguimiento

it('DEN-3 · el código y la clave dan el estado y la conversación; sin ellos no hay acceso', function () {
    $id = denCase();
    $wrong = den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => $this->code, 'password' => 'otra-clave']);
    $this->assertMatchesOpenApi($wrong, 'post', '/public/grievance-channels/{slug}/track', 422);
    den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => 'DN-AAAAA-AAAAA-AAAAA-AAAAA', 'password' => 'clave-segura-1'])->assertStatus(422)->assertJsonPath('error.details.0.field', 'code');
    // El código vale solo en su organización.
    den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => $this->code, 'password' => 'clave-segura-1'], DEN_OTHER)->assertNotFound();

    den($this->ana, 'POST', "/grievances/{$id}/admit", [])->assertOk();
    den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->beto->id]])->assertOk();
    $msg = den($this->beto, 'POST', "/grievances/{$id}/messages", ['body' => '¿En qué fecha ocurrió?']);
    $this->assertMatchesOpenApi($msg, 'post', '/grievances/{id}/messages', 201);

    $track = den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => strtolower($this->code), 'password' => 'clave-segura-1']);
    $this->assertMatchesOpenApi($track, 'post', '/public/grievance-channels/{slug}/track', 200);
    expect($track->json('data'))->toMatchArray(['status' => 'under_investigation', 'received_on' => '2026-12-10'])
        ->and($track->json('data.messages.0'))->toBe(['author' => 'investigator', 'body' => '¿En qué fecha ocurrió?', 'sent_on' => '2026-12-10']);

    $reply = den(null, 'POST', '/public/grievance-channels/etica/messages', ['code' => $this->code, 'password' => 'clave-segura-1', 'body' => 'El 3 de diciembre.',
        'files' => [UploadedFile::fake()->createWithContent('nota.txt', 'Detalle adicional')]]);
    $this->assertMatchesOpenApi($reply, 'post', '/public/grievance-channels/{slug}/messages', 201);
    $thread = den($this->beto, 'GET', "/grievances/{$id}/messages");
    $this->assertMatchesOpenApi($thread, 'get', '/grievances/{id}/messages', 200);
    expect($thread->json('data.1'))->toMatchArray(['author' => 'reporter', 'body' => 'El 3 de diciembre.', 'investigator_user_id' => null])
        ->and($thread->json('data.1.attachments.0.name'))->toBe('evidencia-1.txt');
});

// ---------------------------------------------------------------------------- DEN-4 · DEN-5 · Caso y acceso

it('DEN-4 · DEN-5 · solo receptores y asignados no mencionados ven el caso; cada acceso queda registrado', function () {
    $id = denCase();
    // El administrador no tiene el permiso de denuncias; aunque se le dé el rol, no es receptor ni asignado: no existe.
    $this->assertMatchesOpenApi(den($this->admin, 'GET', "/grievances/{$id}"), 'get', '/grievances/{id}', 403);
    TenancyScope::runAs(DEN_TENANT, fn () => $this->admin->roleAssignments()->create(['role_id' => DB::table('roles')->where('system_role_code', 'investigador_denuncias')->value('id')]));
    den($this->admin, 'GET', "/grievances/{$id}")->assertNotFound();
    expect(den($this->admin, 'GET', '/grievances')->json('data'))->toBe([]);
    den($this->beto, 'GET', "/grievances/{$id}")->assertNotFound();

    $list = den($this->ana, 'GET', '/grievances');
    $this->assertMatchesOpenApi($list, 'get', '/grievances', 200);
    expect($list->json('data.0'))->toMatchArray(['id' => $id, 'status' => 'received', 'anonymous' => true, 'allowed_actions' => ['admit', 'dismiss']]);
    // El receptor ve el relato pero no hay identidad que ver (anónima).
    $show = den($this->ana, 'GET', "/grievances/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/grievances/{id}', 200);
    expect($show->json('data.description'))->toBe('Mi jefe cobra comisiones a proveedores.')->and($show->json('data.reporter'))->toBeNull();

    // Transición inválida y 422.
    $this->assertMatchesOpenApi(den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->beto->id]]), 'post', '/grievances/{id}/assign', 409);
    $this->assertMatchesOpenApi(den($this->ana, 'POST', "/grievances/{$id}/admit", ['severity' => 'enorme']), 'post', '/grievances/{id}/admit', 422);
    $admit = den($this->ana, 'POST', "/grievances/{$id}/admit", ['severity' => 'high']);
    $this->assertMatchesOpenApi($admit, 'post', '/grievances/{id}/admit', 200);

    // RN-DEN-04 · Juan es mencionado: no puede ser asignado ni ver el caso aunque tenga el rol.
    $inv = den($this->ana, 'POST', "/grievances/{$id}/involved-people", ['employment_id' => $this->org['employment'], 'role' => 'accused']);
    $this->assertMatchesOpenApi($inv, 'post', '/grievances/{id}/involved-people', 201);
    $this->assertMatchesOpenApi(den($this->ana, 'POST', "/grievances/{$id}/involved-people", ['employment_id' => $this->org['employment'], 'role' => 'witness']), 'post', '/grievances/{id}/involved-people', 409);
    den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->juanInvestigator->id]])->assertStatus(422)->assertJsonPath('error.details.0.rule', 'involved');
    den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->hr->id]])->assertStatus(422)->assertJsonPath('error.details.0.rule', 'investigator');
    $assign = den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->beto->id], 'role' => 'lead_investigator']);
    $this->assertMatchesOpenApi($assign, 'post', '/grievances/{id}/assign', 200);
    den($this->juanInvestigator, 'GET', "/grievances/{$id}")->assertNotFound();
    expect(den($this->beto, 'GET', "/grievances/{$id}")->json('data.status'))->toBe('under_investigation');

    // Bitácora con evidencia y medida; sin el permiso del campo de identidad, no viaja la identidad.
    $proc = den($this->beto, 'POST', "/grievances/{$id}/proceedings", ['kind' => 'hearing', 'detail' => 'Entrevista al área de compras', 'file' => UploadedFile::fake()->createWithContent('acta.png', denPng())]);
    $this->assertMatchesOpenApi($proc, 'post', '/grievances/{id}/proceedings', 201);
    $this->assertMatchesOpenApi(den($this->beto, 'POST', "/grievances/{$id}/proceedings", ['kind' => 'otra', 'detail' => 'x']), 'post', '/grievances/{id}/proceedings', 422);
    $attachment = (string) $proc->json('data.attachments.0.id');
    $download = den($this->beto, 'GET', "/grievances/{$id}/attachments/{$attachment}");
    $download->assertOk();
    expect($download->getContent())->not->toContain('Ana Perez');

    // Resolución con comunicación al denunciante y cierre; cada cambio con responsable y fecha.
    den($this->beto, 'POST', "/grievances/{$id}/resolve", ['resolution' => 'x', 'outcome' => 'substantiated'])->assertStatus(409);
    den($this->beto, 'POST', "/grievances/{$id}/issue-report", ['report' => 'Se acreditan los cobros.'])->assertOk();
    den($this->beto, 'POST', "/grievances/{$id}/resolve", ['outcome' => 'substantiated'])->assertStatus(422);
    $resolved = den($this->beto, 'POST', "/grievances/{$id}/resolve", ['resolution' => 'La denuncia es fundada; se aplicaron medidas.', 'outcome' => 'substantiated', 'measures' => 'Rotación de compras']);
    $this->assertMatchesOpenApi($resolved, 'post', '/grievances/{id}/resolve', 200);
    $closed = den($this->beto, 'POST', "/grievances/{$id}/close");
    $this->assertMatchesOpenApi($closed, 'post', '/grievances/{id}/close', 200);
    expect($closed->json('data.events'))->each->toHaveKeys(['event', 'on', 'by']);
    expect(collect($closed->json('data.events'))->firstWhere('event', 'resolution')['by'])->not->toBeNull();

    $track = den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => $this->code, 'password' => 'clave-segura-1']);
    expect($track->json('data'))->toMatchArray(['status' => 'closed', 'outcome' => 'substantiated', 'resolution' => 'La denuncia es fundada; se aplicaron medidas.', 'can_reply' => false]);

    TenancyScope::runAs(DEN_TENANT, function () use ($id): void {
        expect(DB::table('complaint_events')->where('complaint_id', $id)->where('event', 'accessed')->count())->toBeGreaterThanOrEqual(3)
            ->and(DB::table('complaint_events')->where('complaint_id', $id)->where('event', 'accessed')->whereNull('actor_user_id')->exists())->toBeFalse();
        // Regla 7 · La lectura de contenido sensible deja su fila en el registro de accesos.
        expect(DB::table('data_access_logs')->where('user_id', $this->beto->id)->exists())->toBeTrue();
    });
    // Aislamiento: otra organización no ve el caso.
    den($this->outsider, 'GET', "/grievances/{$id}")->assertNotFound();
});

it('DEN-4 · RN-DEN-10 · descartar exige fundamento y el denunciante lo ve; RN-DEN-12 · registro por un tercero', function () {
    $id = denCase();
    den($this->ana, 'POST', "/grievances/{$id}/dismiss", [])->assertStatus(422);
    $this->assertMatchesOpenApi(den($this->ana, 'POST', "/grievances/{$id}/dismiss", ['reason' => 'No describe una conducta denunciable.']), 'post', '/grievances/{id}/dismiss', 200);
    expect(den(null, 'POST', '/public/grievance-channels/etica/track', ['code' => $this->code, 'password' => 'clave-segura-1'])->json('data.dismissal_reason'))->toBe('No describe una conducta denunciable.');
    den(null, 'POST', '/public/grievance-channels/etica/messages', ['code' => $this->code, 'password' => 'clave-segura-1', 'body' => 'Hola'])->assertStatus(422);

    den($this->ana, 'POST', "/complaint-channels/{$this->channel}/complaints", ['category' => 'ethics', 'description' => 'Me lo contó en persona', 'password' => 'clave-tercero-1'])->assertStatus(422);
    $third = den($this->ana, 'POST', "/complaint-channels/{$this->channel}/complaints", ['category' => 'ethics', 'description' => 'Me lo contó en persona',
        'password' => 'clave-tercero-1', 'consent' => true, 'anonymous' => false, 'reporter_name' => 'Carla Ruiz']);
    $this->assertMatchesOpenApi($third, 'post', '/complaint-channels/{id}/complaints', 201);
    $case = collect(den($this->ana, 'GET', '/grievances')->json('data'))->firstWhere('received_by_third_party', true);
    expect($case)->not->toBeNull()->and($case['anonymous'])->toBeFalse();
    expect(den($this->ana, 'GET', "/grievances/{$case['id']}")->json('data.reporter.name'))->toBe('Carla Ruiz');
    // Un usuario sin permiso para admitir no registra por un tercero.
    $this->assertMatchesOpenApi(den($this->employee, 'POST', "/complaint-channels/{$this->channel}/complaints", []), 'post', '/complaint-channels/{id}/complaints', 403);
});

it('DEN-4 · RN-DEN-11 · las estadísticas agrupan las categorías con pocos casos', function () {
    foreach (['fraud', 'fraud', 'fraud', 'ethics'] as $c) {
        denCase($c);
    }
    $stats = den($this->hr, 'GET', '/grievance-statistics');
    $this->assertMatchesOpenApi($stats, 'get', '/grievance-statistics', 200);
    expect($stats->json('data.by_category'))->toBe([['category' => 'fraud', 'cases' => 3], ['category' => 'grouped', 'cases' => 1]])
        ->and($stats->json('data.total'))->toBe(4);
    $this->assertMatchesOpenApi(den($this->employee, 'GET', '/grievance-statistics'), 'get', '/grievance-statistics', 403);
});

// ---------------------------------------------------------------------------- DEN-6 · DEN-7 · DEN-8 · Hostigamiento

it('DEN-6 · DEN-7 · DEN-8 · procedimiento de hostigamiento con plazos de parámetros, comité, libro y autoridad', function () {
    [, $carlaEmployment] = denPerson('Carla');
    [, $danielEmployment] = denPerson('Daniel');
    [, $evaEmployment] = denPerson('Eva');
    // DEN-7 · Con menos trabajadores que el umbral corresponde un delegado.
    $req = den($this->hr, 'GET', '/harassment-committees/requirement');
    $this->assertMatchesOpenApi($req, 'get', '/harassment-committees/requirement', 200);
    expect($req->json('data.legal_entities.0'))->toMatchArray(['threshold' => 20])
        ->and($req->json('data.legal_entities.0.sites.0'))->toMatchArray(['required_kind' => 'delegate', 'compliant' => false, 'issues' => ['missing']]);

    $committee = den($this->hr, 'POST', '/harassment-committees', ['legal_entity_id' => $this->org['entity'], 'kind' => 'delegate', 'term_start' => '2026-01-01',
        'members' => [['employment_id' => $this->org['employment'], 'represents' => 'workers'], ['employment_id' => $carlaEmployment, 'represents' => 'workers', 'is_alternate' => true]]]);
    $this->assertMatchesOpenApi($committee, 'post', '/harassment-committees', 201);
    $this->assertMatchesOpenApi(den($this->hr, 'POST', '/harassment-committees', ['kind' => 'delegate']), 'post', '/harassment-committees', 422);
    $this->assertMatchesOpenApi(den($this->employee, 'POST', '/harassment-committees', []), 'post', '/harassment-committees', 403);
    expect(den($this->hr, 'GET', '/harassment-committees/requirement')->json('data.legal_entities.0.sites.0.compliant'))->toBeTrue();

    den($this->admin, 'PATCH', "/complaint-channels/{$this->channel}", ['categories' => null]);
    $id = denCase('sexual_harassment');
    $admit = den($this->ana, 'POST', "/grievances/{$id}/admit", []);
    $this->assertMatchesOpenApi($admit, 'post', '/grievances/{id}/admit', 200);
    $deadlines = collect($admit->json('data.deadlines'))->keyBy('code');
    // Recibida el jueves 10: un día hábil → viernes 11; tres hábiles → martes 15; seis hábiles → viernes 18.
    expect($deadlines['care'])->toMatchArray(['due_on' => '2026-12-11', 'day_kind' => 'business', 'parameter_code' => 'host_atencion_dias_habiles', 'parameter_value' => 1, 'status' => 'running'])
        ->and($deadlines['protection_measures']['due_on'])->toBe('2026-12-15')
        ->and($deadlines['referral']['due_on'])->toBe('2026-12-11')
        ->and($deadlines['authority_complaint']['due_on'])->toBe('2026-12-18');
    expect($admit->json('data.authority_communications.0'))->toMatchArray(['kind' => 'harassment_complaint_received', 'status' => 'pending', 'due_on' => '2026-12-18']);

    // Juan (titular del delegado) es mencionado: lo reemplaza su suplente al trasladar.
    den($this->ana, 'POST', "/grievances/{$id}/involved-people", ['employment_id' => $this->org['employment'], 'role' => 'accused'])->assertCreated();
    den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->ana->id, $this->beto->id]])->assertOk();
    $this->assertMatchesOpenApi(den($this->beto, 'POST', "/grievances/{$id}/start-investigation"), 'post', '/grievances/{id}/start-investigation', 409);

    $measure = den($this->beto, 'POST', "/grievances/{$id}/add-protection-measure", ['measure' => 'rotation', 'beneficiary_employment_id' => $danielEmployment, 'detail' => 'Cambio de turno']);
    $this->assertMatchesOpenApi($measure, 'post', '/grievances/{id}/add-protection-measure', 200);
    $care = den($this->beto, 'POST', "/grievances/{$id}/offer-care", []);
    $this->assertMatchesOpenApi($care, 'post', '/grievances/{id}/offer-care', 200);
    expect(collect($care->json('data.deadlines'))->firstWhere('code', 'care')['status'])->toBe('met');
    $refer = den($this->beto, 'POST', "/grievances/{$id}/refer-to-committee");
    $this->assertMatchesOpenApi($refer, 'post', '/grievances/{id}/refer-to-committee', 200);
    expect($refer->json('data.procedure_stage'))->toBe('referred_to_committee');

    // Al día siguiente se ejecuta la medida: cumple el plazo.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 16:00:00'));
    $measureId = (string) $refer->json('data.protection_measures.0.id');
    $impl = den($this->beto, 'POST', "/grievances/{$id}/protection-measures/{$measureId}/implement", ['implemented_on' => '2026-12-11']);
    $this->assertMatchesOpenApi($impl, 'post', '/grievances/{id}/protection-measures/{measure_id}/implement', 200);
    expect($impl->json('data.protection_measures.0'))->toMatchArray(['issued_on' => '2026-12-10', 'implemented_on' => '2026-12-11', 'status' => 'implemented']);
    $this->assertMatchesOpenApi(den($this->beto, 'POST', "/grievances/{$id}/protection-measures/{$measureId}/implement", []), 'post', '/grievances/{id}/protection-measures/{measure_id}/implement', 409);

    // DEN-8 · Comunicación de la queja: PDF sin identidad; solo se cumple con el cargo.
    $comm = (string) $impl->json('data.authority_communications.0.id');
    $pdf = den($this->beto, 'GET', "/grievances/{$id}/authority-communications/{$comm}/document");
    $pdf->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and($pdf->getContent())->not->toContain('Juan');
    $this->assertMatchesOpenApi(den($this->beto, 'POST', "/grievances/{$id}/authority-communications/{$comm}/register", ['sent_on' => '2026-12-11']), 'post', '/grievances/{id}/authority-communications/{communication_id}/register', 422);
    $filed = den($this->beto, 'POST', "/grievances/{$id}/authority-communications/{$comm}/register", ['sent_on' => '2026-12-11', 'channel' => 'mesa de partes',
        'file' => UploadedFile::fake()->createWithContent('cargo.pdf', "%PDF-1.4\n%cargo\n")]);
    $this->assertMatchesOpenApi($filed, 'post', '/grievances/{id}/authority-communications/{communication_id}/register', 200);
    expect($filed->json('data.authority_communications.0'))->toMatchArray(['status' => 'sent', 'sent_on' => '2026-12-11', 'has_receipt' => true]);

    den($this->beto, 'POST', "/grievances/{$id}/start-investigation")->assertOk();
    $report = den($this->beto, 'POST', "/grievances/{$id}/issue-report", ['report' => 'Se acreditan los hechos.']);
    $this->assertMatchesOpenApi($report, 'post', '/grievances/{id}/issue-report', 200);
    // Informe el 11: la decisión vence a los 10 días calendario.
    expect(collect($report->json('data.deadlines'))->firstWhere('code', 'decision'))->toMatchArray(['due_on' => '2026-12-21', 'day_kind' => 'calendar']);
    den($this->beto, 'POST', "/grievances/{$id}/decide", ['decision' => 'Fundada', 'outcome' => 'substantiated', 'discipline_employment_ids' => [$danielEmployment], 'discipline_conclusion' => 'x'])->assertStatus(422);
    $decide = den($this->beto, 'POST', "/grievances/{$id}/decide", ['decision' => 'Se declara fundada la queja.', 'outcome' => 'substantiated',
        'discipline_employment_ids' => [$this->org['employment']], 'discipline_conclusion' => 'Conducta de hostigamiento acreditada por el comité.']);
    $this->assertMatchesOpenApi($decide, 'post', '/grievances/{id}/decide', 200);
    expect(collect($decide->json('data.authority_communications'))->pluck('kind')->all())->toContain('harassment_decision');

    // RN-DIS-09 · El caso disciplinario recibe solo la conclusión, sin identidad del denunciante.
    TenancyScope::runAs(DEN_TENANT, function (): void {
        $case = DB::table('disciplinary_cases')->where('origin', 'grievance')->first();
        expect($case)->not->toBeNull()->and($case->employment_id)->toBe($this->org['employment'])->and($case->reported_by_user_id)->toBeNull();
    });

    // No se cierra con la comunicación de la decisión pendiente.
    den($this->beto, 'POST', "/grievances/{$id}/resolve", ['resolution' => 'Fundada; se derivó a disciplina.', 'outcome' => 'substantiated'])->assertOk();
    den($this->beto, 'POST', "/grievances/{$id}/close")->assertStatus(422)->assertJsonPath('error.details.0.field', 'authority_communications');

    // DEN-8 · Libro: solo asignados, sin hora ni identidad, cadena válida; la lectura se registra.
    $ledger = den($this->beto, 'GET', "/grievances/{$id}/ledger");
    $this->assertMatchesOpenApi($ledger, 'get', '/grievances/{id}/ledger', 200);
    expect($ledger->json('data.chain_valid'))->toBeTrue()
        ->and(collect($ledger->json('data.entries'))->pluck('act')->all())->toContain('received', 'admitted', 'protection_measure_ordered', 'care_offered', 'referred_to_committee', 'protection_measure_implemented', 'authority_communication_filed', 'report_issued', 'decided');
    expect(collect($ledger->json('data.entries'))->firstWhere('act', 'referred_to_committee')['payload']['substitutions'])->toBe(1);
    TenancyScope::runAs(DEN_TENANT, function () use ($id): void {
        $rows = DB::table('compliance_ledger_entries')->where('subject_id', $id)->get();
        expect($rows->pluck('actor_user_id')->filter()->all())->toBe([])
            ->and($rows->every(fn ($r) => str_ends_with(substr((string) $r->occurred_at, 0, 19), '00:00:00') && str_ends_with(substr((string) $r->recorded_at, 0, 19), '00:00:00')))->toBeTrue()
            ->and(json_encode($rows->pluck('payload')->all()))->not->toContain('Juan')->not->toContain($this->code);
    });
    den($this->ana, 'GET', "/grievances/{$id}/ledger")->assertOk();
    den($this->juanInvestigator, 'GET', "/grievances/{$id}/ledger")->assertNotFound();
});

it('DEN-6 · RN-DEN-16 · el barrido marca el plazo vencido, alerta y lo asienta en el libro', function () {
    $id = denCase('sexual_harassment');
    den($this->ana, 'POST', "/grievances/{$id}/admit", [])->assertOk();
    den($this->ana, 'POST', "/grievances/{$id}/assign", ['user_ids' => [$this->beto->id]])->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 07:00:00'));
    Artisan::call('grievances:sweep');
    $show = den($this->beto, 'GET', "/grievances/{$id}");
    $deadlines = collect($show->json('data.deadlines'))->keyBy('code');
    expect($deadlines['care'])->toMatchArray(['status' => 'overdue', 'days_late' => 3])
        ->and($deadlines['protection_measures']['status'])->toBe('running');
    TenancyScope::runAs(DEN_TENANT, function () use ($id): void {
        expect(DB::table('compliance_ledger_entries')->where('subject_id', $id)->where('entry_type', 'deadline_overdue')->count())->toBe(2)
            ->and(DB::table('notifications')->where('recipient_user_id', $this->beto->id)->where('category', 'grievances.deadline_overdue')->exists())->toBeTrue()
            ->and(DB::table('notifications')->where('recipient_user_id', $this->admin->id)->where('category', 'like', 'grievances.%')->exists())->toBeFalse();
    });
    // Cumplir después del vencimiento: «cumplido tarde» con sus días de atraso.
    $care = den($this->beto, 'POST', "/grievances/{$id}/offer-care", ['offered_on' => '2026-12-14']);
    expect(collect($care->json('data.deadlines'))->firstWhere('code', 'care'))->toMatchArray(['status' => 'met_late', 'days_late' => 3]);
    // Un plazo legal futuro con otro valor no cambia un plazo ya iniciado.
    expect(collect($care->json('data.deadlines'))->firstWhere('code', 'committee_report'))->toBeNull();
});

it('DEN-7 · lista a quien no tiene al día la capacitación de prevención', function () {
    [, $nuevo] = denPerson('Nuevo');
    TenancyScope::runAs(DEN_TENANT, function () use ($nuevo): void {
        DB::table('employments')->where('id', $nuevo)->update(['hire_date' => '2026-12-01']);
        $course = (string) DB::table('courses')->insertGetId(['tenant_id' => DEN_TENANT, 'code' => 'HOST', 'title' => 'Prevención del hostigamiento', 'modality' => 'self_paced', 'compliance_tag' => 'harassment', 'status' => 'published']);
        DB::table('enrollments')->insert(['tenant_id' => DEN_TENANT, 'course_id' => $course, 'employment_id' => test()->betoEmployment, 'status' => 'completed', 'completed_at' => '2026-06-01 10:00:00+00']);
    });
    $r = den($this->hr, 'GET', '/harassment-prevention-training');
    $this->assertMatchesOpenApi($r, 'get', '/harassment-prevention-training', 200);
    $rows = collect($r->json('data.not_up_to_date'))->keyBy('employment_id');
    expect($rows->has($this->betoEmployment))->toBeFalse()
        ->and($rows[$nuevo])->toMatchArray(['status' => 'pending_onboarding', 'due_on' => '2026-12-31'])
        ->and($rows[$this->org['employment']]['status'])->toBe('missing');
    $this->assertMatchesOpenApi(den($this->employee, 'GET', '/harassment-prevention-training'), 'get', '/harassment-prevention-training', 403);
});

it('DEN-8 · el puerto de la autoridad recibe la comunicación sin identidad por el outbox', function () {
    $id = denCase('sexual_harassment');
    den($this->ana, 'POST', "/grievances/{$id}/admit", [])->assertOk();
    TenancyScope::runAs(DEN_TENANT, function (): void {
        $event = DB::table('outbox_events')->where('event_type', DomainEventTypes::GRIEVANCE_AUTHORITY_COMMUNICATION_PREPARED)->first();
        expect($event)->not->toBeNull()->and(array_keys(json_decode((string) $event->payload, true)))->toEqualCanonicalizing(['communication_id', 'kind', 'legal_entity_id', 'due_on']);
    });
});
