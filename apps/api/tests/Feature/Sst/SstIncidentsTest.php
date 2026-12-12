<?php

/**
 * SST-1 a SST-4 · Incidentes, IPERC, inspecciones y medidas correctivas.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Marta (jefa) y Juan (Operario, su reporte) trabajan en la Sede Lima.
 * Rosa es la responsable de SST; Luis, otro usuario de SST, verifica las medidas.
 */

use App\Modules\Sst\Application\CorrectiveActions;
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

const SST_TENANT = 'aaaaaaaa-5571-4000-8000-00000000000a';
const SST_OTHER = 'bbbbbbbb-5571-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Storage::fake(config('files.disk', 's3'));
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    F::tenant(SST_TENANT, 'sst-org');
    F::tenant(SST_OTHER, 'sst-otra');
    $this->org = F::organization(SST_TENANT);
    $this->sst = F::user(SST_TENANT, 'sst');
    $this->verifier = F::user(SST_TENANT, 'sst');
    $this->hr = F::user(SST_TENANT, 'rrhh');
    $this->employee = F::user(SST_TENANT, 'empleado', $this->org['person']);
    $this->auditor = F::user(SST_TENANT, 'auditor');
    $this->outsider = F::user(SST_OTHER, 'sst');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function sst($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function sstUpload($user, string $path, UploadedFile $file): TestResponse
{
    return test()->withHeaders(['X-Tenant-Id' => (string) $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->actingAs($user, 'ayni')->post('/api/v1'.$path, ['file' => $file]);
}

/**
 * Reporta una caída en el almacén con Juan lesionado.
 *
 * @param  array<string, mixed>  $extra
 */
function sstReport(object $t, array $extra = []): TestResponse
{
    return sst($t->sst, 'POST', '/sst/incidents', array_merge([
        'kind' => 'work_accident', 'occurred_at' => '2026-12-10T15:30:00-05:00', 'legal_entity_id' => $t->org['entity'], 'site_id' => $t->org['site'],
        'location' => 'Almacén', 'description' => 'Caída desde una escalera al reponer mercadería.',
        'people' => [['employment_id' => $t->org['employment'], 'role' => 'injured', 'body_part' => 'Muñeca', 'injury_description' => 'Esguince de muñeca derecha']],
    ], $extra));
}

it('SST-1 · reporta, clasifica, investiga, define medidas y cierra un accidente con su ciclo completo', function (): void {
    $r = sstReport($this);
    $this->assertMatchesOpenApi($r, 'POST', '/sst/incidents', 201);
    $id = $r->json('data.id');
    expect($r->json('data.number'))->toBe('SST-2026-00001')
        ->and($r->json('data.status'))->toBe('reported')
        ->and($r->json('data.retention_until'))->toBe('2036-12-10');

    // Regla 6 · La lesión es dato de salud: SST (médico ocupacional) la ve y queda registrada su lectura; RRHH no.
    $show = sst($this->sst, 'GET', "/sst/incidents/{$id}");
    $this->assertMatchesOpenApi($show, 'GET', '/sst/incidents/{id}', 200);
    expect($show->json('data.injury_details.0.injury_description'))->toBe('Esguince de muñeca derecha');
    expect(TenancyScope::runAs(SST_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'SstIncident')->where('entity_id', $id)->count()))->toBe(1);
    $hr = sst($this->hr, 'GET', "/sst/incidents/{$id}");
    expect($hr->json('data'))->not->toHaveKey('injury_details')->and($hr->json('data.people.0.body_part'))->toBe('Muñeca');

    $c = sst($this->sst, 'POST', "/sst/incidents/{$id}/classify", ['severity' => 'disabling', 'lost_days' => 5]);
    $this->assertMatchesOpenApi($c, 'POST', '/sst/incidents/{id}/classify', 200);
    expect($c->json('data.status'))->toBe('classified');

    $inv = sst($this->sst, 'POST', "/sst/incidents/{$id}/investigate", ['lead_user_id' => $this->sst->id, 'method' => 'árbol de causas']);
    $this->assertMatchesOpenApi($inv, 'POST', '/sst/incidents/{id}/investigate', 200);
    expect($inv->json('data.status'))->toBe('under_investigation');

    // Sin causas no se definen medidas (422).
    $bad = sst($this->sst, 'POST', "/sst/incidents/{$id}/define-measures", ['measures' => [['description' => 'x', 'responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-20']]]);
    $this->assertMatchesOpenApi($bad, 'POST', '/sst/incidents/{id}/define-measures', 422);

    $p = sst($this->sst, 'PATCH', "/sst/incidents/{$id}/investigation", ['root_causes' => 'Escalera sin mantenimiento', 'conclusions' => 'Falta de inspección de escaleras']);
    $this->assertMatchesOpenApi($p, 'PATCH', '/sst/incidents/{id}/investigation', 200);

    $m = sst($this->sst, 'POST', "/sst/incidents/{$id}/define-measures", ['measures' => [['description' => 'Reemplazar la escalera del almacén', 'responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-20']]]);
    $this->assertMatchesOpenApi($m, 'POST', '/sst/incidents/{id}/define-measures', 200);
    expect($m->json('data.status'))->toBe('actions_in_progress');

    // RN-SST-02 · No se cierra con medidas pendientes (409).
    $early = sst($this->sst, 'POST', "/sst/incidents/{$id}/close");
    $this->assertMatchesOpenApi($early, 'POST', '/sst/incidents/{id}/close', 409);
    expect($early->json('error.code'))->toBe('open_corrective_actions');

    // La medida tiene su tarea con seguimiento; se ejecuta con evidencia y la verifica otra persona.
    $action = sst($this->sst, 'GET', "/sst/incidents/{$id}")->json('data.corrective_actions.0');
    expect(TenancyScope::runAs(SST_TENANT, fn () => DB::table('hr_tasks')->where('id', $action['hr_task_id'])->value('assignee_user_id')))->toBe($this->hr->id);
    $noEvidence = sst($this->sst, 'POST', "/sst/corrective-actions/{$action['id']}/execute");
    $this->assertMatchesOpenApi($noEvidence, 'POST', '/sst/corrective-actions/{id}/execute', 422);
    $ev = sstUpload($this->sst, "/sst/corrective-actions/{$action['id']}/evidence", UploadedFile::fake()->image('escalera.jpg'));
    $this->assertMatchesOpenApi($ev, 'POST', '/sst/corrective-actions/{id}/evidence', 200);
    $done = sst($this->sst, 'POST', "/sst/corrective-actions/{$action['id']}/execute");
    $this->assertMatchesOpenApi($done, 'POST', '/sst/corrective-actions/{id}/execute', 200);
    expect($done->json('data.status'))->toBe('done');
    $ver = sst($this->verifier, 'POST', "/sst/corrective-actions/{$action['id']}/verify", ['notes' => 'Escalera nueva instalada']);
    $this->assertMatchesOpenApi($ver, 'POST', '/sst/corrective-actions/{id}/verify', 200);
    expect($ver->json('data.status'))->toBe('verified');

    $closed = sst($this->sst, 'POST', "/sst/incidents/{$id}/close");
    $this->assertMatchesOpenApi($closed, 'POST', '/sst/incidents/{id}/close', 200);
    expect($closed->json('data.status'))->toBe('closed');

    // Regla 3 · Transición inválida.
    $again = sst($this->sst, 'POST', "/sst/incidents/{$id}/dismiss", ['reason' => 'x']);
    $this->assertMatchesOpenApi($again, 'POST', '/sst/incidents/{id}/dismiss', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');

    // RN-SST-01 · Dentro del plazo de conservación no se elimina.
    $del = sst($this->sst, 'DELETE', "/sst/incidents/{$id}");
    $this->assertMatchesOpenApi($del, 'DELETE', '/sst/incidents/{id}', 409);
    expect($del->json('error.code'))->toBe('retention_active');

    TenancyScope::runAs(SST_TENANT, function () use ($id): void {
        expect(DB::table('outbox_events')->where('aggregate_id', $id)->pluck('event_type')->all())
            ->toContain(DomainEventTypes::SST_INCIDENT_REPORTED, DomainEventTypes::SST_INCIDENT_CLASSIFIED, DomainEventTypes::SST_INCIDENT_CLOSED);
        expect(DB::table('audit_events')->where('entity_id', $id)->where('action', 'sst_incident.closed')->exists())->toBeTrue();
    });
});

it('RN-SST-03 · un accidente mortal abre la notificación a la autoridad aunque el plazo legal esté por validar', function (): void {
    $id = sstReport($this)->json('data.id');
    $r = sst($this->sst, 'POST', "/sst/incidents/{$id}/classify", ['severity' => 'fatal']);
    expect($r->json('data.authority_due_at'))->toBeNull();
    $task = TenancyScope::runAs(SST_TENANT, fn () => DB::table('hr_tasks')->where('subject_type', 'sst_incident')->where('subject_id', $id)->first());
    expect($task->priority)->toBe('urgent')->and($task->description)->toContain('por validar');

    $n = sst($this->sst, 'POST', "/sst/incidents/{$id}/authority-notification", ['reported_at' => '2026-12-11T09:00:00-05:00', 'authority_reference' => 'MTPE-123']);
    $this->assertMatchesOpenApi($n, 'POST', '/sst/incidents/{id}/authority-notification', 200);
    expect($n->json('data.authority_reference'))->toBe('MTPE-123');
    expect(TenancyScope::runAs(SST_TENANT, fn () => DB::table('hr_tasks')->where('id', $task->id)->value('status')))->toBe('done');
});

it('RN-SST-12 · el reporte anónimo del portal no guarda quién lo hizo y el reenvío sin conexión no lo duplica', function (): void {
    $client = (string) Str::uuid();
    $body = ['kind' => 'incident', 'occurred_at' => '2026-12-11T04:00:00-05:00', 'description' => 'Cable suelto en el pasillo',
        'is_anonymous_report' => true, 'client_id' => $client];
    $r = sst($this->employee, 'POST', '/me/sst-incidents', $body);
    $this->assertMatchesOpenApi($r, 'POST', '/me/sst-incidents', 201);
    $again = sst($this->employee, 'POST', '/me/sst-incidents', $body);
    expect($again->json('data.id'))->toBe($r->json('data.id'));
    $row = TenancyScope::runAs(SST_TENANT, fn () => DB::table('sst_incidents')->where('id', $r->json('data.id'))->first());
    expect($row->legal_entity_id)->toBe($this->org['entity'])->and($row->reported_by_user_id)->toBeNull()->and($row->is_anonymous_report)->toBeTrue();
    expect(TenancyScope::runAs(SST_TENANT, fn () => DB::table('sst_incidents')->where('client_id', $client)->count()))->toBe(1);
});

it('SST-1 · valida, exige permiso y módulo, y aísla entre organizaciones', function (): void {
    $bad = sst($this->sst, 'POST', '/sst/incidents', ['kind' => 'otro', 'description' => '']);
    $this->assertMatchesOpenApi($bad, 'POST', '/sst/incidents', 422);
    $future = sstReport($this, ['occurred_at' => '2026-12-20T10:00:00-05:00']);
    expect($future->status())->toBe(422);

    $id = sstReport($this)->json('data.id');
    $forbidden = sst($this->employee, 'POST', "/sst/incidents/{$id}/classify", ['severity' => 'minor']);
    $this->assertMatchesOpenApi($forbidden, 'POST', '/sst/incidents/{id}/classify', 403);
    expect(sst($this->auditor, 'POST', "/sst/incidents/{$id}/close")->status())->toBe(403);

    $other = sst($this->outsider, 'GET', "/sst/incidents/{$id}");
    $this->assertMatchesOpenApi($other, 'GET', '/sst/incidents/{id}', 404);
    expect(sst($this->outsider, 'GET', '/sst/incidents')->json('data'))->toBe([]);

    IdentityFixtures::disableModule(SST_TENANT, 'sst');
    $off = sst($this->sst, 'GET', '/sst/incidents');
    $this->assertMatchesOpenApi($off, 'GET', '/sst/incidents', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

it('RN-SST-06 · la medida vencida pasa a vencida, avisa y se escala tras el parámetro; el responsable no se verifica a sí mismo', function (): void {
    $a = sst($this->sst, 'POST', '/sst/corrective-actions', ['source_type' => 'other', 'description' => 'Señalizar la zona de carga', 'responsible_user_id' => $this->sst->id,
        'due_on' => '2026-12-12', 'legal_entity_id' => $this->org['entity']]);
    $this->assertMatchesOpenApi($a, 'POST', '/sst/corrective-actions', 201);
    $id = $a->json('data.id');
    $past = sst($this->sst, 'POST', '/sst/corrective-actions', ['source_type' => 'other', 'description' => 'x', 'responsible_user_id' => $this->sst->id, 'due_on' => '2026-12-01']);
    $this->assertMatchesOpenApi($past, 'POST', '/sst/corrective-actions', 422);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00:00'));
    $r = TenancyScope::runAs(SST_TENANT, fn () => app(CorrectiveActions::class)->sweep());
    expect($r['expired'])->toBe(1);
    expect(sst($this->sst, 'GET', "/sst/corrective-actions/{$id}")->json('data.status'))->toBe('overdue');
    $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00'));
    $r = TenancyScope::runAs(SST_TENANT, fn () => app(CorrectiveActions::class)->sweep());
    expect($r['escalated'])->toBe(1);

    TenancyScope::runAs(SST_TENANT, function () use ($id): void {
        DB::table('corrective_actions')->where('id', $id)->update(['evidence_file_id' => null]);
    });
    $file = sstUpload($this->sst, "/sst/corrective-actions/{$id}/evidence", UploadedFile::fake()->create('acta.pdf', 10, 'application/pdf'));
    expect($file->status())->toBe(200);
    sst($this->sst, 'POST', "/sst/corrective-actions/{$id}/execute")->assertOk();
    $self = sst($this->sst, 'POST', "/sst/corrective-actions/{$id}/verify");
    $this->assertMatchesOpenApi($self, 'POST', '/sst/corrective-actions/{id}/verify', 409);
    expect($self->json('error.code'))->toBe('self_verification');
    $reject = sst($this->verifier, 'POST', "/sst/corrective-actions/{$id}/reject-verification", ['reason' => 'La señal no es visible']);
    $this->assertMatchesOpenApi($reject, 'POST', '/sst/corrective-actions/{id}/reject-verification', 200);
    expect($reject->json('data.status'))->toBe('in_progress');
    $discard = sst($this->hr, 'POST', "/sst/corrective-actions/{$id}/discard", ['reason' => 'x']);
    $this->assertMatchesOpenApi($discard, 'POST', '/sst/corrective-actions/{id}/discard', 403);
    expect(sst($this->outsider, 'GET', "/sst/corrective-actions/{$id}")->status())->toBe(404);
    expect(sst($this->sst, 'GET', '/sst/corrective-actions?filter[status]=in_progress')->json('meta.total'))->toBe(1);
});

it('SST-2 · la matriz IPERC calcula el nivel con la metodología vigente y versiona al aprobar', function (): void {
    $method = sst($this->sst, 'GET', '/sst/iperc-methodology');
    $this->assertMatchesOpenApi($method, 'GET', '/sst/iperc-methodology', 200);
    expect($method->json('data.probability_max'))->toBe(12);

    $r = sst($this->sst, 'POST', '/sst/risk-matrices', ['legal_entity_id' => $this->org['entity'], 'site_id' => $this->org['site'], 'title' => 'IPERC Almacén',
        'items' => [['activity' => 'Reposición', 'hazard' => 'Trabajo en altura', 'risk' => 'Caída', 'probability' => 6, 'severity' => 3, 'required_ppe' => 'Arnés']]]);
    $this->assertMatchesOpenApi($r, 'POST', '/sst/risk-matrices', 201);
    $id = $r->json('data.id');
    expect($r->json('data.items.0.risk_index'))->toBe(18)->and($r->json('data.items.0.risk_level'))->toBe('important');

    $bad = sst($this->sst, 'PATCH', "/sst/risk-matrices/{$id}", ['items' => [['activity' => 'x', 'hazard' => 'y', 'risk' => 'z', 'probability' => 99, 'severity' => 1]]]);
    $this->assertMatchesOpenApi($bad, 'PATCH', '/sst/risk-matrices/{id}', 422);

    $ok = sst($this->sst, 'POST', "/sst/risk-matrices/{$id}/approve");
    $this->assertMatchesOpenApi($ok, 'POST', '/sst/risk-matrices/{id}/approve', 200);
    expect($ok->json('data.status'))->toBe('approved')->and($ok->json('data.methodology.levels'))->toHaveCount(5);
    $edit = sst($this->sst, 'PATCH', "/sst/risk-matrices/{$id}", ['title' => 'Otro']);
    expect($edit->status())->toBe(409);

    $v2 = sst($this->sst, 'POST', "/sst/risk-matrices/{$id}/new-version");
    $this->assertMatchesOpenApi($v2, 'POST', '/sst/risk-matrices/{id}/new-version', 201);
    $v2id = $v2->json('data.id');
    expect($v2->json('data.version'))->toBe(2)->and($v2->json('data.items'))->toHaveCount(1);
    sst($this->sst, 'POST', "/sst/risk-matrices/{$v2id}/approve")->assertOk();
    expect(sst($this->sst, 'GET', "/sst/risk-matrices/{$id}")->json('data.status'))->toBe('superseded');
    $versions = sst($this->sst, 'GET', "/sst/risk-matrices/{$id}/versions");
    $this->assertMatchesOpenApi($versions, 'GET', '/sst/risk-matrices/{id}/versions', 200);
    expect($versions->json('meta.total'))->toBe(2);

    $again = sst($this->sst, 'POST', "/sst/risk-matrices/{$id}/approve");
    $this->assertMatchesOpenApi($again, 'POST', '/sst/risk-matrices/{id}/approve', 409);
    expect(sst($this->hr, 'POST', '/sst/risk-matrices', ['title' => 'x'])->status())->toBe(403);
    expect(sst($this->outsider, 'GET', "/sst/risk-matrices/{$id}")->status())->toBe(404);
});

it('SST-3 · la inspección hecha sin conexión se sincroniza una sola vez y cada hallazgo puede generar su medida', function (): void {
    $tpl = sst($this->sst, 'POST', '/sst/checklist-templates', ['name' => 'Almacén', 'inspection_kind' => 'planned',
        'items' => [['key' => 'extintor', 'label' => 'Extintor vigente', 'required' => true], ['key' => 'orden', 'label' => 'Orden y limpieza']]]);
    $this->assertMatchesOpenApi($tpl, 'POST', '/sst/checklist-templates', 201);
    $i = sst($this->sst, 'POST', '/sst/inspections', ['legal_entity_id' => $this->org['entity'], 'site_id' => $this->org['site'], 'kind' => 'planned',
        'inspected_on' => '2026-12-11', 'sst_checklist_template_id' => $tpl->json('data.id'), 'client_id' => (string) Str::uuid()]);
    $this->assertMatchesOpenApi($i, 'POST', '/sst/inspections', 201);
    $id = $i->json('data.id');

    $missing = sst($this->sst, 'POST', "/sst/inspections/{$id}/complete", ['answers' => [['key' => 'orden', 'result' => 'ok']]]);
    $this->assertMatchesOpenApi($missing, 'POST', '/sst/inspections/{id}/complete', 422);

    $finding = (string) Str::uuid();
    $body = ['client_id' => $i->json('data.client_id') ?? null, 'answers' => [['key' => 'extintor', 'result' => 'not_ok', 'note' => 'Vencido'], ['key' => 'orden', 'result' => 'ok']],
        'findings' => [['client_id' => $finding, 'description' => 'Extintor vencido', 'kind' => 'unsafe_condition', 'risk_level' => 'moderate',
            'corrective_action' => ['responsible_user_id' => $this->sst->id, 'due_on' => '2026-12-18']]]];
    $done = sst($this->sst, 'POST', "/sst/inspections/{$id}/complete", $body);
    $this->assertMatchesOpenApi($done, 'POST', '/sst/inspections/{id}/complete', 200);
    expect($done->json('data.status'))->toBe('done')->and($done->json('data.findings.0.corrective_action_id'))->not->toBeNull();

    // Segundo hallazgo con el mismo client_id: no se duplica.
    $f = sst($this->sst, 'POST', "/sst/inspections/{$id}/findings", ['client_id' => $finding, 'description' => 'Extintor vencido', 'kind' => 'unsafe_condition']);
    $this->assertMatchesOpenApi($f, 'POST', '/sst/inspections/{id}/findings', 201);
    expect(sst($this->sst, 'GET', "/sst/inspections/{$id}")->json('data.findings_count'))->toBe(1);

    $f2 = sst($this->sst, 'POST', "/sst/inspections/{$id}/findings", ['description' => 'Pasillo obstruido', 'kind' => 'unsafe_act']);
    $fid = $f2->json('data.id');
    $photo = sstUpload($this->sst, "/sst/inspection-findings/{$fid}/photo", UploadedFile::fake()->image('pasillo.jpg'));
    $this->assertMatchesOpenApi($photo, 'POST', '/sst/inspection-findings/{id}/photo', 200);
    $ca = sst($this->sst, 'POST', "/sst/inspection-findings/{$fid}/corrective-action", ['responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-15']);
    $this->assertMatchesOpenApi($ca, 'POST', '/sst/inspection-findings/{id}/corrective-action', 201);
    $dup = sst($this->sst, 'POST', "/sst/inspection-findings/{$fid}/corrective-action", ['responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-15']);
    $this->assertMatchesOpenApi($dup, 'POST', '/sst/inspection-findings/{id}/corrective-action', 409);

    $cancel = sst($this->sst, 'POST', "/sst/inspections/{$id}/cancel", ['reason' => 'x']);
    $this->assertMatchesOpenApi($cancel, 'POST', '/sst/inspections/{id}/cancel', 409);
    expect(sst($this->hr, 'POST', "/sst/inspections/{$id}/complete")->status())->toBe(403);
    expect(sst($this->outsider, 'POST', "/sst/inspection-findings/{$fid}/corrective-action", [])->status())->toBe(404);
    expect(TenancyScope::runAs(SST_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::SST_INSPECTION_COMPLETED)->where('aggregate_id', $id)->count()))->toBe(1);

    $arch = sst($this->sst, 'POST', '/sst/checklist-templates/'.$tpl->json('data.id').'/archive');
    $this->assertMatchesOpenApi($arch, 'POST', '/sst/checklist-templates/{id}/archive', 200);
    expect(sst($this->sst, 'POST', '/sst/checklist-templates/'.$tpl->json('data.id').'/archive')->status())->toBe(409);
});
