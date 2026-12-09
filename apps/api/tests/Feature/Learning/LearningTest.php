<?php

/**
 * LMS-1 a LMS-8 · Aprendizaje y plan anual. Hoy (travelTo): lunes 2 de marzo de 2026.
 * RRHH arma y asigna cursos; Juan (empleado) los cursa desde el portal; Marta (jefa, manager) ve a su equipo.
 */

use App\Modules\Learning\Application\Enrollments;
use App\Shared\Files\FileService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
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

const LMS_TENANT = 'aaaaaaaa-7590-4000-8000-00000000000a';
const LMS_OTHER = 'bbbbbbbb-7590-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Storage::fake('s3');
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    TenancyScope::clear();
    F::tenant(LMS_TENANT, 'lms-org');
    F::tenant(LMS_OTHER, 'lms-otra');
    $this->org = F::organization(LMS_TENANT);
    $this->hr = F::user(LMS_TENANT, 'rrhh');
    $this->admin = F::user(LMS_TENANT, 'admin_empresa');
    $this->boss = F::user(LMS_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(LMS_TENANT, 'empleado', $this->org['person']);
    $this->other = F::user(LMS_OTHER, 'rrhh');
    [$this->unit, $this->profile] = TenancyScope::runAs(LMS_TENANT, fn (): array => [
        (string) DB::table('employment_assignments')->where('employment_id', $this->org['employment'])->value('org_unit_id'),
        (string) DB::table('employment_assignments')->where('employment_id', $this->org['employment'])->value('job_profile_id'),
    ]);
});

/**
 * @param  array<string, mixed>  $body
 */
function lms($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Subida multipart (campo file) con la sesión del usuario.
 */
function lmsUpload($user, string $path, UploadedFile $file): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();

    return test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => (string) $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/api/v1'.$path, ['file' => $file]);
}

function lmsFile(string $name, string $mime): string
{
    return TenancyScope::runAs(LMS_TENANT, fn (): string => (string) app(FileService::class)->upload('contenido', $name, $mime)->getKey());
}

/**
 * Curso publicado con dos lecciones (video y texto) y evaluación de dos preguntas (nota mínima 60, dos intentos).
 *
 * @return array{id: string, video: string, text: string}
 */
