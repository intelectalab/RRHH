<?php

/**
 * REC-1 a REC-4 · Valores e insignias, reconocer a un compañero, muro con moderación y reporte.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Marta (jefa) y Juan (Operario, su reporte) trabajan en Operaciones;
 * Lucía trabaja en la misma empresa en Administración, sin relación con ellos.
 */

use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const REC_TENANT = 'aaaaaaaa-4ec0-4000-8000-00000000000a';
const REC_OTHER = 'bbbbbbbb-4ec0-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(REC_TENANT, 'rec-org');
    F::tenant(REC_OTHER, 'rec-otra');
    $this->org = F::organization(REC_TENANT);
    $this->hr = F::user(REC_TENANT, 'rrhh');
    $this->boss = F::user(REC_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(REC_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(REC_OTHER, 'rrhh');
    $this->emp = $this->org['employment'];
    $this->bossEmp = $this->org['bossEmployment'];

    TenancyScope::runAs(REC_TENANT, function (): void {
        $this->unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        $this->adminUnit = (string) DB::table('org_units')->insertGetId(['tenant_id' => REC_TENANT, 'code' => 'ADM', 'name' => 'Administración']);
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => REC_TENANT, 'first_names' => 'Lucía', 'paternal_surname' => 'Prueba']);
        $this->luciaEmp = (string) DB::table('employments')->insertGetId(['tenant_id' => REC_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'],
            'employee_code' => 'LUCIA', 'hire_date' => '2024-01-01', 'status' => 'active']);
        DB::table('employment_assignments')->insert(['tenant_id' => REC_TENANT, 'employment_id' => $this->luciaEmp, 'job_profile_id' => DB::table('job_profiles')->where('code', 'OPE')->value('id'),
            'org_unit_id' => $this->adminUnit, 'site_id' => $this->org['site'], 'valid_from' => '2024-01-01']);
        $this->luciaPerson = $person;
    });
    $this->lucia = F::user(REC_TENANT, 'empleado', $this->luciaPerson);
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function rec($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * @return array{value: string, badge: string}
 */
function recCatalog(object $t): array
{
    $value = rec($t->hr, 'POST', '/company-values', ['name' => 'Colaboración', 'description' => 'Trabajamos juntos', 'icon' => 'handshake']);
    expect($value->status())->toBe(201, (string) $value->getContent());
    $badge = rec($t->hr, 'POST', '/recognition-badges', ['company_value_id' => $value->json('data.id'), 'name' => 'Mano amiga', 'icon' => 'star']);
    expect($badge->status())->toBe(201, (string) $badge->getContent());

    return ['value' => (string) $value->json('data.id'), 'badge' => (string) $badge->json('data.id')];
}

it('REC-1 configura valores e insignias y los desactiva sin perder el historial', function (): void {
    $value = rec($this->hr, 'POST', '/company-values', ['name' => 'Seguridad primero']);
    $this->assertMatchesOpenApi($value, 'post', '/company-values', 201);
    $id = (string) $value->json('data.id');

    $noName = rec($this->hr, 'POST', '/company-values', ['description' => 'x']);
    $this->assertMatchesOpenApi($noName, 'post', '/company-values', 422);
    $forbidden = rec($this->employee, 'POST', '/company-values', ['name' => 'X']);
    $this->assertMatchesOpenApi($forbidden, 'post', '/company-values', 403);

    $badge = rec($this->hr, 'POST', '/recognition-badges', ['company_value_id' => $id, 'name' => 'Ojo de halcón']);
    $this->assertMatchesOpenApi($badge, 'post', '/recognition-badges', 201);
    $noValue = rec($this->hr, 'POST', '/recognition-badges', ['name' => 'Suelta']);
    $this->assertMatchesOpenApi($noValue, 'post', '/recognition-badges', 422);

    $upd = rec($this->hr, 'PATCH', '/company-values/'.$id, ['description' => 'Antes que todo']);
    $this->assertMatchesOpenApi($upd, 'patch', '/company-values/{id}', 200);

    // Un reconocimiento con ese valor queda en el historial aunque se desactive.
    rec($this->boss, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $id, 'message' => 'Detectó el riesgo a tiempo'])->assertStatus(201);
    $off = rec($this->hr, 'POST', '/company-values/'.$id.'/deactivate');
    $this->assertMatchesOpenApi($off, 'post', '/company-values/{id}/deactivate', 200);
    expect($off->json('data.status'))->toBe('inactive')->and($off->json('data.recognitions_count'))->toBe(1);
    $again = rec($this->hr, 'POST', '/company-values/'.$id.'/deactivate');
    $this->assertMatchesOpenApi($again, 'post', '/company-values/{id}/deactivate', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');

    $active = rec($this->employee, 'GET', '/company-values');
    $this->assertMatchesOpenApi($active, 'get', '/company-values', 200);
    expect(collect($active->json('data'))->pluck('id')->all())->not->toContain($id);
    $all = rec($this->hr, 'GET', '/company-values?filter[status]=all');
    expect(collect($all->json('data'))->pluck('id')->all())->toContain($id);

    $on = rec($this->hr, 'POST', '/company-values/'.$id.'/activate');
    $this->assertMatchesOpenApi($on, 'post', '/company-values/{id}/activate', 200);

    $bOff = rec($this->hr, 'POST', '/recognition-badges/'.$badge->json('data.id').'/deactivate');
    $this->assertMatchesOpenApi($bOff, 'post', '/recognition-badges/{id}/deactivate', 200);
    $bOn = rec($this->hr, 'POST', '/recognition-badges/'.$badge->json('data.id').'/activate');
    $this->assertMatchesOpenApi($bOn, 'post', '/recognition-badges/{id}/activate', 200);
    $bUpd = rec($this->hr, 'PATCH', '/recognition-badges/'.$badge->json('data.id'), ['name' => 'Ojo atento']);
    $this->assertMatchesOpenApi($bUpd, 'patch', '/recognition-badges/{id}', 200);
    $list = rec($this->employee, 'GET', '/recognition-badges');
    $this->assertMatchesOpenApi($list, 'get', '/recognition-badges', 200);

    $foreign = rec($this->outsider, 'POST', '/company-values/'.$id.'/deactivate');
    expect($foreign->status())->toBe(404);

    TenancyScope::runAs(REC_TENANT, fn () => IdentityFixtures::disableModule(REC_TENANT, 'engagement'));
    $disabled = rec($this->hr, 'GET', '/company-values');
    expect($disabled->status())->toBe(403)->and($disabled->json('error.code'))->toBe('module_not_enabled');
});

it('REC-2 reconoce a un compañero, avisa al reconocido y a su jefe, y nadie se reconoce a sí mismo', function (): void {
    $c = recCatalog($this);

    $self = rec($this->employee, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Yo mismo']);
    $this->assertMatchesOpenApi($self, 'post', '/recognitions', 422);
    expect($self->json('error.code'))->toBe('self_recognition');

    $noMessage = rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value']]);
    $this->assertMatchesOpenApi($noMessage, 'post', '/recognitions', 422);

    $given = rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'],
        'recognition_badge_id' => $c['badge'], 'message' => 'Gracias por ayudarme con el inventario', 'visibility' => 'public']);
    $this->assertMatchesOpenApi($given, 'post', '/recognitions', 201);
    $id = (string) $given->json('data.id');
    expect($given->json('data.recipients.0.org_unit_id'))->toBe($this->unit)
        ->and($given->json('data.badge.name'))->toBe('Mano amiga');

    TenancyScope::runAs(REC_TENANT, function () use ($id): void {
        $notified = DB::table('notifications')->where('category', 'recognition.received')->where('subject_id', $id)->pluck('recipient_user_id')->map(fn ($v): string => (string) $v)->all();
        expect($notified)->toContain((string) $this->employee->id)->toContain((string) $this->boss->id)
            ->and(OutboxEvent::query()->where('event_type', DomainEventTypes::RECOGNITION_GIVEN)->where('aggregate_id', $id)->exists())->toBeTrue();
    });

    // Aparece en la ficha del reconocido.
    $ficha = rec($this->hr, 'GET', '/employments/'.$this->emp.'/recognitions');
    $this->assertMatchesOpenApi($ficha, 'get', '/employments/{employment_id}/recognitions', 200);
    expect(collect($ficha->json('data.received'))->pluck('id')->all())->toContain($id);
    $foreign = rec($this->outsider, 'GET', '/employments/'.$this->emp.'/recognitions');
    $this->assertMatchesOpenApi($foreign, 'get', '/employments/{employment_id}/recognitions', 404);

    $show = rec($this->employee, 'GET', '/recognitions/'.$id);
    $this->assertMatchesOpenApi($show, 'get', '/recognitions/{id}', 200);
    $foreignShow = rec($this->outsider, 'GET', '/recognitions/'.$id);
    $this->assertMatchesOpenApi($foreignShow, 'get', '/recognitions/{id}', 404);
});

