<?php

/**
 * CUM-1 a CUM-8 · Cumplimiento laboral Perú: catálogo y semáforo explicado, responsables y evidencias, Vida Ley y SCTR,
 * cuota de discapacidad y lactario, expediente de inspección, casilla electrónica y libro inalterable.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. La empresa tiene a Marta y a Juan (sede Lima, puesto Operario).
 */

use App\Modules\Compliance\Application\ComplianceLedger;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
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

const CUM_TENANT = 'aaaaaaaa-c0b1-4000-8000-00000000000a';
const CUM_OTHER = 'bbbbbbbb-c0b1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(CUM_TENANT, 'cum-org');
    F::tenant(CUM_OTHER, 'cum-otra');
    $this->org = F::organization(CUM_TENANT);
    $this->admin = F::user(CUM_TENANT, 'admin_empresa');
    $this->hr = F::user(CUM_TENANT, 'rrhh');
    $this->auditor = F::user(CUM_TENANT, 'auditor');
    $this->employee = F::user(CUM_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(CUM_OTHER, 'admin_empresa');
    $this->entity = $this->org['entity'];
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function cum($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Valor confirmado de un parámetro legal solo para la prueba (la transacción lo revierte). */
function cumLegal(string $code, string $value): void
{
    TenancyScope::clear();
    DB::statement('RESET ROLE');
    $updated = DB::table('legal_parameters')->where('country_code', 'PE')->where('code', $code)->whereNull('labor_regime_code')->update(['value_numeric' => $value, 'verified' => true]);
    if ($updated === 0) {
        DB::table('legal_parameters')->insert(['country_code' => 'PE', 'code' => $code, 'name' => $code, 'value_numeric' => $value, 'unit' => 'count', 'valid_from' => '2000-01-01', 'verified' => true]);
    }
}

function cumDispatch(string $like): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(CUM_TENANT, fn () => OutboxEvent::query()->where('event_type', 'like', $like)->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

/** @return array<string, mixed> */
function cumObligation(TestResponse $board, string $key): array
{
    foreach ((array) $board->json('data.0.obligations') as $o) {
        if ($o['obligation_key'] === $key) {
            return $o;
        }
    }
    throw new RuntimeException('Sin obligación '.$key);
}

function cumDocument(string $title): string
{
    return TenancyScope::runAs(CUM_TENANT, function () use ($title): string {
        $cat = DB::table('document_categories')->value('id') ?? DB::table('document_categories')->insertGetId(['tenant_id' => CUM_TENANT, 'code' => 'cum', 'name' => 'Cumplimiento']);

        return (string) DB::table('documents')->insertGetId(['tenant_id' => CUM_TENANT, 'document_category_id' => $cat, 'title' => $title, 'legal_entity_id' => test()->entity, 'status' => 'active']);
    });
}

it('CUM-1 · CUM-2 · evalúa el catálogo con semáforo explicado, asienta cada cambio en el libro y emite el evento', function (): void {
    $tpl = cum($this->hr, 'GET', '/compliance/obligation-templates');
    $tpl->assertOk();
    $this->assertMatchesOpenApi($tpl, 'get', '/compliance/obligation-templates', 200);
    expect(collect($tpl->json('data'))->pluck('code'))->toContain('life_insurance', 'sctr', 'disability_quota', 'lactation_room');

    $run = cum($this->hr, 'POST', '/compliance/evaluations', ['legal_entity_id' => $this->entity]);
    $run->assertOk();
    $this->assertMatchesOpenApi($run, 'post', '/compliance/evaluations', 200);

    $board = cum($this->hr, 'GET', '/compliance/board');
    $board->assertOk();
    $this->assertMatchesOpenApi($board, 'get', '/compliance/board', 200);
    $life = cumObligation($board, 'life_insurance');
    expect($life['status'])->toBe('non_compliant')
        ->and($life['status_explanation'])->toContain('Vida Ley');
    // Sin el porcentaje legal confirmado, la cuota queda «sin datos» con lo que falta (nunca un número asumido).
    $quota = cumObligation($board, 'disability_quota');
    expect($quota['status'])->toBe('unknown')->and(implode(' ', $quota['missing_data']))->toContain('discapacidad_cuota_pct');
    expect($board->json('data.0.status'))->toBe('non_compliant');

    // Póliza Vida Ley que cubre a los dos: pasa a cumplir y el cambio queda en la cadena de la obligación.
    TenancyScope::runAs(CUM_TENANT, function (): void {
        $policy = (string) DB::table('insurance_policies')->insertGetId(['tenant_id' => CUM_TENANT, 'legal_entity_id' => $this->entity, 'kind' => 'life',
            'insurer' => 'Aseguradora', 'policy_number' => 'VL-1', 'starts_on' => '2026-01-01', 'registered_with_authority_on' => '2026-01-10']);
        foreach ([$this->org['employment'], $this->org['bossEmployment']] as $e) {
            DB::table('insurance_policy_members')->insert(['tenant_id' => CUM_TENANT, 'insurance_policy_id' => $policy, 'employment_id' => $e, 'covered_from' => '2026-01-01']);
        }
    });
    $again = cum($this->hr, 'POST', '/compliance/obligations/'.$life['id'].'/reevaluate');
    $again->assertOk();
    $this->assertMatchesOpenApi($again, 'post', '/compliance/obligations/{id}/reevaluate', 200);
    expect($again->json('data.status'))->toBe('compliant')
        ->and(collect($again->json('data.history'))->pluck('to')->filter()->values()->all())->toContain('compliant');

    TenancyScope::runAs(CUM_TENANT, function () use ($life): void {
        expect(DB::table('outbox_events')->where('event_type', 'compliance.status_changed.v1')->where('aggregate_id', $life['id'])->count())->toBeGreaterThanOrEqual(2)
            ->and(DB::table('compliance_ledger_entries')->where('chain_key', 'obligation:'.$life['id'])->count())->toBeGreaterThanOrEqual(2);
    });
});

it('CUM-2 · el umbral de un parámetro con vigencia decide si la obligación aplica, con su explicación', function (): void {
    cumLegal('rit_minimo_trabajadores', '100');
    cum($this->hr, 'POST', '/compliance/evaluations', ['legal_entity_id' => $this->entity])->assertOk();
    $rit = cumObligation(cum($this->hr, 'GET', '/compliance/board'), 'internal_work_regulations');
    expect($rit['status'])->toBe('not_applicable')->and($rit['applicability_explanation'])->toContain('100');

    cumLegal('rit_minimo_trabajadores', '2');
    $r = cum($this->hr, 'POST', '/compliance/obligations/'.$rit['id'].'/reevaluate');
    expect($r->json('data.status'))->toBe('unknown')->and($r->json('data.applies'))->toBeTrue();
});

it('CUM-3 · responsable, fecha y evidencia con vigencia; el estado no se edita a mano', function (): void {
    cumLegal('rit_minimo_trabajadores', '2');
    cum($this->hr, 'POST', '/compliance/evaluations', [])->assertOk();
    $rit = cumObligation(cum($this->hr, 'GET', '/compliance/board'), 'internal_work_regulations');

    $patch = cum($this->hr, 'PATCH', '/compliance/obligations/'.$rit['id'], ['responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-20', 'status' => 'compliant']);
    $patch->assertOk();
    $this->assertMatchesOpenApi($patch, 'patch', '/compliance/obligations/{id}', 200);
    expect($patch->json('data.responsible_user_id'))->toBe($this->hr->id)->and($patch->json('data.status'))->toBe('unknown');

    cum($this->hr, 'PATCH', '/compliance/obligations/'.$rit['id'], ['due_on' => '20-12-2026'])->assertStatus(422);
    cum($this->hr, 'POST', '/compliance/obligations/'.$rit['id'].'/attach-evidence', ['description' => ''])->assertStatus(422);

    $file = UploadedFile::fake()->create('rit.pdf', 20, 'application/pdf');
    $ev = test()->actingAs($this->hr, 'ayni')->withHeaders(['X-Tenant-Id' => CUM_TENANT, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/api/v1/compliance/obligations/'.$rit['id'].'/attach-evidence', ['description' => 'RIT aprobado', 'valid_from' => '2026-01-01', 'valid_until' => '2026-12-20', 'file' => $file]);
    $ev->assertOk();
    $this->assertMatchesOpenApi($ev, 'post', '/compliance/obligations/{id}/attach-evidence', 200);
    // Vigente pero por vencer dentro del aviso: en riesgo, con la fecha en la explicación.
    expect($ev->json('data.status'))->toBe('at_risk')->and($ev->json('data.status_explanation'))->toContain('2026-12-20')
        ->and($ev->json('data.evidences'))->toHaveCount(1);

    $cal = cum($this->hr, 'GET', '/calendar?from=2026-12-01&to=2026-12-31');
    $cal->assertOk();
    expect(collect($cal->json('data'))->pluck('id')->implode(' '))->toContain('obligation_due:'.$rit['id']);
});

it('CUM-4 · lista a quien no tiene Vida Ley ni SCTR en puestos de riesgo y la obligación lo explica', function (): void {
    TenancyScope::runAs(CUM_TENANT, fn () => DB::table('sites')->where('id', $this->org['site'])->update(['is_risk_site' => true]));
    $gaps = cum($this->hr, 'GET', '/legal-entities/'.$this->entity.'/insurance-gaps');
    $gaps->assertOk();
    $this->assertMatchesOpenApi($gaps, 'get', '/legal-entities/{id}/insurance-gaps', 200);
    expect($gaps->json('data.life'))->toHaveCount(2)->and($gaps->json('data.sctr_health'))->toHaveCount(2);

    cum($this->hr, 'POST', '/compliance/evaluations', ['legal_entity_id' => $this->entity])->assertOk();
    $sctr = cumObligation(cum($this->hr, 'GET', '/compliance/board'), 'sctr');
    expect($sctr['status'])->toBe('non_compliant')->and($sctr['status_explanation'])->toContain('SCTR');
    cum($this->outsider, 'GET', '/legal-entities/'.$this->entity.'/insurance-gaps')->assertNotFound();
});

it('CUM-5 · cuota de discapacidad agregada y lactario por sede con parámetros confirmados', function (): void {
    cumLegal('discapacidad_cuota_minimo_trabajadores', '2');
    cumLegal('discapacidad_cuota_pct', '3');
    cumLegal('lactario_minimo_mujeres_edad_fertil', '1');
    cumLegal('lactario_edad_fertil_min_anios', '15');
    cumLegal('lactario_edad_fertil_max_anios', '49');
    TenancyScope::runAs(CUM_TENANT, fn () => DB::table('people')->where('id', $this->org['bossPerson'])->update(['sex' => 'female', 'birth_date' => '1990-05-01']));

    cum($this->hr, 'POST', '/compliance/evaluations', ['legal_entity_id' => $this->entity])->assertOk();
    $board = cum($this->hr, 'GET', '/compliance/board');
    expect(cumObligation($board, 'disability_quota')['status'])->toBe('non_compliant');
    $lact = cumObligation($board, 'lactation_room:'.$this->org['site']);
    expect($lact['applies'])->toBeTrue()->and($lact['status'])->toBe('unknown');

    $ind = cum($this->hr, 'GET', '/compliance/indicators?legal_entity_id='.$this->entity);
    $ind->assertOk();
    $this->assertMatchesOpenApi($ind, 'get', '/compliance/indicators', 200);
    $codes = collect($ind->json('data'))->pluck('indicator_code')->all();
    expect($codes)->toContain('disability_quota', 'fertile_age_women')
        ->and(json_encode($ind->json('data')))->not->toContain('Marta');
});

it('CUM-6 · arma el expediente de un trabajador en segundo plano con índice, faltantes, huellas y asiento', function (): void {
    $doc = cumDocument('Contrato Juan');
    TenancyScope::runAs(CUM_TENANT, function () use ($doc): void {
        $type = DB::table('contract_types')->value('id') ?? DB::table('contract_types')->insertGetId(['tenant_id' => CUM_TENANT, 'code' => 'IND', 'name' => 'Indeterminado', 'category' => 'indefinite']);
        DB::table('contracts')->insert(['tenant_id' => CUM_TENANT, 'employment_id' => $this->org['employment'], 'contract_type_id' => $type, 'number' => 'C-1',
            'status' => 'active', 'valid_from' => '2024-01-01', 'document_id' => $doc]);
    });

    cum($this->hr, 'POST', '/compliance/inspection-files', ['employment_ids' => [], 'period_from' => '2026-10-01', 'period_to' => '2026-11-30'])->assertStatus(422);
    $made = cum($this->hr, 'POST', '/compliance/inspection-files', ['employment_ids' => [$this->org['employment']], 'period_from' => '2026-10-01', 'period_to' => '2026-11-30']);
    $made->assertCreated();
    $this->assertMatchesOpenApi($made, 'post', '/compliance/inspection-files', 201);
    expect($made->json('data.status'))->toBe('building');
    $id = (string) $made->json('data.id');
    cum($this->hr, 'GET', '/compliance/inspection-files/'.$id.'/download-link')->assertStatus(409);

    cumDispatch('inspection_file.%');
    $show = cum($this->hr, 'GET', '/compliance/inspection-files/'.$id);
    $show->assertOk();
    $this->assertMatchesOpenApi($show, 'get', '/compliance/inspection-files/{id}', 200);
    expect($show->json('data.status'))->toBe('ready')
        ->and($show->json('data.manifest_sha256'))->toHaveLength(64)
        ->and($show->json('data.missing_count'))->toBeGreaterThan(0)
        ->and(collect($show->json('data.items'))->where('section', 'payslips')->where('is_missing', true)->pluck('period_code')->all())->toContain('2026-10', '2026-11')
        ->and(collect($show->json('data.items'))->where('section', 'contracts')->first()['document_id'])->toBe($doc);

    $link = cum($this->hr, 'GET', '/compliance/inspection-files/'.$id.'/download-link');
    $link->assertOk();
    $this->assertMatchesOpenApi($link, 'get', '/compliance/inspection-files/{id}/download-link', 200);
    TenancyScope::runAs(CUM_TENANT, function () use ($id, $show): void {
        $entry = DB::table('compliance_ledger_entries')->where('subject_id', $id)->where('entry_type', 'inspection_file.generated')->first();
        expect($entry)->not->toBeNull()->and($entry->actor_user_id)->toBe($this->hr->id)
            ->and(json_decode((string) $entry->payload_canonical, true)['manifest_sha256'])->toBe($show->json('data.manifest_sha256'));
    });

    // Un empleado sin permiso no lo pide; otra organización no lo ve.
    cum($this->employee, 'POST', '/compliance/inspection-files', ['employment_ids' => [$this->org['employment']], 'period_from' => '2026-10-01', 'period_to' => '2026-11-30'])->assertForbidden();
    cum($this->outsider, 'GET', '/compliance/inspection-files/'.$id)->assertNotFound();
});

it('CUM-7 · registra la notificación con efectos y plazo en días hábiles, avisa, vence y archiva la respuesta con su cargo', function (): void {
    // Depositada un sábado: surte efectos el lunes 30/11 y los 3 días hábiles corren desde el martes: vence el jueves 3/12.
    $late = cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'SUNAFIL-001',
        'deposited_at' => '2026-11-28T15:00:00-05:00', 'notice_kind' => 'information_requirement', 'response_days' => 3, 'responsible_user_id' => $this->hr->id]);
    $late->assertCreated();
    $this->assertMatchesOpenApi($late, 'post', '/compliance/sunafil-notices', 201);
    expect($late->json('data.effective_on'))->toBe('2026-11-30')->and($late->json('data.due_on'))->toBe('2026-12-03')->and($late->json('data.status'))->toBe('assigned');

    // Depositada el jueves 10/12: vence el martes 15/12 y quedan 2 días hábiles: entra en el aviso.
    $soon = cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'SUNAFIL-002',
        'deposited_at' => '2026-12-10T18:00:00-05:00', 'response_days' => 3]);
    $soon->assertCreated();
    expect($soon->json('data.due_on'))->toBe('2026-12-15')->and($soon->json('data.business_days_left'))->toBe(2)->and($soon->json('data.status'))->toBe('new');

    cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'SUNAFIL-002', 'deposited_at' => '2026-12-10T18:00:00-05:00'])->assertStatus(409);
    cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'X', 'deposited_at' => '2026-12-10'])->assertStatus(422);

    $stats = TenancyScope::runAs(CUM_TENANT, fn () => app(\App\Modules\Compliance\Application\MailboxNotices::class)->sweep('2026-12-11'));
    expect($stats['overdue'])->toBe(1)->and($stats['due_alerts'])->toBe(1);
    // Barrer dos veces no repite el aviso.
    $twice = TenancyScope::runAs(CUM_TENANT, fn () => app(\App\Modules\Compliance\Application\MailboxNotices::class)->sweep('2026-12-11'));
    expect($twice['due_alerts'])->toBe(0);

    $lateId = (string) $late->json('data.id');
    expect(cum($this->hr, 'GET', '/compliance/sunafil-notices/'.$lateId)->json('data.status'))->toBe('overdue');
    cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$lateId.'/answer', ['response_document_id' => cumDocument('Respuesta')])->assertStatus(422);
    $answered = cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$lateId.'/answer', ['response_document_id' => cumDocument('Respuesta'), 'receipt_document_id' => cumDocument('Cargo')]);
    $answered->assertOk();
    $this->assertMatchesOpenApi($answered, 'post', '/compliance/sunafil-notices/{id}/answer', 200);
    expect($answered->json('data.status'))->toBe('answered')->and($answered->json('data.receipt_document_id'))->not->toBeNull();
    // Una respondida no se vuelve a responder (ME-45).
    $again = cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$lateId.'/answer', ['response_document_id' => cumDocument('R2'), 'receipt_document_id' => cumDocument('C2')]);
    $again->assertStatus(409);
    $this->assertMatchesOpenApi($again, 'post', '/compliance/sunafil-notices/{id}/answer', 409);
    cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$lateId.'/close', [])->assertOk();

    $soonId = (string) $soon->json('data.id');
    $prep = cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$soonId.'/prepare');
    $prep->assertStatus(409);
    cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$soonId.'/assign', ['responsible_user_id' => $this->hr->id])->assertOk();
    cum($this->hr, 'POST', '/compliance/sunafil-notices/'.$soonId.'/prepare')->assertOk();

    TenancyScope::runAs(CUM_TENANT, function () use ($lateId): void {
        expect(DB::table('compliance_deadlines')->where('subject_id', $lateId)->value('status'))->toBe('met_late')
            ->and(DB::table('notifications')->where('category', 'compliance.notice_overdue')->exists())->toBeTrue();
    });
    $list = cum($this->hr, 'GET', '/compliance/sunafil-notices');
    $this->assertMatchesOpenApi($list, 'get', '/compliance/sunafil-notices', 200);
    $deadlines = cum($this->hr, 'GET', '/compliance/deadlines');
    $deadlines->assertOk();
    $this->assertMatchesOpenApi($deadlines, 'get', '/compliance/deadlines', 200);
});