function lmsCourse(object $test, array $extra = []): array
{
    $c = lms($test->hr, 'POST', '/courses', ['code' => 'SST-01', 'title' => 'Inducción en seguridad', 'modality' => 'self_paced', 'duration_minutes' => 90,
        'is_mandatory' => true, 'validity_months' => 12, 'compliance_tag' => 'safety'] + $extra);
    $id = (string) $c->json('data.id');
    $video = (string) lms($test->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Riesgos del puesto', 'kind' => 'video', 'stored_file_id' => lmsFile('riesgos.mp4', 'video/mp4'), 'duration_minutes' => 30])->json('data.id');
    $text = (string) lms($test->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Uso de EPP', 'kind' => 'text', 'content' => 'Casco, lentes y botas en todo momento.'])->json('data.id');
    lms($test->hr, 'PUT', "/courses/{$id}/assessment", ['passing_score' => 60, 'max_attempts' => 2, 'shuffle' => true, 'questions' => [
        ['text' => '¿Qué EPP es obligatorio?', 'kind' => 'single', 'options' => ['casco', 'gorra'], 'correct_answer' => 'casco', 'points' => 1, 'explanation' => 'El casco protege la cabeza.'],
        ['text' => 'Se puede retirar el casco en planta', 'kind' => 'true_false', 'correct_answer' => false, 'points' => 1],
    ]])->assertOk();
    lms($test->hr, 'POST', "/courses/{$id}/publish")->assertOk();

    return ['id' => $id, 'video' => $video, 'text' => $text];
}

test('LMS-1 · LMS-2 · LMS-3 · cursos con lecciones reordenables y evaluación; un curso no publicado no lo ve el colaborador', function (): void {
    $cat = lms($this->hr, 'POST', '/course-categories', ['code' => 'SST', 'name' => 'Seguridad y salud']);
    $this->assertMatchesOpenApi($cat, 'post', '/course-categories', 201);
    $prov = lms($this->hr, 'POST', '/training-providers', ['name' => 'Capacita Perú SAC', 'tax_id' => '20123456789']);
    $this->assertMatchesOpenApi($prov, 'post', '/training-providers', 201);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/course-categories'), 'get', '/course-categories', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/training-providers'), 'get', '/training-providers', 200);

    $c = lms($this->hr, 'POST', '/courses', ['code' => 'EPP-01', 'title' => 'Uso de EPP', 'course_category_id' => $cat->json('data.id'), 'training_provider_id' => $prov->json('data.id'), 'duration_minutes' => 45]);
    $this->assertMatchesOpenApi($c, 'post', '/courses', 201);
    $id = (string) $c->json('data.id');
    expect($c->json('data.status'))->toBe('draft')->and($c->json('data.category_name'))->toBe('Seguridad y salud');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', '/courses', ['code' => 'EPP-01', 'title' => 'Repetido']), 'post', '/courses', 422);

    // Sin lecciones no se publica.
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$id}/publish"), 'post', '/courses/{id}/publish', 422);
    $a = lms($this->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Video', 'kind' => 'video', 'stored_file_id' => lmsFile('a.mp4', 'video/mp4')]);
    $this->assertMatchesOpenApi($a, 'post', '/courses/{id}/lessons', 201);
    $b = (string) lms($this->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Lectura', 'kind' => 'pdf', 'stored_file_id' => lmsFile('b.pdf', 'application/pdf')])->json('data.id');
    $l = (string) lms($this->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Norma', 'kind' => 'link', 'external_url' => 'https://www.gob.pe/sunafil'])->json('data.id');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Sin enlace', 'kind' => 'link']), 'post', '/courses/{id}/lessons', 422);
    // En borrador la lección de video se crea antes de subir el archivo, pero sin archivo no se publica.
    $pending = (string) lms($this->hr, 'POST', "/courses/{$id}/lessons", ['title' => 'Sin archivo', 'kind' => 'video'])->assertCreated()->json('data.id');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$id}/publish"), 'post', '/courses/{id}/publish', 422);
    lms($this->hr, 'DELETE', "/courses/{$id}/lessons/{$pending}")->assertOk();

    // Reordenar arrastrando: el nuevo orden se guarda tal cual.
    $order = [$l, (string) $a->json('data.id'), $b];
    $r = lms($this->hr, 'POST', "/courses/{$id}/lessons/reorder", ['lesson_ids' => $order]);
    $this->assertMatchesOpenApi($r, 'post', '/courses/{id}/lessons/reorder', 200);
    expect(array_column($r->json('data.lessons'), 'id'))->toBe($order);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$id}/lessons/reorder", ['lesson_ids' => [$l]]), 'post', '/courses/{id}/lessons/reorder', 422);
    $this->assertMatchesOpenApi(lms($this->hr, 'PATCH', "/courses/{$id}/lessons/{$l}", ['title' => 'Norma SUNAFIL']), 'patch', '/courses/{id}/lessons/{lesson_id}', 200);
    // Reemplazar el archivo de una lección de PDF; una lección de enlace no lleva archivo.
    $before = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('course_lessons')->where('id', $b)->value('stored_file_id'));
    $up = lmsUpload($this->hr, "/courses/{$id}/lessons/{$b}/file", UploadedFile::fake()->createWithContent('lectura-v2.pdf', "%PDF-1.4\n% lectura\n"));
    $this->assertMatchesOpenApi($up, 'post', '/courses/{id}/lessons/{lesson_id}/file', 200);
    expect(TenancyScope::runAs(LMS_TENANT, fn () => DB::table('course_lessons')->where('id', $b)->value('stored_file_id')))->not->toBe($before)->not->toBeNull();
    $this->assertMatchesOpenApi(lmsUpload($this->hr, "/courses/{$id}/lessons/{$l}/file", UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n")), 'post', '/courses/{id}/lessons/{lesson_id}/file', 422);
    $this->assertMatchesOpenApi(lmsUpload($this->employee, "/courses/{$id}/lessons/{$b}/file", UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n")), 'post', '/courses/{id}/lessons/{lesson_id}/file', 403);

    // Evaluación: nota mínima e intentos configurables; las respuestas correctas solo viajan al editor.
    $bad = lms($this->hr, 'PUT', "/courses/{$id}/assessment", ['questions' => [['text' => 'X', 'kind' => 'single', 'options' => ['a', 'b'], 'correct_answer' => 'c']]]);
    $this->assertMatchesOpenApi($bad, 'put', '/courses/{id}/assessment', 422);
    $ok = lms($this->hr, 'PUT', "/courses/{$id}/assessment", ['passing_score' => 70, 'max_attempts' => 3, 'shuffle' => true,
        'questions' => [['text' => '¿Casco?', 'kind' => 'multiple', 'options' => ['casco', 'lentes', 'gorra'], 'correct_answer' => ['casco', 'lentes']]]]);
    $this->assertMatchesOpenApi($ok, 'put', '/courses/{id}/assessment', 200);
    expect($ok->json('data.assessment.max_attempts'))->toBe(3)->and($ok->json('data.assessment.passing_score'))->toBe('70.00')
        ->and($ok->json('data.assessment.questions.0.correct_answer'))->toBe(['casco', 'lentes']);

    // Borrador: el colaborador no lo ve.
    expect(collect(lms($this->employee, 'GET', '/courses')->json('data'))->pluck('id')->all())->not->toContain($id);
    lms($this->employee, 'GET', "/courses/{$id}")->assertNotFound();
    $this->assertMatchesOpenApi(lms($this->employee, 'POST', '/courses', ['code' => 'X', 'title' => 'X']), 'post', '/courses', 403);

    $pub = lms($this->hr, 'POST', "/courses/{$id}/publish");
    $this->assertMatchesOpenApi($pub, 'post', '/courses/{id}/publish', 200);
    expect($pub->json('data.status'))->toBe('published')->and($pub->json('data.content_version'))->toBe(1);
    $seen = lms($this->employee, 'GET', "/courses/{$id}");
    $this->assertMatchesOpenApi($seen, 'get', '/courses/{id}', 200);
    expect($seen->json('data.assessment.questions'))->toBeNull();
    $this->assertMatchesOpenApi(lms($this->employee, 'GET', '/courses'), 'get', '/courses', 200);
    expect(collect(lms($this->employee, 'GET', '/courses')->json('data'))->pluck('id')->all())->toContain($id);

    // RN-LMS-05 · Cambiar el contenido de un curso publicado sube la versión.
    expect(lms($this->hr, 'DELETE', "/courses/{$id}/lessons/{$b}")->json('data.content_version'))->toBe(2);
    $this->assertMatchesOpenApi(lms($this->hr, 'PATCH', "/courses/{$id}", ['title' => 'Uso correcto de EPP']), 'patch', '/courses/{id}', 200);

    // Archivado: transición inválida para archivar otra vez.
    lms($this->hr, 'POST', "/courses/{$id}/archive")->assertOk();
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$id}/archive"), 'post', '/courses/{id}/archive', 409);

    // Aislamiento: otra organización no ve el curso.
    lms($this->other, 'GET', "/courses/{$id}")->assertNotFound();
});

test('LMS-2 · LMS-3 · LMS-4 · LMS-5 · el colaborador cursa, retoma donde quedó, rinde la evaluación y obtiene su certificado verificable', function (): void {
    $course = lmsCourse($this);
    $emp = $this->org['employment'];

    $assign = lms($this->hr, 'POST', "/courses/{$course['id']}/assign", ['target_kind' => 'individual', 'employment_ids' => [$emp], 'due_on' => '2026-03-31', 'is_mandatory' => true]);
    $this->assertMatchesOpenApi($assign, 'post', '/courses/{id}/assign', 200);
    expect($assign->json('data.created'))->toBe(1);
    // No duplica una inscripción abierta.
    expect(lms($this->hr, 'POST', "/courses/{$course['id']}/assign", ['target_kind' => 'individual', 'employment_ids' => [$emp]])->json('data.created'))->toBe(0);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$course['id']}/assign", ['target_kind' => 'org_unit']), 'post', '/courses/{id}/assign', 422);
    $enrollment = (string) $assign->json('data.enrollment_ids.0');

    $list = lms($this->hr, 'GET', '/enrollments?filter[course_id]='.$course['id']);
    $this->assertMatchesOpenApi($list, 'get', '/enrollments', 200);
    expect($list->json('data.0.is_mandatory'))->toBeTrue()->and($list->json('data.0.due_on'))->toBe('2026-03-31')->and($list->json('data.0.status'))->toBe('not_started');
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', "/enrollments/{$enrollment}"), 'get', '/enrollments/{id}', 200);

    $mine = lms($this->employee, 'GET', '/me/courses');
    $this->assertMatchesOpenApi($mine, 'get', '/me/courses', 200);
    expect($mine->json('data.assigned.0.id'))->toBe($enrollment);

    $start = lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/start");
    $this->assertMatchesOpenApi($start, 'post', '/me/enrollments/{id}/start', 200);
    expect($start->json('data.status'))->toBe('in_progress')->and($start->json('data.course_version'))->toBe(1);
    $this->assertMatchesOpenApi(lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/start"), 'post', '/me/enrollments/{id}/start', 409);

    // Video por URL firmada de corta vida; el avance guarda la posición para retomar.
    $content = lms($this->employee, 'GET', "/me/enrollments/{$enrollment}/lessons/{$course['video']}/content");
    $this->assertMatchesOpenApi($content, 'get', '/me/enrollments/{id}/lessons/{lesson_id}/content', 200);
    expect($content->json('data.url'))->toBeString()->and($content->json('data.expires_at'))->toBeString();
    $p = lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/lessons/{$course['video']}/progress", ['seconds_spent' => 300, 'position_seconds' => 312]);
    $this->assertMatchesOpenApi($p, 'post', '/me/enrollments/{id}/lessons/{lesson_id}/progress', 200);
    $detail = lms($this->employee, 'GET', "/me/enrollments/{$enrollment}");
    $this->assertMatchesOpenApi($detail, 'get', '/me/enrollments/{id}', 200);
    expect($detail->json('data.last_course_lesson_id'))->toBe($course['video'])
        ->and(collect($detail->json('data.lessons'))->firstWhere('id', $course['video'])['position_seconds'])->toBe(312);
    lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/lessons/{$course['video']}/progress", ['completed' => true])->assertOk();
    expect(lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/lessons/{$course['text']}/progress", ['completed' => true])->json('data.progress_pct'))->toBe(66);

    // Evaluación: preguntas sin respuesta correcta; primer intento desaprobado con retroalimentación.
    $att = lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts");
    $this->assertMatchesOpenApi($att, 'post', '/me/enrollments/{id}/attempts', 201);
    expect($att->json('data.questions'))->toHaveCount(2)->and($att->json('data.questions.0'))->not->toHaveKey('correct_answer');
    $byText = collect($att->json('data.questions'))->keyBy('text');
    $q1 = (string) $byText['¿Qué EPP es obligatorio?']['id'];
    $q2 = (string) $byText['Se puede retirar el casco en planta']['id'];
    $fail = lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts/{$att->json('data.id')}/submit", ['answers' => [$q1 => 'gorra', $q2 => true]]);
    $this->assertMatchesOpenApi($fail, 'post', '/me/enrollments/{id}/attempts/{attempt_id}/submit', 200);
    expect($fail->json('data.score'))->toBe('0.00')->and($fail->json('data.passed'))->toBeFalse()->and($fail->json('data.attempts_left'))->toBe(1)
        ->and(collect($fail->json('data.feedback'))->firstWhere('question_id', $q1)['explanation'])->toBe('El casco protege la cabeza.');
    $this->assertMatchesOpenApi(lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts/{$att->json('data.id')}/submit", ['answers' => []]), 'post', '/me/enrollments/{id}/attempts/{attempt_id}/submit', 409);

    $att2 = (string) lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts")->json('data.id');
    $pass = lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts/{$att2}/submit", ['answers' => [$q1 => 'casco', $q2 => false]]);
    expect($pass->json('data.score'))->toBe('100.00')->and($pass->json('data.passed'))->toBeTrue()->and($pass->json('data.enrollment_status'))->toBe('completed');
    $this->assertMatchesOpenApi(lms($this->employee, 'POST', "/me/enrollments/{$enrollment}/attempts"), 'post', '/me/enrollments/{id}/attempts', 409);

    // Certificado con código verificable y vigencia; archivado en el legajo.
    $certs = lms($this->employee, 'GET', '/me/certificates');
    $this->assertMatchesOpenApi($certs, 'get', '/me/certificates', 200);
    $cert = $certs->json('data.0');
    expect($cert['expires_on'])->toBe('2027-03-02')->and($cert['status'])->toBe('valid')->and($cert['has_file'])->toBeTrue();
    lms($this->employee, 'GET', "/me/certificates/{$cert['id']}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    lms($this->hr, 'GET', "/certificates/{$cert['id']}/file")->assertOk();
    expect(TenancyScope::runAs(LMS_TENANT, fn () => DB::table('documents')->where('employment_id', $emp)->where('subject_type', 'certificate')->where('visible_to_employee', true)->exists()))->toBeTrue();
    $verify = F::call(null, LMS_TENANT, 'GET', '/public/certificates/'.$cert['verification_code']);
    $this->assertMatchesOpenApi($verify, 'get', '/public/certificates/{code}', 200);
    expect($verify->json('data.status'))->toBe('valid')->and($verify->json('data.holder_name'))->toBe('Juan P.');
    F::call(null, LMS_OTHER, 'GET', '/public/certificates/'.$cert['verification_code'])->assertNotFound();

    // Revocar: la verificación lo muestra revocado.
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/certificates/{$cert['id']}/revoke", ['reason' => 'Emitido por error']), 'post', '/certificates/{id}/revoke', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/certificates/{$cert['id']}/revoke", ['reason' => 'Otra vez']), 'post', '/certificates/{id}/revoke', 409);
    expect(F::call(null, LMS_TENANT, 'GET', '/public/certificates/'.$cert['verification_code'])->json('data.status'))->toBe('revoked');
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/certificates'), 'get', '/certificates', 200);

    // Certificado externo con su archivo.
    $ext = lms($this->hr, 'POST', '/certificates', ['employment_id' => $emp, 'title' => 'Trabajos en altura', 'issued_on' => '2026-01-10', 'expires_on' => '2027-01-10',
        'issuer_name' => 'Capacita Perú SAC', 'stored_file_id' => lmsFile('altura.pdf', 'application/pdf')]);
    $this->assertMatchesOpenApi($ext, 'post', '/certificates', 201);
    expect($ext->json('data.is_external'))->toBeTrue();
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', '/certificates', ['employment_id' => $emp, 'title' => 'X', 'issued_on' => '2026-02-01', 'expires_on' => '2026-01-01']), 'post', '/certificates', 422);

    // La ficha muestra las capacitaciones; el inicio del portal, la tarjeta de cursos.
    $hist = lms($this->hr, 'GET', "/employments/{$emp}/learning");
    $this->assertMatchesOpenApi($hist, 'get', '/employments/{employment_id}/learning', 200);
    expect($hist->json('data.enrollments.0.status'))->toBe('completed')->and($hist->json('data.certificates'))->toHaveCount(2);

    // Aislamiento: la inscripción de A no existe para B ni para otro colaborador de A.
    lms($this->other, 'GET', "/enrollments/{$enrollment}")->assertNotFound();
    lms($this->boss, 'GET', "/me/enrollments/{$enrollment}")->assertNotFound();
});

test('LMS-5 · LMS-6 · reglas por puesto inscriben al nuevo ingreso; vencidos por jefe y unidad; al cesar se cancelan', function (): void {
    $course = lmsCourse($this);
    $rule = lms($this->hr, 'POST', '/course-assignment-rules', ['course_id' => $course['id'], 'target_kind' => 'job_profile', 'job_profile_id' => $this->profile, 'due_days' => 10]);
    $this->assertMatchesOpenApi($rule, 'post', '/course-assignment-rules', 201);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/course-assignment-rules'), 'get', '/course-assignment-rules', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/course-assignment-rules/'.$rule->json('data.id')), 'get', '/course-assignment-rules/{id}', 200);
    // Aplicada al crearla: las dos personas del puesto (Marta y Juan) quedan inscritas con su fecha límite.
    $enrolled = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('course_id', $course['id'])->pluck('due_on', 'employment_id')->all());
    expect($enrolled)->toHaveCount(2)->and((string) $enrolled[$this->org['employment']])->toBe('2026-03-12');

    // Un nuevo ingreso al puesto recibe el curso sin intervención (evento employee.hired).
    $new = TenancyScope::runAs(LMS_TENANT, function (): string {
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => LMS_TENANT, 'first_names' => 'Rosa', 'paternal_surname' => 'Nueva']);
        $emp = (string) DB::table('employments')->insertGetId(['tenant_id' => LMS_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'], 'employee_code' => 'ROSA', 'hire_date' => '2026-03-02', 'status' => 'active']);
        DB::table('employment_assignments')->insert(['tenant_id' => LMS_TENANT, 'employment_id' => $emp, 'job_profile_id' => $this->profile, 'org_unit_id' => $this->unit, 'site_id' => $this->org['site'], 'manager_employment_id' => $this->org['bossEmployment'], 'valid_from' => '2026-03-02']);

        return $emp;
    });
    $created = TenancyScope::runAs(LMS_TENANT, fn (): array => app(Enrollments::class)->applyRulesFor($new, true));
    expect($created)->toHaveCount(1);
    $row = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('employment_id', $new)->first());
    expect((bool) $row->is_mandatory)->toBeTrue()->and($row->source)->toBe('onboarding');
    expect(TenancyScope::runAs(LMS_TENANT, fn (): array => app(Enrollments::class)->applyRulesFor($new, true)))->toBe([]);

    $this->assertMatchesOpenApi(lms($this->hr, 'POST', '/course-assignment-rules/'.$rule->json('data.id').'/deactivate'), 'post', '/course-assignment-rules/{id}/deactivate', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', '/course-assignment-rules/'.$rule->json('data.id').'/deactivate'), 'post', '/course-assignment-rules/{id}/deactivate', 409);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', '/course-assignment-rules/'.$rule->json('data.id').'/apply'), 'post', '/course-assignment-rules/{id}/apply', 409);

    // RN-LMS-02 · Pasada la fecha límite, la tarea diaria las vence; el tablero las lista por jefe y unidad.
    $this->travelTo(CarbonImmutable::parse('2026-03-14 07:00:00'));
    Artisan::call('learning:sweep');
    $board = lms($this->hr, 'GET', '/learning-dashboard?group_by=manager');
    $this->assertMatchesOpenApi($board, 'get', '/learning-dashboard', 200);
    expect($board->json('data.totals.overdue'))->toBe(3)
        ->and(collect($board->json('data.overdue'))->firstWhere('employment_id', $this->org['employment'])['manager_name'])->toBe('Marta Prueba');
    expect(collect(lms($this->hr, 'GET', '/learning-dashboard?group_by=org_unit')->json('data.groups'))->firstWhere('key', $this->unit)['overdue'])->toBe(3);
    // La jefa ve a su equipo; el colaborador ve en su inicio el curso vencido.
    expect(collect(lms($this->boss, 'GET', '/enrollments')->json('data'))->pluck('employment_id')->all())->toContain($this->org['employment']);
    expect(collect(lms($this->employee, 'GET', '/me/home')->json('data.cards'))->firstWhere('key', 'courses')['data']['overdue'] ?? null)->toBe(1);
    // Vencido se completa fuera de plazo («completado con retraso»).
    $late = (string) TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('employment_id', $this->org['employment'])->value('id'));
    foreach ([$course['video'], $course['text']] as $lesson) {
        lms($this->employee, 'POST', "/me/enrollments/{$late}/lessons/{$lesson}/progress", ['completed' => true])->assertOk();
    }

    // RN-LMS-07 · Al cesar, las pendientes se cancelan; los certificados se conservan.
    $boss = $this->org['bossEmployment'];
    expect(TenancyScope::runAs(LMS_TENANT, fn (): int => app(Enrollments::class)->cancelForTermination($boss)))->toBe(1);
    $cancel = lms($this->hr, 'POST', "/enrollments/{$late}/cancel", ['reason' => 'x']);
    $this->assertMatchesOpenApi($cancel, 'post', '/enrollments/{id}/cancel', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/enrollments/{$late}/cancel", ['reason' => 'x']), 'post', '/enrollments/{id}/cancel', 409);
});