it('REC-3 muro: lo privado solo lo ven los involucrados, reacciones, comentarios y moderación con motivo', function (): void {
    $c = recCatalog($this);
    $public = rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Público'])->json('data.id');
    $private = rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Privado',
        'visibility' => 'private'])->json('data.id');

    $hrWall = rec($this->hr, 'GET', '/recognitions');
    $this->assertMatchesOpenApi($hrWall, 'get', '/recognitions', 200);
    expect(collect($hrWall->json('data'))->pluck('id')->all())->toContain($public)->not->toContain($private);
    // Receptor y su jefe ven también lo privado (RN-REC-04).
    expect(collect(rec($this->employee, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->toContain($private);
    expect(collect(rec($this->boss, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->toContain($private);

    $react = rec($this->hr, 'POST', '/recognitions/'.$public.'/reactions', ['kind' => 'applause']);
    $this->assertMatchesOpenApi($react, 'post', '/recognitions/{id}/reactions', 200);
    expect($react->json('data.reactions.applause'))->toBe(1)->and($react->json('data.my_reactions'))->toBe(['applause']);
    $unreact = rec($this->hr, 'DELETE', '/recognitions/'.$public.'/reactions/applause');
    $this->assertMatchesOpenApi($unreact, 'delete', '/recognitions/{id}/reactions/{kind}', 200);

    $comment = rec($this->boss, 'POST', '/recognitions/'.$public.'/comments', ['body' => '¡Bien merecido!']);
    $this->assertMatchesOpenApi($comment, 'post', '/recognitions/{id}/comments', 201);
    $commentId = (string) $comment->json('data.comments.0.id');
    $emptyComment = rec($this->boss, 'POST', '/recognitions/'.$public.'/comments', ['body' => ' ']);
    $this->assertMatchesOpenApi($emptyComment, 'post', '/recognitions/{id}/comments', 422);

    $hideComment = rec($this->hr, 'POST', '/recognition-comments/'.$commentId.'/hide', ['reason' => 'Fuera de tono']);
    $this->assertMatchesOpenApi($hideComment, 'post', '/recognition-comments/{id}/hide', 200);
    $hideCommentAgain = rec($this->hr, 'POST', '/recognition-comments/'.$commentId.'/hide', ['reason' => 'Otra vez']);
    $this->assertMatchesOpenApi($hideCommentAgain, 'post', '/recognition-comments/{id}/hide', 409);

    $forbidden = rec($this->employee, 'POST', '/recognitions/'.$public.'/hide', ['reason' => 'No me gusta']);
    $this->assertMatchesOpenApi($forbidden, 'post', '/recognitions/{id}/hide', 403);
    $noReason = rec($this->hr, 'POST', '/recognitions/'.$public.'/hide');
    $this->assertMatchesOpenApi($noReason, 'post', '/recognitions/{id}/hide', 422);
    $hidden = rec($this->hr, 'POST', '/recognitions/'.$public.'/hide', ['reason' => 'Contiene datos personales']);
    $this->assertMatchesOpenApi($hidden, 'post', '/recognitions/{id}/hide', 200);
    expect($hidden->json('data.status'))->toBe('hidden')->and($hidden->json('data.hidden_reason'))->toBe('Contiene datos personales');
    $twice = rec($this->hr, 'POST', '/recognitions/'.$public.'/hide', ['reason' => 'Otra vez']);
    $this->assertMatchesOpenApi($twice, 'post', '/recognitions/{id}/hide', 409);
    expect($twice->json('error.code'))->toBe('invalid_transition');

    // Deja de verse en el muro, el autor lo ve con el motivo y recibe aviso (RN-REC-03).
    expect(collect(rec($this->employee, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->not->toContain($public);
    $author = rec($this->lucia, 'GET', '/recognitions/'.$public);
    expect($author->json('data.hidden_reason'))->toBe('Contiene datos personales');
    $onHidden = rec($this->boss, 'POST', '/recognitions/'.$public.'/comments', ['body' => 'Hola']);
    expect($onHidden->status())->toBe(404);
    $authorComment = rec($this->lucia, 'POST', '/recognitions/'.$public.'/comments', ['body' => 'Hola']);
    $this->assertMatchesOpenApi($authorComment, 'post', '/recognitions/{id}/comments', 409);
    TenancyScope::runAs(REC_TENANT, function () use ($public): void {
        expect(DB::table('notifications')->where('category', 'recognition.hidden')->where('recipient_user_id', $this->lucia->id)->exists())->toBeTrue()
            ->and(OutboxEvent::query()->where('event_type', DomainEventTypes::RECOGNITION_HIDDEN)->where('aggregate_id', $public)->exists())->toBeTrue();
    });
    $moderation = rec($this->hr, 'GET', '/recognitions?filter[status]=hidden');
    expect(collect($moderation->json('data'))->pluck('id')->all())->toContain($public);
});

it('REC-3 con el muro desactivado solo ven el reconocimiento el emisor, el receptor y su jefe', function (): void {
    $c = recCatalog($this);
    TenancyScope::runAs(REC_TENANT, fn () => app(ParameterResolver::class)->set('reconocimientos.muro_activo', false, 'organization', null, '2026-01-01', 'Sin muro'));
    $id = rec($this->boss, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Buen turno'])->json('data.id');

    expect(collect(rec($this->lucia, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->not->toContain($id)
        ->and(collect(rec($this->employee, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->toContain($id)
        ->and(collect(rec($this->boss, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->toContain($id);
    expect(rec($this->lucia, 'GET', '/recognitions/'.$id)->status())->toBe(404);
});

it('RN-REC-05 el reconocimiento de quien cesó sale del muro y queda en su ficha', function (): void {
    $c = recCatalog($this);
    $id = rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Gracias'])->json('data.id');
    TenancyScope::runAs(REC_TENANT, fn () => DB::table('employments')->where('id', $this->emp)->update(['status' => 'terminated', 'termination_date' => '2026-12-10']));

    expect(collect(rec($this->hr, 'GET', '/recognitions')->json('data'))->pluck('id')->all())->not->toContain($id);
    expect(collect(rec($this->hr, 'GET', '/employments/'.$this->emp.'/recognitions')->json('data.received'))->pluck('id')->all())->toContain($id);
});

it('REC-4 reporta por valor y unidad, incluidas las unidades sin reconocimientos, y se exporta', function (): void {
    $c = recCatalog($this);
    rec($this->lucia, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp, $this->bossEmp], 'company_value_id' => $c['value'], 'message' => 'Equipo'])->assertStatus(201);
    rec($this->boss, 'POST', '/recognitions', ['recipient_employment_ids' => [$this->emp], 'company_value_id' => $c['value'], 'message' => 'Bien'])->assertStatus(201);

    // created_at lo pone el reloj de la base, no el de la prueba.
    [$from, $to] = [date('Y-m-d', time() - 86400), date('Y-m-d', time() + 86400)];
    $r = rec($this->hr, 'GET', "/recognition-report?from={$from}&to={$to}&".'filter[legal_entity_id]='.$this->org['entity'].'&filter[site_id]='.$this->org['site']);
    $this->assertMatchesOpenApi($r, 'get', '/recognition-report', 200);
    expect($r->json('data.totals.recognitions'))->toBe(2)
        ->and($r->json('data.by_value.0.recognitions'))->toBe(2)
        ->and($r->json('data.top_receivers.0.employment_id'))->toBe($this->emp);
    $units = collect($r->json('data.by_unit'))->keyBy('org_unit_id');
    expect($units[$this->unit]['recognitions_received'])->toBe(3)
        ->and($units[$this->adminUnit]['without_recognitions'])->toBeTrue();

    $bad = rec($this->hr, 'GET', '/recognition-report?from=2026-12-31&to=2026-12-01');
    $this->assertMatchesOpenApi($bad, 'get', '/recognition-report', 422);
    $forbidden = rec($this->employee, 'GET', '/recognition-report');
    $this->assertMatchesOpenApi($forbidden, 'get', '/recognition-report', 403);

    $export = rec($this->hr, 'POST', '/exports', ['resource' => 'recognition_report', 'format' => 'csv', 'filters' => ['from' => $from, 'to' => $to]]);
    expect($export->status())->toBe(201, (string) $export->getContent());
});
