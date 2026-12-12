<?php

/**
 * PRI-1 a PRI-7 · Protección de datos personales: consentimientos versionados, solicitudes de derechos con plazo,
 * registro de tratamientos e inventario, incidentes, evaluaciones de impacto, retención con retención por litigio e
 * historial de accesos.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Juan es colaborador de la empresa; Marta es su jefa.
 */

use App\Modules\Attendance\Application\SelfieConsent;
use App\Modules\Privacy\Application\Alerts;
use App\Modules\Recruiting\Application\Candidates;
use App\Shared\Exports\ExportRegistry;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const PRI_TENANT = 'aaaaaaaa-0071-4000-8000-00000000000a';
const PRI_OTHER = 'bbbbbbbb-0071-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    F::tenant(PRI_TENANT, 'pri-org');
    F::tenant(PRI_OTHER, 'pri-otra');
    $this->org = F::organization(PRI_TENANT);
    $this->admin = F::user(PRI_TENANT, 'admin_empresa');
    $this->hr = F::user(PRI_TENANT, 'rrhh');
    $this->auditor = F::user(PRI_TENANT, 'auditor');
    $this->employee = F::user(PRI_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(PRI_OTHER, 'admin_empresa');
    $this->entity = $this->org['entity'];
});

afterEach(function (): void {
    TenancyScope::clear();
});