test('LMS-4 · RN-LMS-03 · un certificado con vigencia avisa antes de vencer y crea la inscripción de recertificación', function (): void {
    $course = lmsCourse($this);
    $emp = $this->org['employment'];
    $id = (string) lms($this->hr, 'POST', "/courses/{$course['id']}/assign", ['target_kind' => 'individual', 'employment_ids' => [$emp]])->json('data.enrollment_ids.0');
    TenancyScope::runAs(LMS_TENANT, fn () => app(Enrollments::class)->complete($id, null));
    $cert = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('certificates')->where('enrollment_id', $id)->first());
    expect((string) $cert->expires_on)->toBe('2027-03-02');

    $this->travelTo(CarbonImmutable::parse('2027-02-10 07:00:00'));
    Artisan::call('learning:sweep');
    $after = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('certificates')->where('id', $cert->id)->first());
    expect($after->expiry_notified_at)->not->toBeNull()->and($after->recertification_enrollment_id)->not->toBeNull();
    $recert = TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('id', $after->recertification_enrollment_id)->first());
    expect($recert->status)->toBe('not_started')->and((string) $recert->due_on)->toBe('2027-03-02')->and($recert->source)->toBe('compliance');
    expect(lms($this->hr, 'GET', '/certificates?filter[status]=expiring')->json('data.0.id'))->toBe((string) $cert->id);
    // Idempotente: una segunda pasada no crea otra.
    Artisan::call('learning:sweep');
    expect(TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('course_id', $course['id'])->count()))->toBe(2);
});