it('CUM-7 · la revisión diaria queda en el libro y cada día hábil sin revisión alerta (al segundo, también al administrador)', function (): void {
    $check = cum($this->hr, 'POST', '/compliance/mailbox-checks', ['legal_entity_id' => $this->entity, 'notices_found' => 0]);
    $check->assertOk();
    $this->assertMatchesOpenApi($check, 'post', '/compliance/mailbox-checks', 200);
    $checks = cum($this->hr, 'GET', '/compliance/mailbox-checks');
    $this->assertMatchesOpenApi($checks, 'get', '/compliance/mailbox-checks', 200);
    expect($checks->json('data.0.checked_today'))->toBeTrue();

    // Martes 15/12: lunes 14 sin revisión (y el viernes 11 sí): alerta solo a quien responde.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00:00'));
    TenancyScope::runAs(CUM_TENANT, fn () => app(\App\Modules\Compliance\Application\MailboxNotices::class)->sweep('2026-12-15'));
    TenancyScope::runAs(CUM_TENANT, function (): void {
        $users = DB::table('notifications')->where('category', 'compliance.mailbox_unchecked')->pluck('recipient_user_id')->all();
        expect($users)->toContain($this->hr->id);
    });
});

it('CUM-8 · el libro no admite cambios, detecta una fila alterada y exporta un manifiesto verificable', function (): void {
    cum($this->hr, 'POST', '/compliance/mailbox-checks', ['legal_entity_id' => $this->entity])->assertOk();
    cum($this->hr, 'POST', '/compliance/mailbox-checks', ['legal_entity_id' => $this->entity])->assertOk();
    $chain = 'mailbox:'.$this->entity;

    TenancyScope::runAs(CUM_TENANT, function () use ($chain): void {
        foreach (['UPDATE compliance_ledger_entries SET entry_type = ? WHERE chain_key = ?', 'DELETE FROM compliance_ledger_entries WHERE chain_key = ? AND entry_type = ?'] as $sql) {
            $failed = false;
            try {
                DB::transaction(fn () => DB::statement($sql, str_starts_with($sql, 'UPDATE') ? ['x', $chain] : [$chain, 'mailbox.checked']));
            } catch (Throwable) {
                $failed = true;
            }
            expect($failed)->toBeTrue();
        }
        // Un asiento anónimo no admite usuario.
        $anon = false;
        try {
            DB::transaction(fn () => DB::table('compliance_ledger_entries')->insert(['tenant_id' => CUM_TENANT, 'chain_key' => 'x', 'entry_type' => 'x', 'subject_type' => 'complaint',
                'subject_id' => (string) Str::uuid(), 'payload' => '{}', 'payload_canonical' => '{}', 'actor_kind' => 'anonymous_reporter', 'actor_user_id' => $this->hr->id, 'occurred_at' => now()]));
        } catch (Throwable) {
            $anon = true;
        }
        expect($anon)->toBeTrue();
    });

    $ok = cum($this->auditor, 'POST', '/compliance/ledger/verify', ['chain_key' => $chain]);
    $ok->assertOk();
    $this->assertMatchesOpenApi($ok, 'post', '/compliance/ledger/verify', 200);
    expect($ok->json('data.valid'))->toBeTrue();

    $entries = cum($this->auditor, 'GET', '/compliance/ledger-entries?chain_key='.urlencode($chain));
    $entries->assertOk();
    $this->assertMatchesOpenApi($entries, 'get', '/compliance/ledger-entries', 200);
    TenancyScope::runAs(CUM_TENANT, fn () => expect(DB::table('data_access_logs')->where('user_id', $this->auditor->id)->where('entity_type', 'ComplianceLedgerEntry')->exists())->toBeTrue());
    cum($this->hr, 'GET', '/compliance/ledger-entries')->assertForbidden();

    $export = cum($this->admin, 'POST', '/compliance/evidence-exports', ['subject_type' => 'mailbox_notice', 'subject_id' => (string) Str::uuid(), 'purpose' => 'x']);
    $export->assertNotFound();
    $notice = cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'N-9', 'deposited_at' => '2026-12-10T09:00:00-05:00']);
    $export = cum($this->admin, 'POST', '/compliance/evidence-exports', ['subject_type' => 'mailbox_notice', 'subject_id' => $notice->json('data.id'), 'purpose' => 'Inspección 2026']);
    $export->assertCreated();
    $this->assertMatchesOpenApi($export, 'post', '/compliance/evidence-exports', 201);
    cum($this->admin, 'GET', '/compliance/evidence-exports/'.$export->json('data.id').'/download-link')->assertOk();

    // El manifiesto se verifica sin el sistema: se recalcula cada huella y el encadenamiento.
    TenancyScope::runAs(CUM_TENANT, function () use ($export): void {
        $m = json_decode((string) DB::table('evidence_exports')->where('id', $export->json('data.id'))->value('manifest'), true);
        expect(hash('sha256', ComplianceLedger::canonical($m)))->toBe($export->json('data.manifest_sha256'));
        $prev = $m['genesis_hash'];
        foreach ($m['entries'] as $e) {
            expect($e['prev_hash'])->toBe($prev)->and(hash('sha256', (string) $e['payload_canonical']))->toBe($e['payload_hash']);
            $calc = hash('sha256', implode('|', [$e['prev_hash'], $m['tenant_id'], $m['chain_key'], (string) $e['seq'], $e['entry_type'], $e['subject_type'], $e['subject_id'],
                $e['actor_kind'], $e['actor_user_id'], $e['occurred_at'], $e['payload_hash']]));
            expect($calc)->toBe($e['entry_hash']);
            $prev = $e['entry_hash'];
        }
        expect(DB::table('compliance_ledger_entries')->where('chain_key', 'evidence_exports')->where('entry_type', 'evidence.exported')->exists())->toBeTrue();
    });

    // Alterada por fuera de la aplicación: la verificación señala la fila y abre un incidente.
    TenancyScope::clear();
    DB::statement('RESET ROLE');
    (function () use ($chain): void {
        DB::select("SELECT set_config('app.tenant_id', ?, true)", [CUM_TENANT]);
        DB::statement('ALTER TABLE compliance_ledger_entries DISABLE TRIGGER trg_compliance_ledger_entries_inmutable');
        DB::statement("UPDATE compliance_ledger_entries SET payload_canonical = '{\"notices_found\":9}', payload = '{\"notices_found\":9}' WHERE chain_key = ? AND seq = 1", [$chain]);
        DB::statement('ALTER TABLE compliance_ledger_entries ENABLE TRIGGER trg_compliance_ledger_entries_inmutable');
        DB::select("SELECT set_config('app.tenant_id', '', true)");
    })();
    $bad = cum($this->auditor, 'POST', '/compliance/ledger/verify', ['chain_key' => $chain]);
    expect($bad->json('data.valid'))->toBeFalse()->and($bad->json('data.chains.0.broken_seq'))->toBe(1)
        ->and($bad->json('data.chains.0.incident_id'))->not->toBeNull();

    $anchor = cum($this->auditor, 'POST', '/compliance/ledger/anchors');
    $anchor->assertCreated();
    $this->assertMatchesOpenApi($anchor, 'post', '/compliance/ledger/anchors', 201);
});

it('valida permisos, módulo contratado y aislamiento en las rutas de cumplimiento', function (): void {
    $r = cum($this->employee, 'GET', '/compliance/board');
    $r->assertForbidden();
    $this->assertMatchesOpenApi($r, 'get', '/compliance/board', 403);
    cum($this->employee, 'GET', '/compliance/sunafil-notices')->assertForbidden();

    $notice = cum($this->hr, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'N-1', 'deposited_at' => '2026-12-10T09:00:00-05:00']);
    cum($this->outsider, 'GET', '/compliance/sunafil-notices/'.$notice->json('data.id'))->assertNotFound();
    cum($this->outsider, 'POST', '/compliance/sunafil-notices', ['legal_entity_id' => $this->entity, 'notice_reference' => 'N-2', 'deposited_at' => '2026-12-10T09:00:00-05:00'])->assertStatus(422);
    expect(cum($this->outsider, 'GET', '/compliance/sunafil-notices')->json('data'))->toBe([]);

    IdentityFixtures::disableModule(CUM_TENANT, 'compliance');
    $off = cum($this->hr, 'GET', '/compliance/board');
    $off->assertForbidden();
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
