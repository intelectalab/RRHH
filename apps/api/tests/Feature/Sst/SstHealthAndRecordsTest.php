<?php

/**
 * SST-5 · SST-6 · SST-8 · SST-9 · Exámenes médicos, capacitaciones y plan anual, registros obligatorios y tablero.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Marta (jefa) y Juan (su reporte) trabajan en la Sede Lima; Rosa es
 * la responsable de SST (médico ocupacional en este escenario).
 */

use App\Modules\Sst\Application\OccupationalExams;
use App\Modules\Sst\Application\Records;
use App\Modules\Sst\Application\Trainings;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const SSH_TENANT = 'aaaaaaaa-5572-4000-8000-00000000000a';
const SSH_OTHER = 'bbbbbbbb-5572-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Storage::fake(config('files.disk', 's3'));
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    F::tenant(SSH_TENANT, 'ssh-org');
    F::tenant(SSH_OTHER, 'ssh-otra');
    $this->org = F::organization(SSH_TENANT);
    $this->sst = F::user(SSH_TENANT, 'sst');
    $this->hr = F::user(SSH_TENANT, 'rrhh');
    $this->boss = F::user(SSH_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(SSH_TENANT, 'empleado', $this->org['person']);
    $this->auditor = F::user(SSH_TENANT, 'auditor');
    $this->outsider = F::user(SSH_OTHER, 'sst');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function ssh($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

it('SST-5 · RRHH ve solo aptitud y restricciones; el resultado es del médico y cada lectura queda registrada', function (): void {
    $r = ssh($this->sst, 'POST', '/sst/medical-exams', ['employment_id' => $this->org['employment'], 'kind' => 'periodic', 'exam_on' => '2026-12-01',
        'provider' => 'Clínica Ocupacional', 'aptitude' => 'fit_with_restrictions', 'restrictions' => 'No cargar más de 10 kg']);
    $this->assertMatchesOpenApi($r, 'POST', '/sst/medical-exams', 201);
    $id = $r->json('data.id');
    // Periodicidad del parámetro de la organización (24 meses) y conservación del parámetro legal (20 años).
    expect($r->json('data.next_exam_on'))->toBe('2028-12-01')->and($r->json('data.retention_until'))->toBe('2046-12-01');

    $up = test()->withHeaders(['X-Tenant-Id' => SSH_TENANT, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])->actingAs($this->sst, 'ayni')
        ->post("/api/v1/sst/medical-exams/{$id}/file", ['file' => UploadedFile::fake()->create('resultado.pdf', 20, 'application/pdf')]);
    $this->assertMatchesOpenApi($up, 'POST', '/sst/medical-exams/{id}/file', 200);
    expect($up->json('data.results_file_id'))->not->toBeNull();

    $hr = ssh($this->hr, 'GET', '/sst/medical-fitness');
    $this->assertMatchesOpenApi($hr, 'GET', '/sst/medical-fitness', 200);
    expect($hr->json('data.0.aptitude'))->toBe('fit_with_restrictions')->and($hr->json('data.0.restrictions'))->toBe('No cargar más de 10 kg')
        ->and($hr->json('data.0'))->not->toHaveKey('results_file_id')->not->toHaveKey('clinical_notes');
    $hrDetail = ssh($this->hr, 'GET', "/sst/medical-exams/{$id}");
    $this->assertMatchesOpenApi($hrDetail, 'GET', '/sst/medical-exams/{id}', 403);
    expect(ssh($this->hr, 'GET', "/sst/medical-exams/{$id}/file")->status())->toBe(403);

    $doc = ssh($this->sst, 'GET', "/sst/medical-exams/{$id}");
    $this->assertMatchesOpenApi($doc, 'GET', '/sst/medical-exams/{id}', 200);
    expect($doc->json('data.results_file_id'))->not->toBeNull();
    $file = ssh($this->sst, 'GET', "/sst/medical-exams/{$id}/file");
    $file->assertOk();

    TenancyScope::runAs(SSH_TENANT, function () use ($id): void {
        $logs = DB::table('data_access_logs')->where('entity_type', 'MedicalExam')->where('entity_id', $id)->get();
        expect($logs->where('user_id', $this->hr->id)->count())->toBeGreaterThan(0)
            ->and($logs->where('user_id', $this->sst->id)->where('access_kind', 'download')->count())->toBe(1)
            ->and($logs->every(fn ($l) => $l->subject_person_id === $this->org['person']))->toBeTrue();
        // La auditoría no copia datos de salud.
        expect(DB::table('audit_events')->where('entity_id', $id)->value('after_data'))->not->toContain('10 kg');
    });

    // El detalle clínico no se guarda si la organización no lo activó.
    $clin = ssh($this->sst, 'POST', '/sst/medical-exams', ['employment_id' => $this->org['employment'], 'kind' => 'special', 'exam_on' => '2026-12-02', 'aptitude' => 'fit', 'clinical_notes' => 'Presión alta']);
    $this->assertMatchesOpenApi($clin, 'POST', '/sst/medical-exams', 422);
    $bad = ssh($this->sst, 'POST', '/sst/medical-exams', ['employment_id' => $this->org['employment'], 'kind' => 'periodic', 'exam_on' => '2026-12-02', 'aptitude' => 'fit_with_restrictions']);
    expect($bad->status())->toBe(422);
    expect(ssh($this->outsider, 'GET', "/sst/medical-exams/{$id}")->status())->toBe(404);
    expect(ssh($this->outsider, 'GET', '/sst/medical-fitness')->json('data'))->toBe([]);
});

it('SST-5 · programa, registra y lista por sede los exámenes por vencer; el jefe solo ve a su equipo', function (): void {
    $s = ssh($this->sst, 'POST', '/sst/medical-exams', ['employment_id' => $this->org['employment'], 'kind' => 'periodic', 'exam_on' => '2025-01-10']);
    $this->assertMatchesOpenApi($s, 'POST', '/sst/medical-exams', 201);
    $id = $s->json('data.id');
    expect($s->json('data.status'))->toBe('scheduled');
    $rec = ssh($this->sst, 'POST', "/sst/medical-exams/{$id}/record", ['aptitude' => 'fit', 'next_exam_on' => '2026-12-20']);
    $this->assertMatchesOpenApi($rec, 'POST', '/sst/medical-exams/{id}/record', 200);
    $again = ssh($this->sst, 'POST', "/sst/medical-exams/{$id}/record", ['aptitude' => 'fit']);
    $this->assertMatchesOpenApi($again, 'POST', '/sst/medical-exams/{id}/record', 409);
    ssh($this->sst, 'POST', '/sst/medical-exams', ['employment_id' => $this->org['bossEmployment'], 'kind' => 'periodic', 'exam_on' => '2025-01-10', 'aptitude' => 'fit', 'next_exam_on' => '2026-12-25'])->assertCreated();

    $exp = ssh($this->hr, 'GET', '/sst/medical-fitness/expiring');
    $this->assertMatchesOpenApi($exp, 'GET', '/sst/medical-fitness/expiring', 200);
    expect($exp->json('data.0.site_name'))->toBe('Sede Lima')->and($exp->json('data.0.count'))->toBe(2);
    $team = ssh($this->boss, 'GET', '/sst/medical-fitness/expiring');
    expect($team->json('data.0.count'))->toBe(1)->and($team->json('data.0.exams.0.employment_id'))->toBe($this->org['employment']);
    expect(ssh($this->employee, 'GET', '/sst/medical-fitness')->status())->toBe(403);

    // RN-SST-05 · Aviso una sola vez por examen.
    expect(TenancyScope::runAs(SSH_TENANT, fn () => app(OccupationalExams::class)->sweep()))->toBe(2)
        ->and(TenancyScope::runAs(SSH_TENANT, fn () => app(OccupationalExams::class)->sweep()))->toBe(0);
    expect(TenancyScope::runAs(SSH_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::SST_EXAM_EXPIRING)->count()))->toBe(2);

    IdentityFixtures::disableModule(SSH_TENANT, 'sst');
    $off = ssh($this->hr, 'GET', '/sst/medical-fitness');
    $this->assertMatchesOpenApi($off, 'GET', '/sst/medical-fitness', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

it('SST-6 · capacitaciones con asistencia, registro anual por trabajador y faltantes con su jefe', function (): void {
    $t = ssh($this->sst, 'POST', '/sst/trainings', ['legal_entity_id' => $this->org['entity'], 'topic' => 'Uso de extintores', 'kind' => 'emergency',
        'mandatory' => true, 'planned_on' => '2026-12-05', 'hours' => '2.5', 'trainer' => 'Bomberos']);
    $this->assertMatchesOpenApi($t, 'POST', '/sst/trainings', 201);
    $id = $t->json('data.id');
    $hold = ssh($this->sst, 'POST', "/sst/trainings/{$id}/hold", ['held_on' => '2026-12-05', 'attendees' => [['employment_id' => $this->org['bossEmployment'], 'attended' => true, 'score' => 18]]]);
    $this->assertMatchesOpenApi($hold, 'POST', '/sst/trainings/{id}/hold', 200);
    expect($hold->json('data.attended_count'))->toBe(1);
    $again = ssh($this->sst, 'POST', "/sst/trainings/{$id}/hold", ['held_on' => '2026-12-05', 'attendees' => [['employment_id' => $this->org['employment']]]]);
    $this->assertMatchesOpenApi($again, 'POST', '/sst/trainings/{id}/hold', 409);

    $rec = ssh($this->sst, 'GET', '/sst/training-record?year=2026');
    $this->assertMatchesOpenApi($rec, 'GET', '/sst/training-record', 200);
    expect($rec->json('data.0.employment_id'))->toBe($this->org['bossEmployment'])->and($rec->json('data.0.hours'))->toBe('2.50');
    $gaps = ssh($this->sst, 'GET', '/sst/training-gaps');
    $this->assertMatchesOpenApi($gaps, 'GET', '/sst/training-gaps', 200);
    $juan = collect($gaps->json('data'))->firstWhere('employment_id', $this->org['employment']);
    expect($juan['manager_employment_id'])->toBe($this->org['bossEmployment'])->and($juan['manager_name'])->not->toBeNull();

    // Curso del módulo de aprendizaje: completar el curso marca la asistencia (idempotente).
    $course = TenancyScope::runAs(SSH_TENANT, fn () => (string) DB::table('courses')->insertGetId(['tenant_id' => SSH_TENANT, 'code' => 'SST-EXT', 'title' => 'Extintores', 'status' => 'published']));
    $t2 = ssh($this->sst, 'POST', '/sst/trainings', ['legal_entity_id' => $this->org['entity'], 'topic' => 'Extintores en línea', 'kind' => 'emergency', 'planned_on' => '2026-12-10', 'course_id' => $course]);
    TenancyScope::runAs(SSH_TENANT, function () use ($course): void {
        app(Trainings::class)->courseCompleted($course, $this->org['employment'], '2026-12-10', '17');
        app(Trainings::class)->courseCompleted($course, $this->org['employment'], '2026-12-10', '17');
    });
    $shown = ssh($this->sst, 'GET', '/sst/trainings/'.$t2->json('data.id'));
    expect($shown->json('data.status'))->toBe('held')->and($shown->json('data.attendees'))->toHaveCount(1);

    $bad = ssh($this->sst, 'POST', '/sst/trainings', ['topic' => 'x']);
    $this->assertMatchesOpenApi($bad, 'POST', '/sst/trainings', 422);
    expect(ssh($this->hr, 'POST', '/sst/trainings', ['topic' => 'x'])->status())->toBe(403);
    expect(ssh($this->outsider, 'GET', "/sst/trainings/{$id}")->status())->toBe(404);

    $d = ssh($this->sst, 'POST', '/sst/drills', ['legal_entity_id' => $this->org['entity'], 'kind' => 'earthquake', 'held_on' => '2026-11-15', 'participants_count' => 40]);
    $this->assertMatchesOpenApi($d, 'POST', '/sst/drills', 201);
});

it('SST-6 · el plan anual registra su cumplimiento por actividades', function (): void {
    $p = ssh($this->sst, 'POST', '/sst/programs', ['legal_entity_id' => $this->org['entity'], 'fiscal_year' => 2026, 'title' => 'Plan anual de SST 2026']);
    $this->assertMatchesOpenApi($p, 'POST', '/sst/programs', 201);
    $id = $p->json('data.id');
    $dup = ssh($this->sst, 'POST', '/sst/programs', ['legal_entity_id' => $this->org['entity'], 'fiscal_year' => 2026, 'title' => 'Otro']);
    $this->assertMatchesOpenApi($dup, 'POST', '/sst/programs', 409);
    $a = ssh($this->sst, 'POST', "/sst/programs/{$id}/activities", ['title' => 'Simulacro de sismo', 'planned_on' => '2026-11-15']);
    $this->assertMatchesOpenApi($a, 'POST', '/sst/programs/{id}/activities', 201);
    ssh($this->sst, 'POST', "/sst/programs/{$id}/activities", ['title' => 'Capacitación anual', 'planned_on' => '2026-12-20'])->assertCreated();
    $act = collect(ssh($this->sst, 'GET', "/sst/programs/{$id}")->json('data.activities'))->firstWhere('title', 'Simulacro de sismo');
    expect($act['status'])->toBe('overdue');
    $done = ssh($this->sst, 'POST', "/sst/program-activities/{$act['id']}/complete", ['done_on' => '2026-11-20']);
    $this->assertMatchesOpenApi($done, 'POST', '/sst/program-activities/{id}/complete', 200);
    expect($done->json('data.compliance_pct'))->toBe(50);
    $ap = ssh($this->sst, 'POST', "/sst/programs/{$id}/approve");
    $this->assertMatchesOpenApi($ap, 'POST', '/sst/programs/{id}/approve', 200);
    expect(ssh($this->sst, 'POST', "/sst/programs/{$id}/approve")->status())->toBe(409);
    expect(ssh($this->outsider, 'GET', "/sst/programs/{$id}")->status())->toBe(404);
});

it('SST-8 · exporta cada registro por periodo, también en formato simplificado, y avisa su conservación', function (): void {
    $cat = ssh($this->auditor, 'GET', '/sst/records');
    $this->assertMatchesOpenApi($cat, 'GET', '/sst/records', 200);
    expect(collect($cat->json('data'))->firstWhere('code', 'occupational_diseases')['retention_years'])->toBe(20);

    ssh($this->sst, 'POST', '/sst/incidents', ['kind' => 'work_accident', 'occurred_at' => '2026-12-02T10:00:00-05:00', 'legal_entity_id' => $this->org['entity'],
        'description' => 'Corte en la mano', 'severity' => 'disabling', 'lost_days' => 3])->assertCreated();
    $csv = ssh($this->auditor, 'GET', '/sst/records/download?code=accidents&from=2026-12-01&to=2026-12-31');
    $this->assertMatchesOpenApi($csv, 'GET', '/sst/records/download', 200);
    expect($csv->getContent())->toContain('Corte en la mano')->toContain('Días perdidos');
    $simple = ssh($this->auditor, 'GET', '/sst/records/download?code=accidents&from=2026-12-01&to=2026-12-31&format=simplified');
    expect(substr_count(strtok($simple->getContent(), "\n"), ','))->toBe(6);
    foreach (array_keys(Records::REGISTRIES) as $code) {
        expect(ssh($this->auditor, 'GET', "/sst/records/download?code={$code}&from=2026-01-01&to=2026-12-31")->status())->toBe(200);
    }
    $bad = ssh($this->auditor, 'GET', '/sst/records/download?code=accidents&from=2026-12-31&to=2026-12-01');
    $this->assertMatchesOpenApi($bad, 'GET', '/sst/records/download', 422);
    expect(ssh($this->hr, 'GET', '/sst/records')->status())->toBe(403);

    $eq = ssh($this->sst, 'POST', '/sst/safety-equipment', ['site_id' => $this->org['site'], 'kind' => 'extinguisher', 'code' => 'EXT-01', 'expires_on' => '2026-12-20']);
    $this->assertMatchesOpenApi($eq, 'POST', '/sst/safety-equipment', 201);
    $mon = ssh($this->sst, 'POST', '/sst/agent-monitorings', ['legal_entity_id' => $this->org['entity'], 'agent_kind' => 'physical', 'agent' => 'Ruido', 'measured_on' => '2026-11-01', 'exceeds_limit' => false]);
    $this->assertMatchesOpenApi($mon, 'POST', '/sst/agent-monitorings', 201);
    $au = ssh($this->sst, 'POST', '/sst/audits', ['legal_entity_id' => $this->org['entity'], 'audited_on' => '2026-10-01', 'kind' => 'external']);
    $this->assertMatchesOpenApi($au, 'POST', '/sst/audits', 201);
    $list = ssh($this->sst, 'GET', '/sst/safety-equipment');
    $this->assertMatchesOpenApi($list, 'GET', '/sst/safety-equipment', 200);
    expect(ssh($this->outsider, 'GET', '/sst/safety-equipment')->json('data'))->toBe([]);
});

it('SST-9 · el tablero calcula los índices con horas reales y junta los vencimientos', function (): void {
    ssh($this->sst, 'POST', '/sst/incidents', ['kind' => 'work_accident', 'occurred_at' => '2026-12-01T10:00:00-05:00', 'legal_entity_id' => $this->org['entity'],
        'site_id' => $this->org['site'], 'description' => 'Golpe en la cabeza', 'severity' => 'disabling', 'lost_days' => 4])->assertCreated();
    ssh($this->sst, 'POST', '/sst/safety-equipment', ['site_id' => $this->org['site'], 'kind' => 'first_aid_kit', 'code' => 'BOT-01', 'expires_on' => '2026-12-15'])->assertCreated();

    $d = ssh($this->sst, 'GET', '/sst/dashboard?legal_entity_id='.$this->org['entity'].'&from=2026-12-01&to=2026-12-10');
    $this->assertMatchesOpenApi($d, 'GET', '/sst/dashboard', 200);
    expect($d->json('data.indices.accidents'))->toBe(1)->and($d->json('data.indices.lost_days'))->toBe(4)
        ->and($d->json('data.days_without_accidents'))->toBe(10)
        ->and(collect($d->json('data.expirations'))->pluck('type')->all())->toContain('safety_equipment');
    // Sin horas reales (asistencia sin marcaciones calculadas) los índices no se estiman.
    if ($d->json('data.indices.hours_source') === 'unavailable') {
        expect($d->json('data.indices.frequency_index'))->toBeNull()->and($d->json('data.indices.explanation'))->not->toBe('');
    } else {
        expect($d->json('data.indices.hours_base'))->toBe(1000000);
    }
    $bad = ssh($this->sst, 'GET', '/sst/dashboard?from=2026-12-10&to=2026-12-01');
    $this->assertMatchesOpenApi($bad, 'GET', '/sst/dashboard', 422);
    expect(ssh($this->employee, 'GET', '/sst/dashboard')->status())->toBe(403);
    expect(ssh($this->outsider, 'GET', '/sst/dashboard')->json('data.indices.accidents'))->toBe(0);
});