test('LMS-7 · LMS-8 · plan anual con presupuesto por unidad y curso, aprobación y comparativo con una capacitación externa', function (): void {
    $course = lmsCourse($this);
    $plan = lms($this->hr, 'POST', '/training-plans', ['name' => 'Plan 2026', 'fiscal_year' => 2026, 'legal_entity_id' => $this->org['entity'], 'budget_amount' => ['amount' => '5000.00', 'currency' => 'PEN']]);
    $this->assertMatchesOpenApi($plan, 'post', '/training-plans', 201);
    $pid = (string) $plan->json('data.id');
    $this->assertMatchesOpenApi(lms($this->admin, 'POST', "/training-plans/{$pid}/approve"), 'post', '/training-plans/{id}/approve', 422);

    $sug = lms($this->hr, 'GET', "/training-plans/{$pid}/suggestions");
    $this->assertMatchesOpenApi($sug, 'get', '/training-plans/{id}/suggestions', 200);
    expect(collect($sug->json('data.mandatory'))->firstWhere('course_id', $course['id'])['pending_people'])->toBe(2);

    $item = lms($this->hr, 'POST', "/training-plans/{$pid}/items", ['course_id' => $course['id'], 'org_unit_id' => $this->unit, 'planned_participants' => 2,
        'planned_hours' => 6, 'planned_cost' => ['amount' => '6000.00', 'currency' => 'PEN'], 'planned_month' => 3]);
    $this->assertMatchesOpenApi($item, 'post', '/training-plans/{id}/items', 201);
    $iid = (string) $item->json('data.id');
    expect($item->json('data.title'))->toBe('Inducción en seguridad');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-plans/{$pid}/items", ['planned_hours' => 1]), 'post', '/training-plans/{id}/items', 422);
    // RN · El costo planificado no puede superar el presupuesto.
    expect(lms($this->admin, 'POST', "/training-plans/{$pid}/approve")->json('error.code'))->toBe('over_budget');
    $this->assertMatchesOpenApi(lms($this->hr, 'PATCH', "/training-plans/{$pid}/items/{$iid}", ['planned_cost' => ['amount' => '1200.00', 'currency' => 'PEN']]), 'patch', '/training-plans/{id}/items/{item_id}', 200);
    $extra = (string) lms($this->hr, 'POST', "/training-plans/{$pid}/items", ['title' => 'Charla de ergonomía', 'planned_participants' => 5, 'planned_cost' => ['amount' => '300.00', 'currency' => 'PEN']])->json('data.id');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-plans/{$pid}/items/{$extra}/cancel"), 'post', '/training-plans/{id}/items/{item_id}/cancel', 200);

    $view = lms($this->hr, 'GET', "/training-plans/{$pid}");
    $this->assertMatchesOpenApi($view, 'get', '/training-plans/{id}', 200);
    expect($view->json('data.totals.by_org_unit.0.planned_cost'))->toBe('1200.00')->and($view->json('data.totals.by_course.0.planned_cost'))->toBe('1200.00')
        ->and($view->json('data.totals.available_budget.amount'))->toBe('3800.00');

    // Solo el administrador aprueba (learning.training_plans.approve); el plan aprobado programa las actividades.
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-plans/{$pid}/approve"), 'post', '/training-plans/{id}/approve', 403);
    $ap = lms($this->admin, 'POST', "/training-plans/{$pid}/approve");
    $this->assertMatchesOpenApi($ap, 'post', '/training-plans/{id}/approve', 200);
    expect($ap->json('data.status'))->toBe('approved')->and(collect($ap->json('data.items'))->firstWhere('id', $iid)['status'])->toBe('scheduled');
    $this->assertMatchesOpenApi(lms($this->hr, 'PATCH', "/training-plans/{$pid}", ['name' => 'Otro']), 'patch', '/training-plans/{id}', 409);
    $this->assertMatchesOpenApi(lms($this->admin, 'POST', "/training-plans/{$pid}/approve"), 'post', '/training-plans/{id}/approve', 409);

    // Capacitación externa presencial con lista de asistencia y sustento.
    $s = lms($this->hr, 'POST', '/training-sessions', ['course_id' => $course['id'], 'training_plan_item_id' => $iid, 'title' => 'Inducción presencial',
        'starts_at' => '2026-03-05T09:00:00-05:00', 'ends_at' => '2026-03-05T12:00:00-05:00', 'location_text' => 'Sede Lima', 'org_unit_id' => $this->unit,
        'cost' => ['amount' => '1100.00', 'currency' => 'PEN']]);
    $this->assertMatchesOpenApi($s, 'post', '/training-sessions', 201);
    $sid = (string) $s->json('data.id');
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/training-sessions'), 'get', '/training-sessions', 200);
    $att = lms($this->hr, 'POST', "/training-sessions/{$sid}/attendance", ['attendees' => [
        ['employment_id' => $this->org['employment'], 'attended' => true], ['employment_id' => $this->org['bossEmployment'], 'attended' => false]]]);
    $this->assertMatchesOpenApi($att, 'post', '/training-sessions/{id}/attendance', 200);
    // Sin sustento no se da por realizada.
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-sessions/{$sid}/hold"), 'post', '/training-sessions/{id}/hold', 422);
    lms($this->hr, 'POST', "/training-sessions/{$sid}/attendance", ['attendees' => [['employment_id' => $this->org['employment'], 'attended' => true]],
        'evidence_file_id' => lmsFile('lista.pdf', 'application/pdf')])->assertOk();
    // El sustento también se sube directo (acta escaneada); queda auditado.
    $ev = lmsUpload($this->hr, "/training-sessions/{$sid}/evidence", UploadedFile::fake()->createWithContent('acta.pdf', "%PDF-1.4\n% acta\n"));
    $this->assertMatchesOpenApi($ev, 'post', '/training-sessions/{id}/evidence', 200);
    expect($ev->json('data.evidence_file_id'))->not->toBeNull();
    $held = lms($this->hr, 'POST', "/training-sessions/{$sid}/hold");
    $this->assertMatchesOpenApi($held, 'post', '/training-sessions/{id}/hold', 200);
    $this->assertMatchesOpenApi(lmsUpload($this->hr, "/training-sessions/{$sid}/evidence", UploadedFile::fake()->createWithContent('otra.pdf', "%PDF-1.4\n")), 'post', '/training-sessions/{id}/evidence', 409);
    expect($held->json('data.status'))->toBe('held')->and($held->json('data.attendees'))->toHaveCount(2);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-sessions/{$sid}/hold"), 'post', '/training-sessions/{id}/hold', 409);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', "/training-sessions/{$sid}"), 'get', '/training-sessions/{id}', 200);
    expect(TenancyScope::runAs(LMS_TENANT, fn () => DB::table('enrollments')->where('employment_id', $this->org['employment'])->where('course_id', $course['id'])->value('status')))->toBe('completed');
    expect(lms($this->hr, 'GET', "/training-plans/{$pid}")->json('data.status'))->toBe('in_progress');

    // Comparativo: desviación por curso y por unidad.
    $cmp = lms($this->hr, 'GET', "/training-plans/{$pid}/comparison");
    $this->assertMatchesOpenApi($cmp, 'get', '/training-plans/{id}/comparison', 200);
    $byCourse = collect($cmp->json('data.by_course'))->firstWhere('key', $course['id']);
    expect($byCourse['planned']['participants'])->toBe(2)->and($byCourse['executed']['participants'])->toBe(1)->and($byCourse['deviation']['participants'])->toBe(-1)
        ->and($byCourse['executed']['hours'])->toBe('3.00')->and($byCourse['deviation']['cost'])->toBe('-100.00')->and($byCourse['deviation']['cost_pct'])->toBe('-8.33');
    expect(collect($cmp->json('data.by_org_unit'))->firstWhere('key', $this->unit)['executed']['cost'])->toBe('1100.00');

    $this->assertMatchesOpenApi(lms($this->admin, 'POST', "/training-plans/{$pid}/close"), 'post', '/training-plans/{id}/close', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'GET', '/training-plans'), 'get', '/training-plans', 200);
    lms($this->other, 'GET', "/training-plans/{$pid}")->assertNotFound();
    // Una sesión cancelada no se puede volver a cancelar.
    $s2 = (string) lms($this->hr, 'POST', '/training-sessions', ['course_id' => $course['id'], 'starts_at' => '2026-04-01T09:00:00-05:00', 'ends_at' => '2026-04-01T10:00:00-05:00'])->json('data.id');
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-sessions/{$s2}/cancel"), 'post', '/training-sessions/{id}/cancel', 200);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/training-sessions/{$s2}/cancel"), 'post', '/training-sessions/{id}/cancel', 409);
});