/** @param  array<string, mixed>  $body */
function pri($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function priDispatch(string $like): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(PRI_TENANT, fn () => OutboxEvent::query()->where('event_type', 'like', $like)->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

/** Finalidad con texto publicado. */
function priPurpose(object $t, string $code = 'beneficios_salud'): string
{
    $p = pri($t->admin, 'POST', '/privacy/purposes', ['code' => $code, 'name' => 'Programa de beneficios de salud', 'legal_basis' => 'consent',
        'data_categories' => ['identification', 'health']]);
    expect($p->status())->toBe(201, (string) $p->getContent());
    $text = pri($t->admin, 'POST', '/privacy/consent-texts', ['processing_purpose_id' => $p->json('data.id'), 'version' => '1.0', 'body' => 'Autorizo el tratamiento de mis datos para el programa.']);
    expect($text->status())->toBe(201, (string) $text->getContent());
    pri($t->admin, 'POST', '/privacy/consent-texts/'.$text->json('data.id').'/publish')->assertOk();

    return (string) $p->json('data.id');
}

it('PRI-1 · el consentimiento guarda el texto y la versión aceptados; la revocación detiene el tratamiento y queda registrada', function (): void {
    $bad = pri($this->admin, 'POST', '/privacy/purposes', ['code' => 'x', 'name' => 'X', 'legal_basis' => 'capricho']);
    $this->assertMatchesOpenApi($bad, 'post', '/privacy/purposes', 422);
    $purpose = priPurpose($this);
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/purposes'), 'get', '/privacy/purposes', 200);

    // Un texto publicado no cambia: la corrección es una versión nueva.
    $texts = pri($this->admin, 'GET', '/privacy/consent-texts?processing_purpose_id='.$purpose);
    $this->assertMatchesOpenApi($texts, 'get', '/privacy/consent-texts', 200);
    $published = $texts->json('data.0');
    expect($published['status'])->toBe('published')->and($published['text_hash'])->toBe(hash('sha256', 'Autorizo el tratamiento de mis datos para el programa.'));
    $locked = pri($this->admin, 'PATCH', '/privacy/consent-texts/'.$published['id'], ['body' => 'Otro texto']);
    $this->assertMatchesOpenApi($locked, 'patch', '/privacy/consent-texts/{id}', 409);
    expect($locked->json('error.code'))->toBe('invalid_transition');

    // El colaborador ve la finalidad y consiente desde el portal.
    $mine = pri($this->employee, 'GET', '/me/privacy/consents');
    $this->assertMatchesOpenApi($mine, 'get', '/me/privacy/consents', 200);
    expect(collect($mine->json('data.purposes'))->firstWhere('id', $purpose)['granted'])->toBeFalse();
    $granted = pri($this->employee, 'POST', '/me/privacy/consents', ['processing_purpose_id' => $purpose]);
    $this->assertMatchesOpenApi($granted, 'post', '/me/privacy/consents', 201);
    expect($granted->json('data.version'))->toBe('1.0')->and($granted->json('data.text_hash'))->toBe($published['text_hash'])
        ->and($granted->json('data.consent_text_id'))->toBe($published['id'])->and($granted->json('data.channel'))->toBe('portal');
    $twice = pri($this->employee, 'POST', '/me/privacy/consents', ['processing_purpose_id' => $purpose]);
    $this->assertMatchesOpenApi($twice, 'post', '/me/privacy/consents', 409);

    // Versión nueva: retira la anterior; el consentimiento ya dado conserva la versión aceptada.
    $v2 = pri($this->admin, 'POST', '/privacy/consent-texts', ['processing_purpose_id' => $purpose, 'version' => '2.0', 'body' => 'Texto actualizado.']);
    pri($this->admin, 'POST', '/privacy/consent-texts/'.$v2->json('data.id').'/publish')->assertOk();

    $list = pri($this->hr, 'GET', '/privacy/consents?person_id='.$this->org['person']);
    $this->assertMatchesOpenApi($list, 'get', '/privacy/consents', 200);
    expect($list->json('data'))->toHaveCount(1)->and($list->json('data.0.version'))->toBe('1.0');
    $this->assertMatchesOpenApi(pri($this->hr, 'GET', '/privacy/consents/'.$granted->json('data.id')), 'get', '/privacy/consents/{id}', 200);

    // Revocar: queda revocado con fecha y motivo, se audita y sale el evento.
    $revoked = pri($this->employee, 'POST', '/me/privacy/consents/'.$granted->json('data.id').'/revoke', ['reason' => 'Ya no participo']);
    $this->assertMatchesOpenApi($revoked, 'post', '/me/privacy/consents/{id}/revoke', 200);
    expect($revoked->json('data.status'))->toBe('revoked')->and($revoked->json('data.revoke_reason'))->toBe('Ya no participo');
    $again = pri($this->admin, 'POST', '/privacy/consents/'.$granted->json('data.id').'/revoke');
    $this->assertMatchesOpenApi($again, 'post', '/privacy/consents/{id}/revoke', 409);
    TenancyScope::runAs(PRI_TENANT, function () use ($granted): void {
        expect(OutboxEvent::query()->where('event_type', 'privacy.consent_revoked.v1')->where('aggregate_id', $granted->json('data.id'))->count())->toBe(1);
        expect(DB::table('audit_events')->where('action', 'privacy.consent_revoked')->where('entity_id', $granted->json('data.id'))->count())->toBe(1);
    });

    // Consentimiento en papel de un candidato; al revocarlo sale de la base de talento.
    $candidate = TenancyScope::runAs(PRI_TENANT, fn () => (string) DB::table('candidates')->insertGetId(['tenant_id' => PRI_TENANT, 'first_names' => 'Rosa',
        'surnames' => 'Candidata', 'email' => 'rosa@example.com', 'talent_pool_opt_in' => true, 'source' => 'manual']));
    $paper = pri($this->admin, 'POST', '/privacy/consents', ['candidate_id' => $candidate, 'processing_purpose_id' => $purpose, 'channel' => 'paper']);
    $this->assertMatchesOpenApi($paper, 'post', '/privacy/consents', 201);
    expect($paper->json('data.version'))->toBe('2.0');
    pri($this->admin, 'POST', '/privacy/consents/'.$paper->json('data.id').'/revoke', ['reason' => 'Pedido por correo'])->assertOk();
    priDispatch('privacy.consent_revoked%');
    TenancyScope::runAs(PRI_TENANT, fn () => expect((bool) DB::table('candidates')->where('id', $candidate)->value('talent_pool_opt_in'))->toBeFalse()
        ->and(substr((string) DB::table('candidates')->where('id', $candidate)->value('retention_until'), 0, 10))->toBe('2026-12-11'));

    // La revocación de la selfie (ASI-3) también detiene el tratamiento: el estado vigente manda.
    TenancyScope::runAs(PRI_TENANT, function (): void {
        $consent = app(SelfieConsent::class);
        $consent->grant($this->org['person'], 'portal', null);
        expect($consent->granted($this->org['person']))->toBeTrue();
        $id = (string) DB::table('consents')->where('person_id', $this->org['person'])->where('status', 'granted')->value('id');
        DB::table('consents')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        expect($consent->granted($this->org['person']))->toBeFalse();
    });
});

it('PRI-2 · la solicitud muestra su plazo, avisa antes de vencer y la exportación sale en formato estructurado', function (): void {
    // Sin plazo legal confirmado se usa el plazo interno de 10 días hábiles.
    $mine = pri($this->employee, 'POST', '/me/privacy/requests', ['kind' => 'access', 'description' => 'Quiero una copia de mis datos']);
    $this->assertMatchesOpenApi($mine, 'post', '/me/privacy/requests', 201);
    expect($mine->json('data.due_basis'))->toBe('internal')->and($mine->json('data.due_on'))->toBeIn(['2026-12-25', '2026-12-28'])
        ->and($mine->json('data.days_left'))->toBe(10)->and($mine->json('data.status'))->toBe('received');
    $this->assertMatchesOpenApi(pri($this->employee, 'GET', '/me/privacy/requests'), 'get', '/me/privacy/requests', 200);
    $id = (string) $mine->json('data.id');

    $list = pri($this->hr, 'GET', '/privacy/subject-requests');
    $this->assertMatchesOpenApi($list, 'get', '/privacy/subject-requests', 200);
    expect($list->json('data.0.id'))->toBe($id);

    $admitted = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/admit', ['identity_evidence' => 'Usuario autenticado en el portal']);
    $this->assertMatchesOpenApi($admitted, 'post', '/privacy/subject-requests/{id}/admit', 200);
    expect($admitted->json('data.status'))->toBe('in_progress');

    // Atender un acceso exige la exportación estructurada primero.
    $early = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/resolve', ['resolution' => 'Se entrega la copia']);
    $this->assertMatchesOpenApi($early, 'post', '/privacy/subject-requests/{id}/resolve', 422);
    $export = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/export');
    $this->assertMatchesOpenApi($export, 'post', '/privacy/subject-requests/{id}/export', 201);
    expect($export->json('data.export_file_id'))->not->toBeNull()->and($export->json('data.download_url'))->toBeString();
    $file = TenancyScope::runAs(PRI_TENANT, fn () => DB::table('stored_files')->where('id', $export->json('data.export_file_id'))->first());
    $json = json_decode((string) Storage::disk('s3')->get((string) $file->storage_key), true);
    expect($json['person']['first_names'])->toBe('Juan')->and($json['identity_documents'][0]['number'])->toBe('45678912')
        ->and($json['employments'][0]['assignments'][0]['site'])->toBe('Sede Lima')->and($json)->not->toHaveKey('emergency_contacts');

    $resolved = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/resolve', ['resolution' => 'Se entrega la copia']);
    $this->assertMatchesOpenApi($resolved, 'post', '/privacy/subject-requests/{id}/resolve', 200);
    expect($resolved->json('data.status'))->toBe('answered')->and($resolved->json('data.overdue'))->toBeFalse();
    $closed = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/close');
    $this->assertMatchesOpenApi($closed, 'post', '/privacy/subject-requests/{id}/close', 200);
    $again = pri($this->admin, 'POST', '/privacy/subject-requests/'.$id.'/close');
    $this->assertMatchesOpenApi($again, 'post', '/privacy/subject-requests/{id}/close', 409);

    // Con el plazo legal confirmado, la solicitud lo usa (y lo dice).
    TenancyScope::runWithoutTenant(fn () => DB::table('legal_parameters')->where('code', 'arco_plazo_otros_dias_habiles')->update(['value_numeric' => 20, 'verified' => true]));
    $staff = pri($this->admin, 'POST', '/privacy/subject-requests', ['person_id' => $this->org['person'], 'kind' => 'rectification', 'channel' => 'paper']);
    $this->assertMatchesOpenApi($staff, 'post', '/privacy/subject-requests', 201);
    expect($staff->json('data.due_basis'))->toBe('legal')->and($staff->json('data.due_on') > $mine->json('data.due_on'))->toBeTrue()
        ->and($staff->json('data.days_left'))->toBe(20);
    $bad = pri($this->admin, 'POST', '/privacy/subject-requests', ['person_id' => $this->org['person'], 'kind' => 'olvido']);
    $this->assertMatchesOpenApi($bad, 'post', '/privacy/subject-requests', 422);

    // Formulario público: entra en verificación de identidad, con código de seguimiento; denegar exige fundamento.
    $public = F::call(null, PRI_TENANT, 'POST', '/public/privacy-requests', ['kind' => 'cancellation', 'requester_name' => 'Pedro Externo',
        'requester_contact' => 'pedro@example.com', 'requester_document' => '41111111']);
    $this->assertMatchesOpenApi($public, 'post', '/public/privacy-requests', 201);
    $track = F::call(null, PRI_TENANT, 'POST', '/public/privacy-requests/track', ['code' => $public->json('data.tracking_code')]);
    $this->assertMatchesOpenApi($track, 'post', '/public/privacy-requests/track', 200);
    expect($track->json('data.status'))->toBe('verifying_identity');
    $publicId = (string) TenancyScope::runAs(PRI_TENANT, fn () => DB::table('data_subject_requests')->where('channel', 'public_form')->value('id'));
    $noReason = pri($this->admin, 'POST', '/privacy/subject-requests/'.$publicId.'/reject');
    $this->assertMatchesOpenApi($noReason, 'post', '/privacy/subject-requests/{id}/reject', 422);
    $rejected = pri($this->admin, 'POST', '/privacy/subject-requests/'.$publicId.'/reject', ['reason' => 'No se acreditó la identidad del solicitante']);
    expect($rejected->json('data.status'))->toBe('rejected')->and($rejected->json('data.requester_name'))->toBe('Pedro Externo');

    // Aviso antes del vencimiento (parámetro de 3 días hábiles), una sola vez.
    $this->travelTo(CarbonImmutable::parse($staff->json('data.due_on'))->subDays(1)->setTime(8, 0));
    $sent = TenancyScope::runAs(PRI_TENANT, fn () => app(Alerts::class)->sweep());
    expect($sent['requests'])->toBe(1);
    expect(TenancyScope::runAs(PRI_TENANT, fn () => app(Alerts::class)->sweep())['requests'])->toBe(0);
    TenancyScope::runAs(PRI_TENANT, fn () => expect(DB::table('notifications')->where('category', 'privacy.request_due')->count())->toBeGreaterThan(0));
});

it('PRI-3 · el inventario sale para inscribir los bancos y cada integración con datos personales figura como encargado o transferencia', function (): void {
    $bank = pri($this->admin, 'POST', '/privacy/data-banks', ['legal_entity_id' => $this->entity, 'name' => 'Trabajadores', 'purpose' => 'Gestión de personal',
        'data_categories' => ['identification', 'contact', 'labor'], 'contains_sensitive' => true, 'hosting_country' => 'US', 'cross_border_transfer' => true]);
    $this->assertMatchesOpenApi($bank, 'post', '/privacy/data-banks', 201);
    $bankId = (string) $bank->json('data.id');
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/data-banks'), 'get', '/privacy/data-banks', 200);
    $noCode = pri($this->admin, 'POST', '/privacy/data-banks/'.$bankId.'/register');
    $this->assertMatchesOpenApi($noCode, 'post', '/privacy/data-banks/{id}/register', 422);
    $registered = pri($this->admin, 'POST', '/privacy/data-banks/'.$bankId.'/register', ['registry_code' => 'RNPDP-123', 'registered_on' => '2026-12-01']);
    $this->assertMatchesOpenApi($registered, 'post', '/privacy/data-banks/{id}/register', 200);
    expect($registered->json('data.status'))->toBe('registered');
    $changed = pri($this->admin, 'PATCH', '/privacy/data-banks/'.$bankId, ['security_measures' => 'Cifrado en reposo']);
    $this->assertMatchesOpenApi($changed, 'patch', '/privacy/data-banks/{id}', 200);
    expect($changed->json('data.status'))->toBe('updated');

    pri($this->admin, 'PATCH', '/privacy/purposes/'.priPurpose($this), ['data_bank_id' => $bankId])->assertOk();
    TenancyScope::runWithoutTenant(fn () => DB::table('integration_connectors')->insertOrIgnore(['code' => 'biometric_zk', 'name' => 'Reloj biométrico', 'category' => 'biometric']));
    TenancyScope::runAs(PRI_TENANT, fn () => DB::table('integrations')->insert(['tenant_id' => PRI_TENANT, 'connector_code' => 'biometric_zk', 'name' => 'Reloj biométrico', 'status' => 'active']));
    $inventory = pri($this->hr, 'GET', '/privacy/inventory');
    $this->assertMatchesOpenApi($inventory, 'get', '/privacy/inventory', 200);
    expect($inventory->json('data.pending_registration'))->toBe(1)->and($inventory->json('data.data_banks.0.purposes.0.code'))->toBe('beneficios_salud')
        ->and(collect($inventory->json('data.warnings'))->pluck('code')->all())->toContain('integration_without_processor');

    $processor = pri($this->admin, 'POST', '/privacy/processors', ['name' => 'Proveedor de biometría', 'kind' => 'processor', 'country_code' => 'PE',
        'integration_code' => 'biometric_zk', 'data_bank_id' => $bankId, 'data_categories' => ['biometric']]);
    $this->assertMatchesOpenApi($processor, 'post', '/privacy/processors', 201);
    $this->assertMatchesOpenApi(pri($this->admin, 'PATCH', '/privacy/processors/'.$processor->json('data.id'), ['guarantees' => 'Contrato de encargo']), 'patch', '/privacy/processors/{id}', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/processors'), 'get', '/privacy/processors', 200);
    expect(collect(pri($this->hr, 'GET', '/privacy/inventory')->json('data.warnings'))->pluck('code')->all())->not->toContain('integration_without_processor');
    $ended = pri($this->admin, 'POST', '/privacy/processors/'.$processor->json('data.id').'/end');
    $this->assertMatchesOpenApi($ended, 'post', '/privacy/processors/{id}/end', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/processors/'.$processor->json('data.id').'/end'), 'post', '/privacy/processors/{id}/end', 409);

    $officer = pri($this->admin, 'POST', '/privacy/officers', ['full_name' => 'Laura Oficial', 'email' => 'laura@example.com', 'appointed_on' => '2026-12-01']);
    $this->assertMatchesOpenApi($officer, 'post', '/privacy/officers', 201);
    $this->assertMatchesOpenApi(pri($this->hr, 'GET', '/privacy/officers'), 'get', '/privacy/officers', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/officers/'.$officer->json('data.id').'/end'), 'post', '/privacy/officers/{id}/end', 200);
    $cancel = pri($this->admin, 'POST', '/privacy/data-banks/'.$bankId.'/cancel', ['reason' => 'Fusión']);
    $this->assertMatchesOpenApi($cancel, 'post', '/privacy/data-banks/{id}/cancel', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/data-banks/'.$bankId.'/register', ['registry_code' => 'X']), 'post', '/privacy/data-banks/{id}/register', 409);

    // El inventario también sale por el servicio común de exportación.
    expect(app(ExportRegistry::class)->get('privacy_inventory'))->not->toBeNull();
});

it('PRI-4 · el incidente muestra el tiempo para notificar y la notificación queda archivada con su cargo', function (): void {
    $bad = pri($this->admin, 'POST', '/privacy/incidents', ['title' => 'Fuga', 'description' => 'x', 'detected_at' => '2027-01-01T00:00:00Z']);
    $this->assertMatchesOpenApi($bad, 'post', '/privacy/incidents', 422);
    $incident = pri($this->admin, 'POST', '/privacy/incidents', ['title' => 'Correo con planilla enviado a un tercero', 'description' => 'Se envió por error la planilla a un proveedor.',
        'detected_at' => '2026-12-11T09:00:00Z', 'severity' => 'high', 'affected_count' => 120, 'data_categories' => ['salary']]);
    $this->assertMatchesOpenApi($incident, 'post', '/privacy/incidents', 201);
    $id = (string) $incident->json('data.id');
    // 48 horas desde la detección (parámetro legal); una hora después quedan 47.
    expect(CarbonImmutable::parse($incident->json('data.notification_due_at'))->equalTo(CarbonImmutable::parse('2026-12-13T09:00:00Z')))->toBeTrue()
        ->and($incident->json('data.hours_left'))->toEqual(47);
    $this->assertMatchesOpenApi(pri($this->auditor, 'GET', '/privacy/incidents'), 'get', '/privacy/incidents', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/incidents/'.$id), 'get', '/privacy/incidents/{id}', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'PATCH', '/privacy/incidents/'.$id, ['measures' => 'Se pidió al proveedor eliminar el correo']), 'patch', '/privacy/incidents/{id}', 200);

    $noReceipt = pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/mark-notified', ['notification_reference' => 'ANPD-2026-001']);
    $this->assertMatchesOpenApi($noReceipt, 'post', '/privacy/incidents/{id}/mark-notified', 422);
    $receipt = $this->actingAs($this->admin, 'ayni')->withHeaders(['X-Tenant-Id' => PRI_TENANT, 'Idempotency-Key' => (string) Str::uuid()])
        ->post('/api/v1/privacy/incidents/'.$id.'/receipt', ['file' => UploadedFile::fake()->create('cargo.pdf', 20, 'application/pdf')], ['Accept' => 'application/json']);
    $this->assertMatchesOpenApi($receipt, 'post', '/privacy/incidents/{id}/receipt', 200);
    $notified = pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/mark-notified', ['notification_reference' => 'ANPD-2026-001', 'subjects_notified' => true]);
    $this->assertMatchesOpenApi($notified, 'post', '/privacy/incidents/{id}/mark-notified', 200);
    expect($notified->json('data.status'))->toBe('notified')->and($notified->json('data.notification_receipt_file_id'))->not->toBeNull()
        ->and($notified->json('data.hours_left'))->toBeNull();

    $noContainment = pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/close');
    $this->assertMatchesOpenApi($noContainment, 'post', '/privacy/incidents/{id}/close', 422);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/contain', ['containment' => 'Correo eliminado por el proveedor con constancia']), 'post', '/privacy/incidents/{id}/contain', 200);
    $closed = pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/close');
    expect($closed->json('data.status'))->toBe('closed');
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/incidents/'.$id.'/contain', ['containment' => 'x']), 'post', '/privacy/incidents/{id}/contain', 409);

    // Aviso del plazo de notificación de otro incidente (12 horas antes), una sola vez.
    pri($this->admin, 'POST', '/privacy/incidents', ['title' => 'Laptop perdida', 'description' => 'Laptop sin cifrar', 'detected_at' => '2026-12-09T20:00:00Z'])->assertCreated();
    expect(TenancyScope::runAs(PRI_TENANT, fn () => app(Alerts::class)->sweep())['incidents'])->toBe(1);
});

it('PRI-5 · la marcación facial no se activa sin una evaluación aprobada; la evaluación está versionada y tiene responsable', function (): void {
    $consent = fn () => TenancyScope::runAs(PRI_TENANT, fn () => app(SelfieConsent::class)->assessmentApproved($this->entity));
    $created = pri($this->admin, 'POST', '/privacy/impact-assessments', ['title' => 'Marcación con reconocimiento facial', 'processing_kind' => 'biometric']);
    $this->assertMatchesOpenApi($created, 'post', '/privacy/impact-assessments', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.owner_user_id'))->toBe($this->admin->id)->and($created->json('data.version'))->toBe(1);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/impact-assessments', ['title' => 'X', 'processing_kind' => 'magia']), 'post', '/privacy/impact-assessments', 422);

    $incomplete = pri($this->admin, 'POST', '/privacy/impact-assessments/'.$id.'/submit');
    $this->assertMatchesOpenApi($incomplete, 'post', '/privacy/impact-assessments/{id}/submit', 422);
    $this->assertMatchesOpenApi(pri($this->admin, 'PATCH', '/privacy/impact-assessments/'.$id, ['risks' => [['risk' => 'Suplantación', 'level' => 'medium']],
        'mitigations' => ['Detección de vida'], 'conclusion' => 'Riesgo aceptable con medidas']), 'patch', '/privacy/impact-assessments/{id}', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/impact-assessments/'.$id.'/submit'), 'post', '/privacy/impact-assessments/{id}/submit', 200);
    expect($consent())->toBeFalse();
    $this->assertMatchesOpenApi(pri($this->hr, 'POST', '/privacy/impact-assessments/'.$id.'/approve'), 'post', '/privacy/impact-assessments/{id}/approve', 403);
    $approved = pri($this->admin, 'POST', '/privacy/impact-assessments/'.$id.'/approve');
    $this->assertMatchesOpenApi($approved, 'post', '/privacy/impact-assessments/{id}/approve', 200);
    expect($approved->json('data.status'))->toBe('approved')->and($consent())->toBeTrue();
    $this->assertMatchesOpenApi(pri($this->admin, 'PATCH', '/privacy/impact-assessments/'.$id, ['title' => 'Otro']), 'patch', '/privacy/impact-assessments/{id}', 409);

    // Versión nueva: la anterior sigue aprobada hasta que se aprueba la nueva.
    $v2 = pri($this->admin, 'POST', '/privacy/impact-assessments/'.$id.'/new-version');
    $this->assertMatchesOpenApi($v2, 'post', '/privacy/impact-assessments/{id}/new-version', 201);
    expect($v2->json('data.version'))->toBe(2)->and($v2->json('data.previous_assessment_id'))->toBe($id);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/impact-assessments/'.$id.'/new-version'), 'post', '/privacy/impact-assessments/{id}/new-version', 409);
    pri($this->admin, 'POST', '/privacy/impact-assessments/'.$v2->json('data.id').'/submit')->assertOk();
    $rejected = pri($this->admin, 'POST', '/privacy/impact-assessments/'.$v2->json('data.id').'/reject', ['reason' => 'Falta el plan de retención']);
    $this->assertMatchesOpenApi($rejected, 'post', '/privacy/impact-assessments/{id}/reject', 200);
    expect($consent())->toBeTrue();
    $v3 = pri($this->admin, 'POST', '/privacy/impact-assessments/'.$v2->json('data.id').'/new-version')->json('data.id');
    pri($this->admin, 'POST', '/privacy/impact-assessments/'.$v3.'/submit')->assertOk();
    pri($this->admin, 'POST', '/privacy/impact-assessments/'.$v3.'/approve')->assertOk();
    $show = pri($this->auditor, 'GET', '/privacy/impact-assessments/'.$v3);
    $this->assertMatchesOpenApi($show, 'get', '/privacy/impact-assessments/{id}', 200);
    expect(collect($show->json('data.versions'))->pluck('version')->all())->toBe([3, 2, 1]);
    $this->assertMatchesOpenApi(pri($this->auditor, 'GET', '/privacy/impact-assessments'), 'get', '/privacy/impact-assessments', 200);
    // Aprobar la versión 3 desactualiza la última aprobada de la cadena (la versión 1).
    TenancyScope::runAs(PRI_TENANT, fn () => expect(DB::table('impact_assessments')->where('id', $id)->value('status'))->toBe('outdated'));
    expect($consent())->toBeTrue();
});

it('PRI-6 · los candidatos no contratados se anonimizan al vencer el plazo consentido; la retención por litigio suspende el borrado; cada corrida deja su informe', function (): void {
    [$expired, $held, $current] = TenancyScope::runAs(PRI_TENANT, function (): array {
        $mk = fn (string $name, ?string $until) => (string) DB::table('candidates')->insertGetId(['tenant_id' => PRI_TENANT, 'first_names' => $name, 'surnames' => 'Prueba',
            'email' => strtolower($name).'@example.com', 'source' => 'manual', 'retention_until' => $until]);

        return [$mk('Ana', '2026-11-30'), $mk('Beto', '2026-11-30'), $mk('Carla', '2027-06-30')];
    });
    $types = pri($this->admin, 'GET', '/privacy/retention-types');
    $this->assertMatchesOpenApi($types, 'get', '/privacy/retention-types', 200);
    expect(collect($types->json('data'))->pluck('code')->all())->toContain('candidate', 'former_employee_contact');

    $bad = pri($this->admin, 'POST', '/privacy/retention-policies', ['code' => 'cand', 'name' => 'Candidatos', 'entity_type' => 'candidate', 'retention_years' => 2, 'action' => 'delete']);
    $this->assertMatchesOpenApi($bad, 'post', '/privacy/retention-policies', 422);
    $policy = pri($this->admin, 'POST', '/privacy/retention-policies', ['code' => 'candidatos', 'name' => 'Candidatos no contratados', 'entity_type' => 'candidate',
        'retention_years' => 2, 'action' => 'anonymize', 'legal_basis' => 'Consentimiento con plazo']);
    $this->assertMatchesOpenApi($policy, 'post', '/privacy/retention-policies', 201);
    $policyId = (string) $policy->json('data.id');
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/retention-policies'), 'get', '/privacy/retention-policies', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'PATCH', '/privacy/retention-policies/'.$policyId, ['name' => 'Candidatos (ATS)']), 'patch', '/privacy/retention-policies/{id}', 200);

    $hold = pri($this->admin, 'POST', '/privacy/legal-holds', ['name' => 'Demanda laboral', 'reason' => 'Expediente judicial en curso', 'entity_type' => 'candidate', 'entity_id' => $held]);
    $this->assertMatchesOpenApi($hold, 'post', '/privacy/legal-holds', 201);
    $this->assertMatchesOpenApi(pri($this->admin, 'GET', '/privacy/legal-holds'), 'get', '/privacy/legal-holds', 200);

    $sim = pri($this->admin, 'POST', '/privacy/retention-policies/'.$policyId.'/simulate');
    $this->assertMatchesOpenApi($sim, 'post', '/privacy/retention-policies/{id}/simulate', 201);
    expect($sim->json('data.dry_run'))->toBeTrue()->and($sim->json('data.summary.eligible'))->toBe(1)->and($sim->json('data.summary.held'))->toBe(1)
        ->and($sim->json('data.allowed_actions'))->toBe(['approve']);
    TenancyScope::runAs(PRI_TENANT, fn () => expect(DB::table('candidates')->where('id', $expired)->value('anonymized_at'))->toBeNull());

    $exec = pri($this->admin, 'POST', '/privacy/retention-runs/'.$sim->json('data.id').'/approve');
    $this->assertMatchesOpenApi($exec, 'post', '/privacy/retention-runs/{id}/approve', 201);
    expect($exec->json('data.dry_run'))->toBeFalse()->and($exec->json('data.affected_count'))->toBe(1)->and($exec->json('data.summary.held'))->toBe(1);
    TenancyScope::runAs(PRI_TENANT, function () use ($expired, $held, $current): void {
        expect(DB::table('candidates')->where('id', $expired)->value('anonymized_at'))->not->toBeNull()
            ->and(DB::table('candidates')->where('id', $expired)->value('email'))->toBeNull()
            ->and(DB::table('candidates')->where('id', $held)->value('anonymized_at'))->toBeNull()
            ->and(DB::table('candidates')->where('id', $current)->value('anonymized_at'))->toBeNull();
        // El barrido propio de reclutamiento también respeta la retención por litigio.
        expect(app(Candidates::class)->anonymizeExpired(CarbonImmutable::now()))->toBe(0);
    });
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/retention-runs/'.$sim->json('data.id').'/approve'), 'post', '/privacy/retention-runs/{id}/approve', 409);
    $runs = pri($this->auditor, 'GET', '/privacy/retention-runs?retention_policy_id='.$policyId);
    $this->assertMatchesOpenApi($runs, 'get', '/privacy/retention-runs', 200);
    expect($runs->json('data'))->toHaveCount(2);
    $this->assertMatchesOpenApi(pri($this->auditor, 'GET', '/privacy/retention-runs/'.$exec->json('data.id')), 'get', '/privacy/retention-runs/{id}', 200);

    // Liberada la retención, la siguiente simulación lo incluye.
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/legal-holds/'.$hold->json('data.id').'/release'), 'post', '/privacy/legal-holds/{id}/release', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/legal-holds/'.$hold->json('data.id').'/release'), 'post', '/privacy/legal-holds/{id}/release', 409);
    expect(pri($this->admin, 'POST', '/privacy/retention-policies/'.$policyId.'/simulate')->json('data.summary.eligible'))->toBe(1);

    // Anonimización a pedido: no con relación vigente; sí tras el cese, salvo retención por litigio.
    $active = pri($this->admin, 'POST', '/privacy/people/'.$this->org['person'].'/anonymize', ['reason' => 'Cancelación']);
    $this->assertMatchesOpenApi($active, 'post', '/privacy/people/{person_id}/anonymize', 409);
    TenancyScope::runAs(PRI_TENANT, function (): void {
        DB::table('employments')->where('id', $this->org['employment'])->update(['status' => 'terminated', 'termination_date' => '2026-11-30']);
        DB::table('people')->where('id', $this->org['person'])->update(['personal_email' => 'juan@example.com', 'mobile_phone' => '999888777']);
    });
    $done = pri($this->admin, 'POST', '/privacy/people/'.$this->org['person'].'/anonymize', ['reason' => 'Cancelación']);
    $this->assertMatchesOpenApi($done, 'post', '/privacy/people/{person_id}/anonymize', 200);
    TenancyScope::runAs(PRI_TENANT, fn () => expect(DB::table('people')->where('id', $this->org['person'])->value('personal_email'))->toBeNull()
        ->and(DB::table('employments')->where('id', $this->org['employment'])->value('employee_code'))->toBe('JUAN'));
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/people/'.$this->org['person'].'/anonymize'), 'post', '/privacy/people/{person_id}/anonymize', 409);

    $retired = pri($this->admin, 'POST', '/privacy/retention-policies/'.$policyId.'/retire');
    $this->assertMatchesOpenApi($retired, 'post', '/privacy/retention-policies/{id}/retire', 200);
    $this->assertMatchesOpenApi(pri($this->admin, 'POST', '/privacy/retention-policies/'.$policyId.'/simulate'), 'post', '/privacy/retention-policies/{id}/simulate', 409);
});

it('PRI-7 · el historial de accesos a los datos de una persona se puede obtener y el registro no se puede modificar', function (): void {
    $data = pri($this->employee, 'GET', '/me/privacy/data');
    $this->assertMatchesOpenApi($data, 'get', '/me/privacy/data', 200);
    expect($data->json('data.person.first_names'))->toBe('Juan')->and($data->json('data.format_version'))->toBe('1');

    $log = pri($this->auditor, 'GET', '/privacy/people/'.$this->org['person'].'/access-log');
    $this->assertMatchesOpenApi($log, 'get', '/privacy/people/{person_id}/access-log', 200);
    expect($log->json('data.0.access_kind'))->toBe('download')->and($log->json('data.0.user_id'))->toBe($this->employee->id);
    $this->assertMatchesOpenApi(pri($this->hr, 'GET', '/privacy/people/'.$this->org['person'].'/access-log'), 'get', '/privacy/people/{person_id}/access-log', 403);

    // Consultar el historial también queda registrado; el registro rechaza UPDATE y DELETE.
    TenancyScope::runAs(PRI_TENANT, function (): void {
        expect(DB::table('data_access_logs')->where('subject_person_id', $this->org['person'])->where('entity_type', 'AccessLog')->count())->toBe(1);
        foreach (['update', 'delete'] as $op) {
            $failed = false;
            try {
                DB::transaction(function () use ($op): void {
                    $q = DB::table('data_access_logs')->where('subject_person_id', $this->org['person']);
                    $op === 'update' ? $q->update(['purpose' => 'alterado']) : $q->delete();
                });
            } catch (QueryException) {
                $failed = true;
            }
            expect($failed)->toBeTrue();
        }
    });
});

it('PRI · permisos, aislamiento entre organizaciones y módulo apagado', function (): void {
    $purpose = priPurpose($this);
    $mine = pri($this->employee, 'POST', '/me/privacy/requests', ['kind' => 'information']);
    $id = (string) $mine->json('data.id');

    // Sin permiso: 403 (el colaborador no administra solicitudes; el auditor no crea).
    $own = pri($this->employee, 'GET', '/privacy/subject-requests');
    $this->assertMatchesOpenApi($own, 'get', '/privacy/subject-requests', 200);
    expect(collect($own->json('data'))->pluck('id')->all())->toBe([$id]);
    $this->assertMatchesOpenApi(pri($this->employee, 'POST', '/privacy/incidents', ['title' => 'X', 'description' => 'Y']), 'post', '/privacy/incidents', 403);
    $this->assertMatchesOpenApi(pri($this->auditor, 'POST', '/privacy/data-banks', ['legal_entity_id' => $this->entity, 'name' => 'X']), 'post', '/privacy/data-banks', 403);
    $this->assertMatchesOpenApi(pri($this->auditor, 'POST', '/privacy/retention-policies', []), 'post', '/privacy/retention-policies', 403);

    // Otra organización: no ve ni toca nada (404 o lista vacía).
    $this->assertMatchesOpenApi(pri($this->outsider, 'GET', '/privacy/subject-requests/'.$id), 'get', '/privacy/subject-requests/{id}', 404);
    $this->assertMatchesOpenApi(pri($this->outsider, 'POST', '/privacy/subject-requests/'.$id.'/admit', ['identity_evidence' => 'x']), 'post', '/privacy/subject-requests/{id}/admit', 404);
    $this->assertMatchesOpenApi(pri($this->outsider, 'PATCH', '/privacy/purposes/'.$purpose, ['name' => 'X']), 'patch', '/privacy/purposes/{id}', 404);
    expect(pri($this->outsider, 'GET', '/privacy/subject-requests')->json('data'))->toBe([])
        ->and(pri($this->outsider, 'GET', '/privacy/consent-texts')->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(pri($this->outsider, 'GET', '/privacy/people/'.$this->org['person'].'/access-log'), 'get', '/privacy/people/{person_id}/access-log', 404);

    // Módulo apagado: 403 module_not_enabled y el formulario público no existe.
    IdentityFixtures::disableModule(PRI_TENANT, 'compliance');
    $off = pri($this->admin, 'GET', '/privacy/subject-requests');
    $this->assertMatchesOpenApi($off, 'get', '/privacy/subject-requests', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    expect(pri($this->employee, 'GET', '/me/privacy/consents')->json('error.code'))->toBe('module_not_enabled');
    $public = F::call(null, PRI_TENANT, 'POST', '/public/privacy-requests', ['kind' => 'access', 'requester_name' => 'X', 'requester_contact' => 'x@example.com', 'requester_document' => '1']);
    $this->assertMatchesOpenApi($public, 'post', '/public/privacy-requests', 404);
});