test('LMS · el colaborador se inscribe en el catálogo; sin el módulo contratado responde module_not_enabled', function (): void {
    $course = lmsCourse($this);
    $enroll = lms($this->employee, 'POST', "/me/courses/{$course['id']}/enroll");
    $this->assertMatchesOpenApi($enroll, 'post', '/me/courses/{course_id}/enroll', 201);
    expect($enroll->json('data.source'))->toBe('self_enrolled');
    $this->assertMatchesOpenApi(lms($this->employee, 'POST', "/me/courses/{$course['id']}/enroll"), 'post', '/me/courses/{course_id}/enroll', 409);
    $this->assertMatchesOpenApi(lms($this->hr, 'POST', "/courses/{$course['id']}/remind"), 'post', '/courses/{id}/remind', 200);
    $this->assertMatchesOpenApi(lms($this->employee, 'GET', '/learning-dashboard'), 'get', '/learning-dashboard', 200);
    expect(lms($this->employee, 'GET', '/learning-dashboard')->json('data.totals.total'))->toBe(1);

    IdentityFixtures::disableModule(LMS_TENANT, 'learning');
    $off = lms($this->hr, 'GET', '/courses');
    $this->assertMatchesOpenApi($off, 'get', '/courses', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    F::call(null, LMS_TENANT, 'GET', '/public/certificates/XXXX-XXXX-XXXX')->assertNotFound();
});
