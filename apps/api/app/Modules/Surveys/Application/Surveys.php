<?php

namespace App\Modules\Surveys\Application;

use App\Modules\Surveys\Domain\Anonymity;
use App\Modules\Surveys\Domain\SurveyStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * ENC-1 · ENC-2 · ENC-3 · Constructor, plantillas, distribución y ciclo de vida de la encuesta (ME-30).
 *
 *  - ENC-1 · Preguntas de escala, opción única y múltiple, texto, eNPS y matriz, con secciones, lógica de salto
 *    («mostrar si la pregunta X tiene alguno de estos valores») y traducciones. Se edita solo en borrador; una
 *    encuesta ya programada o lanzada no cambia sus preguntas: se versiona (new-version).
 *  - ENC-2 · Se crea desde una plantilla de fábrica (template_code) o de la organización (survey_template_id).
 *  - ENC-3 · Al lanzar, la población de los segmentos invitados queda fijada con su segmento de ese día (unidad, sede,
 *    empresa, nivel y antigüedad): quien cambia de área cuenta en el segmento del lanzamiento (M-ENC §13). Cada
 *    invitado recibe un código de acceso para responder por enlace o en un kiosko sin usuario.
 *  - RN-ENC-04 · Tras lanzar no se cambia el anonimato ni la población (un disparador de la base también lo impide).
 *  - RN-ENC-09 · Publicar con participación bajo el mínimo exige confirmarlo con una nota.
 */
final class Surveys
{
    public const KINDS = ['climate', 'engagement', 'onboarding', 'exit', 'pulse', 'enps', 'custom'];

    public const QUESTION_KINDS = ['scale', 'enps', 'single_choice', 'multiple_choice', 'text', 'matrix'];

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private M $machine;

    public function __construct(
        private readonly SurveyAccess $access,
        private readonly SurveyTemplateCatalog $catalog,
        private readonly ParameterResolver $parameters,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    // ── Consultas ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('surveys')->whereNull('deleted_at');
        if (isset($filters['status']) && is_string($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (isset($filters['kind']) && is_string($filters['kind'])) {
            $q->where('kind', $filters['kind']);
        }
        if (isset($filters['q']) && is_string($filters['q']) && $filters['q'] !== '') {
            $q->where('title', 'ilike', '%'.$filters['q'].'%');
        }

        return array_values($q->orderByDesc('created_at')->limit(200)->get()->map(fn (\stdClass $s): array => $this->present($s, false))->all());
    }

    public function find(string $id): \stdClass
    {
        if (! SurveyAccess::isUuid($id)) {
            throw SurveyAccess::notFound();
        }
        $s = DB::table('surveys')->where('id', $id)->whereNull('deleted_at')->first();
        if ($s === null) {
            throw SurveyAccess::notFound();
        }

        return $s;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * Preguntas ordenadas, en un idioma (con la traducción si existe).
     *
     * @return list<array<string, mixed>>
     */
    public function questions(string $surveyId, ?string $language = null): array
    {
        return array_values(DB::table('survey_questions')->where('survey_id', $surveyId)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('id')->get()->map(fn (\stdClass $q): array => $this->presentQuestion($q, $language))->all());
    }

    /**
     * ENC-1 · Vista previa como la verá el colaborador (formulario móvil con el aviso de anonimato).
     *
     * @return array<string, mixed>
     */
    public function preview(string $id, ?string $language): array
    {
        $s = $this->find($id);
        $lang = in_array($language, SurveyTemplateCatalog::LANGUAGES, true) ? $language : null;

        return $this->form($s, $lang);
    }

    /**
     * Formulario para responder.
     *
     * @return array<string, mixed>
     */
    public function form(\stdClass $s, ?string $language): array
    {
        return [
            'survey_id' => (string) $s->id,
            'title' => (string) $s->title,
            'description' => $s->description,
            'is_anonymous' => (bool) $s->is_anonymous,
            'anonymity_notice' => (string) trans($s->is_anonymous ? 'surveys.form.anonymous_notice' : 'surveys.form.identified_notice', ['min' => (int) $s->min_responses_per_segment]),
            'closes_at' => $s->closes_at === null ? null : CarbonImmutable::parse((string) $s->closes_at)->toIso8601String(),
            'languages' => $this->array($s->languages) ?: ['es'],
            'language' => $language ?? 'es',
            'questions' => $this->questions((string) $s->id, $language),
        ];
    }

    // ── Plantillas (ENC-2) ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    public function templates(): array
    {
        $own = DB::table('survey_templates')->whereNull('deleted_at')->orderBy('name')->get()->map(fn (\stdClass $t): array => [
            'id' => (string) $t->id,
            'template_code' => null,
            'is_system' => false,
            'name' => (string) $t->name,
            'description' => $t->description,
            'kind' => (string) $t->kind,
            'dimensions' => $this->array($t->dimensions),
            'questions' => json_decode((string) $t->questions, true) ?: [],
        ])->all();

        return [...$this->catalog->all(), ...$own];
    }

    /**
     * ENC-2 · Guarda una plantilla propia desde una encuesta o con sus preguntas.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveTemplate(array $input, string $userId): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200) {
            throw SurveyAccess::invalid('name', (string) trans('surveys.validation.name_required'));
        }
        if (isset($input['survey_id'])) {
            $s = $this->find((string) $input['survey_id']);
            $kind = (string) $s->kind;
            $dimensions = $this->array($s->dimensions);
            $questions = array_map(fn (array $q): array => array_diff_key($q, ['id' => 1]), $this->questions((string) $s->id));
        } else {
            $kind = (string) ($input['kind'] ?? '');
            if (! in_array($kind, self::KINDS, true)) {
                throw SurveyAccess::invalid('kind', (string) trans('surveys.validation.kind_invalid'));
            }
            $questions = $this->validateQuestions($input['questions'] ?? null, $kind);
            $dimensions = $this->dimensions($input['dimensions'] ?? null, $questions);
        }
        if ($questions === []) {
            throw SurveyAccess::invalid('questions', (string) trans('surveys.validation.questions_required'));
        }

        return DB::transaction(function () use ($name, $input, $kind, $dimensions, $questions, $userId): array {
            $id = (string) DB::table('survey_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $name,
                'description' => isset($input['description']) ? mb_substr((string) $input['description'], 0, 2000) : null, 'kind' => $kind,
                'dimensions' => $this->pgArray($dimensions), 'questions' => json_encode($questions, JSON_THROW_ON_ERROR), 'created_by_user_id' => $userId]);
            $this->audit->record('survey_template.created', 'survey_template', $id, null, ['name' => $name, 'kind' => $kind, 'questions' => count($questions)]);

            return ['id' => $id, 'template_code' => null, 'is_system' => false, 'name' => $name, 'kind' => $kind, 'dimensions' => $dimensions, 'questions' => $questions];
        });
    }

    // ── Constructor (ENC-1) ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $base = [];
        if (isset($input['template_code'])) {
            $base = $this->catalog->get((string) $input['template_code']) ?? throw SurveyAccess::invalid('template_code', (string) trans('surveys.validation.template_invalid'));
        } elseif (isset($input['survey_template_id'])) {
            $t = SurveyAccess::isUuid($input['survey_template_id']) ? DB::table('survey_templates')->where('id', $input['survey_template_id'])->whereNull('deleted_at')->first() : null;
            if ($t === null) {
                throw SurveyAccess::invalid('survey_template_id', (string) trans('surveys.validation.template_invalid'));
            }
            $base = ['kind' => (string) $t->kind, 'dimensions' => $this->array($t->dimensions), 'questions' => json_decode((string) $t->questions, true) ?: []];
        }
        $input += ['kind' => $base['kind'] ?? null, 'questions' => $base['questions'] ?? [], 'dimensions' => $base['dimensions'] ?? null];
        $data = $this->surveyInput($input, null);
        $questions = $this->validateQuestions($input['questions'], (string) $data['kind']);
        $audiences = $this->validateAudiences($input['audiences'] ?? []);
        $data['dimensions'] = $this->pgArray($this->dimensions($input['dimensions'], $questions));

        return DB::transaction(function () use ($data, $questions, $audiences, $userId, $input): array {
            $id = (string) DB::table('surveys')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'version' => 1,
                'created_by_user_id' => $userId, 'template_code' => isset($input['template_code']) ? (string) $input['template_code'] : null,
                'survey_template_id' => isset($input['survey_template_id']) ? (string) $input['survey_template_id'] : null] + $data);
            $this->replaceQuestions($id, $questions);
            $this->replaceAudiences($id, $audiences);
            $after = $this->show($id);
            $this->audit->record('survey.created', 'survey', $id, null, ['title' => $after['title'], 'kind' => $after['kind'], 'is_anonymous' => $after['is_anonymous'], 'questions' => count($questions)]);

            return $after;
        });
    }

    /**
     * Solo en borrador: lo programado o lanzado no cambia (se versiona).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $s = $this->find($id);
        if ($s->status !== 'draft') {
            throw new AyniException('survey_locked', 409, (string) trans('surveys.locked'));
        }
        if (isset($input['status'])) {
            unset($input['status']);
        }
        $data = $this->surveyInput($input + (array) $s, $s);
        $questions = array_key_exists('questions', $input) ? $this->validateQuestions($input['questions'], (string) $data['kind']) : null;
        $audiences = array_key_exists('audiences', $input) ? $this->validateAudiences($input['audiences']) : null;
        if ($questions !== null || array_key_exists('dimensions', $input)) {
            $data['dimensions'] = $this->pgArray($this->dimensions($input['dimensions'] ?? null, $questions ?? $this->questions($id)));
        }
        DB::transaction(function () use ($s, $data, $questions, $audiences): void {
            DB::table('surveys')->where('id', $s->id)->update($data + ['lock_version' => DB::raw('lock_version + 1')]);
            if ($questions !== null) {
                $this->replaceQuestions((string) $s->id, $questions);
            }
            if ($audiences !== null) {
                $this->replaceAudiences((string) $s->id, $audiences);
            }
            $this->audit->record('survey.updated', 'survey', (string) $s->id, ['title' => $s->title, 'is_anonymous' => (bool) $s->is_anonymous], array_intersect_key($data, array_flip(['title', 'is_anonymous', 'min_responses_per_segment', 'opens_at', 'closes_at'])));
        });

        return $this->show($id);
    }

    /**
     * ENC-1 · Versión nueva en borrador con las mismas preguntas, población y configuración.
     *
     * @return array<string, mixed>
     */
    public function newVersion(string $id, ?string $userId): array
    {
        $s = $this->find($id);
        if ($s->status === 'draft') {
            throw new AyniException('survey_is_draft', 409, (string) trans('surveys.still_draft'));
        }

        return DB::transaction(function () use ($s, $userId): array {
            $copy = array_intersect_key((array) $s, array_flip(['title', 'kind', 'description', 'is_anonymous', 'min_responses_per_segment', 'segment_dimensions',
                'recurrence', 'legal_entity_id', 'survey_template_id', 'template_code', 'dimensions', 'languages', 'reminder_every_days', 'min_participation_pct',
                'delivery', 'trigger', 'trigger_day_offset']));
            $newId = (string) DB::table('surveys')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'version' => (int) $s->version + 1,
                'previous_version_id' => $s->id, 'created_by_user_id' => $userId] + $copy);
            $this->replaceQuestions($newId, array_map(fn (array $q): array => array_diff_key($q, ['id' => 1]), $this->questions((string) $s->id)));
            $this->replaceAudiences($newId, array_values(array_map(fn (\stdClass $a): array => array_intersect_key((array) $a, array_flip(['legal_entity_id', 'site_id', 'org_unit_id', 'job_level_id', 'include_all'])),
                DB::table('survey_audiences')->where('survey_id', $s->id)->get()->all())));
            $this->audit->record('survey.versioned', 'survey', $newId, null, ['previous_version_id' => $s->id, 'version' => (int) $s->version + 1]);

            return $this->show($newId);
        });
    }

    // ── Ciclo de vida (ME-30) ───────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function schedule(string $id, array $input): array
    {
        $s = $this->find($id);
        $to = $this->machine->getNextState((string) $s->status, M::SCHEDULE);
        $opens = isset($input['opens_at']) ? $this->dateTime($input['opens_at'], 'opens_at') : ($s->opens_at === null ? null : CarbonImmutable::parse((string) $s->opens_at));
        if ($opens === null || ! $opens->isFuture()) {
            throw SurveyAccess::invalid('opens_at', (string) trans('surveys.validation.opens_future'));
        }
        $this->assertReady($s);
        DB::transaction(function () use ($s, $to, $opens): void {
            DB::table('surveys')->where('id', $s->id)->update(['status' => $to, 'opens_at' => $opens->toDateTimeString()]);
            $this->audit->record('survey.scheduled', 'survey', (string) $s->id, ['status' => $s->status], ['status' => $to, 'opens_at' => $opens->toIso8601String()]);
            $this->outbox->record(DomainEventTypes::SURVEY_SCHEDULED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'opens_at' => $opens->toIso8601String()]);
        });

        return $this->show($id);
    }

    /**
     * ENC-3 · Lanza: fija la población con su segmento del día, genera los códigos de acceso y envía las invitaciones.
     * Una encuesta automática (por hito de ingreso o salida) abre sin población: la suman sus disparadores.
     *
     * @return array<string, mixed>
     */
    public function launch(string $id, ?string $userId): array
    {
        $s = $this->find($id);
        $to = $this->machine->getNextState((string) $s->status, M::LAUNCH);
        $this->assertReady($s);
        $population = $s->delivery === 'automatic' ? [] : $this->population($s);
        if ($s->delivery !== 'automatic' && $population === []) {
            throw new AyniException('empty_population', 422, (string) trans('surveys.validation.population_empty'), [['field' => 'audiences', 'rule' => 'empty', 'message' => (string) trans('surveys.validation.population_empty')]]);
        }
        $invited = DB::transaction(function () use ($s, $to, $population, $userId): int {
            $now = now();
            DB::table('surveys')->where('id', $s->id)->update(['status' => $to, 'launched_at' => $now, 'opens_at' => $s->opens_at ?? $now]);
            foreach ($population as $employment) {
                $this->invite($s, $employment);
            }
            $this->audit->record('survey.launched', 'survey', (string) $s->id, ['status' => $s->status], ['status' => $to, 'invited' => count($population), 'by' => $userId ?? 'system']);
            $this->outbox->record(DomainEventTypes::SURVEY_LAUNCHED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'kind' => (string) $s->kind,
                'is_anonymous' => (bool) $s->is_anonymous, 'invited' => count($population)]);

            return count($population);
        });
        if ($invited > 0) {
            $this->notifyInvited((string) $s->id, 'surveys.invited');
        }

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $id, ?string $userId): array
    {
        $s = $this->find($id);
        $to = $this->machine->getNextState((string) $s->status, M::CLOSE);
        DB::transaction(function () use ($s, $to, $userId): void {
            DB::table('surveys')->where('id', $s->id)->update(['status' => $to, 'closed_at' => now(), 'closes_at' => $s->closes_at ?? now()]);
            [$invited, $responded] = $this->participationCounts((string) $s->id);
            $responses = (int) DB::table('survey_responses')->where('survey_id', $s->id)->count();
            $this->audit->record('survey.closed', 'survey', (string) $s->id, ['status' => $s->status], ['status' => $to, 'invited' => $invited, 'responses' => $responses, 'by' => $userId ?? 'system']);
            $this->outbox->record(DomainEventTypes::SURVEY_CLOSED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'invited' => $invited, 'responses' => $responses]);
        });

        return $this->show($id);
    }

    /**
     * RN-ENC-09 · Con participación bajo el mínimo, publicar exige confirmarlo con una nota.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function publish(string $id, array $input): array
    {
        $s = $this->find($id);
        $to = $this->machine->getNextState((string) $s->status, M::PUBLISH);
        [$invited, $responded] = $this->participationCounts((string) $s->id);
        $pct = $invited === 0 ? 0 : intdiv($responded * 1000, $invited) / 10;
        $min = $s->min_participation_pct !== null ? (float) $s->min_participation_pct : (float) ($this->parameters->value('encuestas.participacion_minima_pct', $s->legal_entity_id === null ? null : (string) $s->legal_entity_id) ?? 0);
        $note = isset($input['note']) && is_string($input['note']) ? trim($input['note']) : '';
        if ($pct < $min && (($input['confirm_low_participation'] ?? false) !== true || $note === '')) {
            throw new AyniException('low_participation', 422, (string) trans('surveys.low_participation', ['pct' => $pct, 'min' => $min]),
                [['field' => 'confirm_low_participation', 'rule' => 'required', 'message' => (string) trans('surveys.low_participation', ['pct' => $pct, 'min' => $min])]],
                ['participation_pct' => $pct, 'minimum_pct' => $min]);
        }
        DB::transaction(function () use ($s, $to, $pct, $note): void {
            DB::table('surveys')->where('id', $s->id)->update(['status' => $to, 'results_published_at' => now(), 'low_participation_note' => $note === '' ? null : mb_substr($note, 0, 2000)]);
            $this->audit->record('survey.results_published', 'survey', (string) $s->id, ['status' => $s->status], ['status' => $to, 'participation_pct' => $pct, 'note' => $note === '' ? null : $note]);
            $this->outbox->record(DomainEventTypes::SURVEY_RESULTS_PUBLISHED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'participation_pct' => $pct]);
        });

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function archive(string $id): array
    {
        $s = $this->find($id);
        $to = $this->machine->getNextState((string) $s->status, M::ARCHIVE);
        DB::transaction(function () use ($s, $to): void {
            DB::table('surveys')->where('id', $s->id)->update(['status' => $to, 'archived_at' => now()]);
            $this->audit->record('survey.archived', 'survey', (string) $s->id, ['status' => $s->status], ['status' => $to]);
            $this->outbox->record(DomainEventTypes::SURVEY_ARCHIVED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id]);
        });

        return $this->show($id);
    }

    // ── Distribución (ENC-3) ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Participación total y por unidad; los segmentos con menos invitados que el umbral se agrupan con su unidad
     * superior (en anónimas, para no exponer quién respondió en un área chica).
     *
     * @return array<string, mixed>
     */
    public function participation(string $id): array
    {
        $s = $this->find($id);
        [$invited, $responded] = $this->participationCounts($id);
        $rows = DB::table('survey_participations')->where('survey_id', $id)
            ->selectRaw('segment_org_unit_id as unit, count(*) as invited, count(*) filter (where has_responded) as responded')
            ->groupBy('segment_org_unit_id')->get();
        $k = Anonymity::threshold((int) $s->min_responses_per_segment);
        $counts = [];
        $resp = [];
        foreach ($rows as $r) {
            $key = $r->unit === null ? Anonymity::REST : (string) $r->unit;
            $counts[$key] = (int) $r->invited;
            $resp[$key] = (int) $r->responded;
        }
        $group = $s->is_anonymous ? Anonymity::rollUp($counts, $this->unitParents(), $k) : array_combine(array_keys($counts), array_keys($counts));
        $buckets = [];
        foreach ($group as $unit => $g) {
            $buckets[$g]['invited'] = ($buckets[$g]['invited'] ?? 0) + $counts[$unit];
            $buckets[$g]['responded'] = ($buckets[$g]['responded'] ?? 0) + $resp[$unit];
        }
        $names = $this->unitNames();
        $segments = [];
        foreach ($buckets as $g => $b) {
            $insufficient = $s->is_anonymous && $b['invited'] < $k;
            $segments[] = [
                'org_unit_id' => $g === Anonymity::REST ? null : $g,
                'name' => $g === Anonymity::REST ? (string) trans('surveys.results.rest') : ($names[$g] ?? (string) $g),
                'grouped' => $s->is_anonymous && count(array_filter($group, fn ($x) => $x === $g)) > 1 || ($s->is_anonymous && $g !== Anonymity::REST && ! isset($counts[$g])),
                'invited' => $insufficient ? null : $b['invited'],
                'responded' => $insufficient ? null : $b['responded'],
                'participation_pct' => $insufficient || $b['invited'] === 0 ? null : intdiv($b['responded'] * 1000, $b['invited']) / 10,
                'insufficient' => $insufficient,
            ];
        }
        usort($segments, fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return [
            'survey_id' => $id,
            'is_anonymous' => (bool) $s->is_anonymous,
            'invited' => $invited,
            'responded' => $responded,
            'participation_pct' => $invited === 0 ? 0 : intdiv($responded * 1000, $invited) / 10,
            'segments' => $segments,
        ];
    }

    /**
     * ENC-3 · Recordatorio manual a quienes no respondieron.
     *
     * @return array{survey_id: string, reminded: int}
     */
    public function remind(string $id): array
    {
        $s = $this->find($id);
        if ($s->status !== 'open') {
            throw new AyniException('survey_not_open', 409, (string) trans('surveys.not_open'));
        }

        return ['survey_id' => $id, 'reminded' => $this->sendReminders($s, true)];
    }

    /**
     * ENC-3 · Códigos para responder por enlace o en un kiosko (quien no tiene usuario ni correo).
     *
     * @return list<array{employment_id: string, employee_name: string, employee_code: string|null, has_user: bool, code: string, has_responded: bool}>
     */
    public function accessCodes(string $id): array
    {
        $s = $this->find($id);
        if (! in_array($s->status, ['open', 'scheduled'], true)) {
            throw new AyniException('survey_not_open', 409, (string) trans('surveys.not_open'));
        }
        $rows = DB::table('survey_participations as p')->join('employments as e', 'e.id', '=', 'p.employment_id')->join('people as pe', 'pe.id', '=', 'e.person_id')
            ->where('p.survey_id', $id)->orderBy('pe.paternal_surname')->orderBy('pe.first_names')
            ->get(['p.employment_id', 'p.access_code_enc', 'p.has_responded', 'e.employee_code', 'e.person_id', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname']);
        $withUser = DB::table('users')->whereIn('person_id', $rows->pluck('person_id')->all())->where('status', 'active')->pluck('person_id')->map(fn ($v): string => (string) $v)->all();
        $this->audit->record('survey.access_codes_viewed', 'survey', $id, null, ['count' => $rows->count()]);

        return array_values($rows->map(fn (\stdClass $r): array => [
            'employment_id' => (string) $r->employment_id,
            'employee_name' => trim($r->first_names.' '.$r->paternal_surname.' '.($r->maternal_surname ?? '')),
            'employee_code' => $r->employee_code,
            'has_user' => in_array((string) $r->person_id, $withUser, true),
            'code' => $r->access_code_enc === null ? '' : Crypt::decryptString((string) $r->access_code_enc),
            'has_responded' => (bool) $r->has_responded,
        ])->all());
    }

    /**
     * Invita a una relación laboral (lanzamiento o disparador automático). Idempotente por encuesta y persona.
     */
    public function invite(\stdClass $s, string $employmentId): bool
    {
        $segment = $this->segmentOf($employmentId);
        $code = $this->newCode();

        return DB::table('survey_participations')->insertOrIgnore([
            'tenant_id' => TenancyScope::requireTenant(), 'survey_id' => $s->id, 'employment_id' => $employmentId, 'invited_at' => now(), 'has_responded' => false,
            'access_code_hash' => self::codeHash($code), 'access_code_enc' => Crypt::encryptString($code),
        ] + $segment) > 0;
    }

    /**
     * Avisa a los invitados con usuario que aún no tienen aviso (invitación o recordatorio).
     *
     * @param  list<string>|null  $employments
     */
    public function notifyInvited(string $surveyId, string $category, ?array $employments = null): int
    {
        $s = $this->find($surveyId);
        $q = DB::table('survey_participations as p')->join('employments as e', 'e.id', '=', 'p.employment_id')->join('users as u', 'u.person_id', '=', 'e.person_id')
            ->where('p.survey_id', $surveyId)->where('p.has_responded', false)->where('u.status', 'active');
        if ($employments !== null) {
            $q->whereIn('p.employment_id', $employments);
        }
        $users = array_values(array_unique($q->pluck('u.id')->map(fn ($v): string => (string) $v)->all()));

        return $users === [] ? 0 : $this->notifier->notify($category, $users, ['survey' => (string) $s->title,
            'closes_on' => $s->closes_at === null ? '—' : CarbonImmutable::parse((string) $s->closes_at)->toDateString()], 'survey', $surveyId);
    }

    /**
     * Recordatorios a quienes no respondieron, cada N días y con un máximo por invitado.
     */
    public function sendReminders(\stdClass $s, bool $now): int
    {
        $legal = $s->legal_entity_id === null ? null : (string) $s->legal_entity_id;
        $every = (int) ($s->reminder_every_days ?? $this->parameters->value('encuestas.recordatorio_dias', $legal));
        $max = (int) $this->parameters->value('encuestas.recordatorios_maximos', $legal);
        $q = DB::table('survey_participations')->where('survey_id', $s->id)->where('has_responded', false)->where('reminders_sent', '<', $max);
        if (! $now) {
            $limit = now()->subDays(max(1, $every));
            $q->where(fn ($w) => $w->where('reminded_at', '<=', $limit)->orWhere(fn ($x) => $x->whereNull('reminded_at')->where('invited_at', '<=', $limit)));
        }
        $employments = array_values($q->pluck('employment_id')->map(fn ($v): string => (string) $v)->all());
        if ($employments === []) {
            return 0;
        }
        DB::table('survey_participations')->where('survey_id', $s->id)->whereIn('employment_id', $employments)
            ->update(['reminded_at' => now(), 'reminders_sent' => DB::raw('reminders_sent + 1')]);
        $this->notifyInvited((string) $s->id, 'surveys.reminder', $employments);

        return count($employments);
    }

    /**
     * @return array{0: int, 1: int} invitados y respondidos
     */
    public function participationCounts(string $surveyId): array
    {
        $r = DB::table('survey_participations')->where('survey_id', $surveyId)->selectRaw('count(*) as i, count(*) filter (where has_responded) as r')->first();

        return [(int) ($r->i ?? 0), (int) ($r->r ?? 0)];
    }

    /**
     * @return array<string, string|null>
     */
    public function unitParents(): array
    {
        return DB::table('org_units')->whereNull('deleted_at')->pluck('parent_id', 'id')->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    /**
     * @return array<string, string>
     */
    public function unitNames(): array
    {
        return DB::table('org_units')->pluck('name', 'id')->map(fn ($v): string => (string) $v)->all();
    }

    public static function codeHash(string $code): string
    {
        return hash('sha256', 'survey-access:'.strtoupper(trim($code)));
    }

    // ── Presentación ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $s, bool $full): array
    {
        $out = [
            'id' => (string) $s->id,
            'title' => (string) $s->title,
            'kind' => (string) $s->kind,
            'description' => $s->description,
            'is_anonymous' => (bool) $s->is_anonymous,
            'min_responses_per_segment' => (int) $s->min_responses_per_segment,
            'version' => (int) $s->version,
            'previous_version_id' => $s->previous_version_id,
            'survey_template_id' => $s->survey_template_id,
            'template_code' => $s->template_code,
            'dimensions' => $this->array($s->dimensions),
            'languages' => $this->array($s->languages) ?: ['es'],
            'opens_at' => $this->iso($s->opens_at),
            'closes_at' => $this->iso($s->closes_at),
            'reminder_every_days' => $s->reminder_every_days === null ? null : (int) $s->reminder_every_days,
            'min_participation_pct' => $s->min_participation_pct === null ? null : (string) $s->min_participation_pct,
            'delivery' => (string) $s->delivery,
            'trigger' => (string) $s->trigger,
            'trigger_day_offset' => $s->trigger_day_offset === null ? null : (int) $s->trigger_day_offset,
            'recurrence' => (string) $s->recurrence,
            'legal_entity_id' => $s->legal_entity_id,
            'status' => (string) $s->status,
            'launched_at' => $this->iso($s->launched_at),
            'closed_at' => $this->iso($s->closed_at),
            'results_published_at' => $this->iso($s->results_published_at),
            'archived_at' => $this->iso($s->archived_at),
            'low_participation_note' => $s->low_participation_note,
            'allowed_actions' => $this->machine->allowedActions((string) $s->status),
            'created_at' => $this->iso($s->created_at),
            'updated_at' => $this->iso($s->updated_at),
        ];
        [$invited, $responded] = $this->participationCounts((string) $s->id);
        $out['participation'] = ['invited' => $invited, 'responded' => $responded, 'participation_pct' => $invited === 0 ? 0 : intdiv($responded * 1000, $invited) / 10];
        if ($full) {
            $out['questions'] = $this->questions((string) $s->id);
            $out['audiences'] = array_values(DB::table('survey_audiences')->where('survey_id', $s->id)->orderBy('created_at')->get()
                ->map(fn (\stdClass $a): array => ['legal_entity_id' => $a->legal_entity_id, 'site_id' => $a->site_id, 'org_unit_id' => $a->org_unit_id,
                    'job_level_id' => $a->job_level_id, 'include_all' => (bool) $a->include_all])->all());
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentQuestion(\stdClass $q, ?string $language): array
    {
        $translations = json_decode((string) ($q->translations ?? 'null'), true);
        $tr = is_array($translations) && $language !== null && isset($translations[$language]) && is_array($translations[$language]) ? $translations[$language] : [];
        $options = json_decode((string) ($q->options ?? 'null'), true);

        return [
            'id' => (string) $q->id,
            'question_code' => $q->question_code,
            'section' => $q->section,
            'text' => (string) ($tr['text'] ?? $q->text),
            'kind' => (string) $q->kind,
            'dimension' => $q->dimension,
            'options' => is_array($tr['options'] ?? null) ? $tr['options'] : $options,
            'scale_min' => $q->scale_min === null ? null : (int) $q->scale_min,
            'scale_max' => $q->scale_max === null ? null : (int) $q->scale_max,
            'is_required' => (bool) $q->is_required,
            'translations' => $translations,
            'logic' => json_decode((string) ($q->logic ?? 'null'), true),
            'sort_order' => (int) $q->sort_order,
        ];
    }

    // ── Validación ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function surveyInput(array $in, ?\stdClass $current): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw SurveyAccess::invalid('title', (string) trans('surveys.validation.title_required'));
        }
        $kind = (string) ($in['kind'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            throw SurveyAccess::invalid('kind', (string) trans('surveys.validation.kind_invalid'));
        }
        $anonymous = $in['is_anonymous'] ?? true;
        if (! is_bool($anonymous)) {
            throw SurveyAccess::invalid('is_anonymous', (string) trans('surveys.validation.boolean'));
        }
        $legal = $in['legal_entity_id'] ?? null;
        if ($legal !== null && (! SurveyAccess::isUuid($legal) || ! DB::table('legal_entities')->where('id', $legal)->exists())) {
            throw SurveyAccess::invalid('legal_entity_id', (string) trans('surveys.validation.reference_invalid'));
        }
        $orgMin = (int) ($this->parameters->value('encuestas.umbral_anonimato', is_string($legal) ? $legal : null) ?? Anonymity::PLATFORM_MINIMUM);
        $min = $in['min_responses_per_segment'] ?? ($current === null ? max($orgMin, Anonymity::PLATFORM_MINIMUM) : null);
        if (! is_int($min) && ! (is_numeric($min) && (string) (int) $min === (string) $min)) {
            throw SurveyAccess::invalid('min_responses_per_segment', (string) trans('surveys.validation.threshold_min', ['min' => Anonymity::PLATFORM_MINIMUM]));
        }
        if ((int) $min < Anonymity::PLATFORM_MINIMUM || (int) $min > 100) {
            throw SurveyAccess::invalid('min_responses_per_segment', (string) trans('surveys.validation.threshold_min', ['min' => Anonymity::PLATFORM_MINIMUM]));
        }
        $languages = $in['languages'] ?? ['es'];
        if (is_string($languages)) {
            $languages = $this->array($languages);
        }
        if (! is_array($languages) || $languages === [] || array_diff($languages, SurveyTemplateCatalog::LANGUAGES) !== []) {
            throw SurveyAccess::invalid('languages', (string) trans('surveys.validation.languages'));
        }
        $opens = isset($in['opens_at']) ? $this->dateTime($in['opens_at'], 'opens_at') : null;
        $closes = isset($in['closes_at']) ? $this->dateTime($in['closes_at'], 'closes_at') : null;
        if ($opens !== null && $closes !== null && $closes->lessThanOrEqualTo($opens)) {
            throw SurveyAccess::invalid('closes_at', (string) trans('surveys.validation.dates'));
        }
        $reminder = $in['reminder_every_days'] ?? null;
        if ($reminder !== null && (! is_int($reminder) || $reminder < 1 || $reminder > 30)) {
            throw SurveyAccess::invalid('reminder_every_days', (string) trans('surveys.validation.reminder'));
        }
        $minPart = $in['min_participation_pct'] ?? null;
        if ($minPart !== null && (! is_numeric($minPart) || (float) $minPart < 0 || (float) $minPart > 100)) {
            throw SurveyAccess::invalid('min_participation_pct', (string) trans('surveys.validation.percentage'));
        }
        $delivery = (string) ($in['delivery'] ?? 'manual');
        $trigger = (string) ($in['trigger'] ?? 'none');
        if (! in_array($delivery, ['manual', 'automatic'], true) || ! in_array($trigger, ['none', 'hire_milestone', 'exit'], true)
            || ($trigger !== 'none') !== ($delivery === 'automatic')) {
            throw SurveyAccess::invalid('trigger', (string) trans('surveys.validation.trigger'));
        }
        $offset = $in['trigger_day_offset'] ?? null;
        if ($trigger === 'hire_milestone' && (! is_int($offset) || $offset < 1 || $offset > 730)) {
            throw SurveyAccess::invalid('trigger_day_offset', (string) trans('surveys.validation.trigger_offset'));
        }
        $recurrence = (string) ($in['recurrence'] ?? 'none');
        if (! in_array($recurrence, ['none', 'weekly', 'monthly', 'quarterly'], true) || ($recurrence !== 'none' && $delivery === 'automatic')) {
            throw SurveyAccess::invalid('recurrence', (string) trans('surveys.validation.recurrence'));
        }
        if ($current !== null && (bool) $current->is_anonymous !== $anonymous && $current->status !== 'draft') {
            throw new AyniException('anonymity_locked', 409, (string) trans('surveys.anonymity_locked'));
        }

        return [
            'title' => $title,
            'kind' => $kind,
            'description' => isset($in['description']) ? mb_substr((string) $in['description'], 0, 4000) : null,
            'is_anonymous' => $anonymous,
            'min_responses_per_segment' => (int) $min,
            'languages' => $this->pgArray(array_values(array_unique($languages))),
            'opens_at' => $opens?->toDateTimeString(),
            'closes_at' => $closes?->toDateTimeString(),
            'reminder_every_days' => $reminder,
            'min_participation_pct' => $minPart === null ? null : (string) $minPart,
            'delivery' => $delivery,
            'trigger' => $trigger,
            'trigger_day_offset' => $trigger === 'hire_milestone' ? $offset : null,
            'recurrence' => $recurrence,
            'legal_entity_id' => $legal,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validateQuestions(mixed $questions, string $kind): array
    {
        if ($questions === null) {
            return [];
        }
        if (! is_array($questions) || ! array_is_list($questions) || count($questions) > 200) {
            throw SurveyAccess::invalid('questions', (string) trans('surveys.validation.questions_invalid'));
        }
        $out = [];
        $codes = [];
        foreach ($questions as $i => $q) {
            $path = "questions.{$i}";
            if (! is_array($q)) {
                throw SurveyAccess::invalid($path, (string) trans('surveys.validation.questions_invalid'));
            }
            $qkind = (string) ($q['kind'] ?? '');
            $text = trim((string) ($q['text'] ?? ''));
            if (! in_array($qkind, self::QUESTION_KINDS, true)) {
                throw SurveyAccess::invalid("{$path}.kind", (string) trans('surveys.validation.question_kind'));
            }
            if ($text === '' || mb_strlen($text) > 1000) {
                throw SurveyAccess::invalid("{$path}.text", (string) trans('surveys.validation.question_text'));
            }
            $code = isset($q['question_code']) && is_string($q['question_code']) && preg_match('/^[a-z0-9_]{1,60}$/', $q['question_code']) === 1 ? $q['question_code'] : 'q'.($i + 1);
            if (isset($codes[$code])) {
                throw SurveyAccess::invalid("{$path}.question_code", (string) trans('surveys.validation.question_code'));
            }
            $codes[$code] = $qkind;
            [$min, $max] = match ($qkind) {
                'enps' => [0, 10],
                'scale', 'matrix' => [(int) ($q['scale_min'] ?? 1), (int) ($q['scale_max'] ?? 5)],
                default => [null, null],
            };
            if ($min !== null && ($min < 0 || $max > 10 || $max - $min < 1)) {
                throw SurveyAccess::invalid("{$path}.scale_max", (string) trans('surveys.validation.scale'));
            }
            $options = $q['options'] ?? null;
            if (in_array($qkind, ['single_choice', 'multiple_choice', 'matrix'], true)) {
                $options = $this->options($options, "{$path}.options");
            } else {
                $options = null;
            }
            $logic = $q['logic'] ?? null;
            if ($logic !== null) {
                $ref = is_array($logic) ? ($logic['question_code'] ?? null) : null;
                $values = is_array($logic) ? ($logic['in'] ?? null) : null;
                if (! is_string($ref) || ! isset($codes[$ref]) || $ref === $code || ! is_array($values) || $values === [] || count($values) > 20) {
                    throw SurveyAccess::invalid("{$path}.logic", (string) trans('surveys.validation.logic'));
                }
                $logic = ['question_code' => $ref, 'in' => array_values(array_map('strval', $values))];
            }
            $translations = $q['translations'] ?? null;
            if ($translations !== null) {
                if (! is_array($translations) || array_diff(array_keys($translations), SurveyTemplateCatalog::LANGUAGES) !== []) {
                    throw SurveyAccess::invalid("{$path}.translations", (string) trans('surveys.validation.languages'));
                }
                foreach ($translations as $lang => $tr) {
                    if (! is_array($tr) || ! is_string($tr['text'] ?? null) || trim($tr['text']) === '' || mb_strlen($tr['text']) > 1000) {
                        throw SurveyAccess::invalid("{$path}.translations.{$lang}", (string) trans('surveys.validation.question_text'));
                    }
                }
            }
            $required = $q['is_required'] ?? ($qkind !== 'text');
            $out[] = [
                'question_code' => $code,
                'section' => isset($q['section']) ? mb_substr((string) $q['section'], 0, 200) : null,
                'text' => $text,
                'kind' => $qkind,
                'dimension' => isset($q['dimension']) && is_string($q['dimension']) && $q['dimension'] !== '' ? mb_substr($q['dimension'], 0, 60) : ($qkind === 'enps' ? 'enps' : null),
                'options' => $options,
                'scale_min' => $min,
                'scale_max' => $max,
                'is_required' => (bool) $required,
                'translations' => $translations,
                'logic' => $logic,
                'sort_order' => $i,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function options(mixed $options, string $path): array
    {
        if (! is_array($options) || ! array_is_list($options) || count($options) < 2 || count($options) > 30) {
            throw SurveyAccess::invalid($path, (string) trans('surveys.validation.options'));
        }
        $out = [];
        foreach ($options as $o) {
            $value = is_array($o) ? ($o['value'] ?? null) : $o;
            $label = is_array($o) ? ($o['label'] ?? $value) : $o;
            if (! is_string($value) || trim($value) === '' || ! is_string($label) || trim($label) === '') {
                throw SurveyAccess::invalid($path, (string) trans('surveys.validation.options'));
            }
            $out[] = ['value' => mb_substr(trim($value), 0, 100), 'label' => mb_substr(trim($label), 0, 300)];
        }
        if (count(array_unique(array_column($out, 'value'))) !== count($out)) {
            throw SurveyAccess::invalid($path, (string) trans('surveys.validation.options'));
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validateAudiences(mixed $audiences): array
    {
        if ($audiences === null) {
            return [];
        }
        if (! is_array($audiences) || ! array_is_list($audiences) || count($audiences) > 100) {
            throw SurveyAccess::invalid('audiences', (string) trans('surveys.validation.audiences'));
        }
        $out = [];
        foreach ($audiences as $i => $a) {
            if (! is_array($a)) {
                throw SurveyAccess::invalid("audiences.{$i}", (string) trans('surveys.validation.audiences'));
            }
            $row = ['include_all' => ($a['include_all'] ?? false) === true];
            foreach (['legal_entity_id' => 'legal_entities', 'site_id' => 'sites', 'org_unit_id' => 'org_units', 'job_level_id' => 'job_levels'] as $field => $table) {
                $v = $a[$field] ?? null;
                if ($v !== null && (! SurveyAccess::isUuid($v) || ! DB::table($table)->where('id', $v)->exists())) {
                    throw SurveyAccess::invalid("audiences.{$i}.{$field}", (string) trans('surveys.validation.reference_invalid'));
                }
                $row[$field] = $v;
            }
            if (! $row['include_all'] && $row['legal_entity_id'] === null && $row['site_id'] === null && $row['org_unit_id'] === null && $row['job_level_id'] === null) {
                throw SurveyAccess::invalid("audiences.{$i}", (string) trans('surveys.validation.audiences'));
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @return list<string>
     */
    private function dimensions(mixed $declared, array $questions): array
    {
        $dims = is_array($declared) ? array_values(array_filter(array_map(fn ($d): string => mb_substr((string) $d, 0, 60), $declared), fn (string $d): bool => $d !== '')) : [];
        foreach ($questions as $q) {
            $d = $q['dimension'] ?? null;
            if (is_string($d) && $d !== '' && ! in_array($d, $dims, true) && ! in_array($q['kind'] ?? '', ['text', 'enps'], true)) {
                $dims[] = $d;
            }
        }

        return array_values(array_unique($dims));
    }

    private function assertReady(\stdClass $s): void
    {
        if (! DB::table('survey_questions')->where('survey_id', $s->id)->whereNull('deleted_at')->exists()) {
            throw SurveyAccess::invalid('questions', (string) trans('surveys.validation.questions_required'));
        }
        if ($s->delivery !== 'automatic' && ! DB::table('survey_audiences')->where('survey_id', $s->id)->exists()) {
            throw SurveyAccess::invalid('audiences', (string) trans('surveys.validation.population_empty'));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     */
    private function replaceQuestions(string $surveyId, array $questions): void
    {
        DB::table('survey_questions')->where('survey_id', $surveyId)->delete();
        $tenant = TenancyScope::requireTenant();
        foreach ($questions as $i => $q) {
            DB::table('survey_questions')->insert(['tenant_id' => $tenant, 'survey_id' => $surveyId, 'question_code' => $q['question_code'] ?? 'q'.($i + 1),
                'section' => $q['section'] ?? null, 'text' => (string) $q['text'], 'kind' => (string) $q['kind'], 'dimension' => $q['dimension'] ?? null,
                'options' => isset($q['options']) ? json_encode($q['options'], JSON_THROW_ON_ERROR) : null,
                'scale_min' => $q['scale_min'] ?? null, 'scale_max' => $q['scale_max'] ?? null, 'is_required' => (bool) ($q['is_required'] ?? true),
                'translations' => isset($q['translations']) ? json_encode($q['translations'], JSON_THROW_ON_ERROR) : null,
                'logic' => isset($q['logic']) ? json_encode($q['logic'], JSON_THROW_ON_ERROR) : null, 'sort_order' => $i]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $audiences
     */
    private function replaceAudiences(string $surveyId, array $audiences): void
    {
        DB::table('survey_audiences')->where('survey_id', $surveyId)->delete();
        $tenant = TenancyScope::requireTenant();
        foreach ($audiences as $a) {
            DB::table('survey_audiences')->insert(['tenant_id' => $tenant, 'survey_id' => $surveyId, 'legal_entity_id' => $a['legal_entity_id'] ?? null,
                'site_id' => $a['site_id'] ?? null, 'org_unit_id' => $a['org_unit_id'] ?? null, 'job_level_id' => $a['job_level_id'] ?? null,
                'include_all' => (bool) ($a['include_all'] ?? false)]);
        }
    }

    /**
     * Relaciones laborales activas de los segmentos invitados (la unidad incluye sus subunidades).
     *
     * @return list<string>
     */
    private function population(\stdClass $s): array
    {
        $today = LocalDate::string();
        $ids = [];
        foreach (DB::table('survey_audiences')->where('survey_id', $s->id)->get() as $a) {
            $q = DB::table('employments as e')
                ->join('employment_assignments as a', fn ($j) => $j->on('a.employment_id', '=', 'e.id')->where('a.valid_from', '<=', $today)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today))->whereNull('a.deleted_at'))
                ->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')
                ->where('e.status', 'active')->whereNull('e.deleted_at');
            if ($s->legal_entity_id !== null) {
                $q->where('e.legal_entity_id', $s->legal_entity_id);
            }
            if (! $a->include_all) {
                if ($a->legal_entity_id !== null) {
                    $q->where('e.legal_entity_id', $a->legal_entity_id);
                }
                if ($a->site_id !== null) {
                    $q->where('a.site_id', $a->site_id);
                }
                if ($a->org_unit_id !== null) {
                    $q->whereIn('a.org_unit_id', $this->access->withDescendants((string) $a->org_unit_id));
                }
                if ($a->job_level_id !== null) {
                    $q->where('jp.job_level_id', $a->job_level_id);
                }
            }
            foreach ($q->distinct()->pluck('e.id') as $id) {
                $ids[(string) $id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Segmento de la persona al momento de invitarla: queda fijado para toda la encuesta.
     *
     * @return array<string, mixed>
     */
    private function segmentOf(string $employmentId): array
    {
        $today = LocalDate::string();
        $r = DB::table('employments as e')
            ->leftJoin('employment_assignments as a', fn ($j) => $j->on('a.employment_id', '=', 'e.id')->where('a.valid_from', '<=', $today)
                ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today))->whereNull('a.deleted_at'))
            ->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')
            ->where('e.id', $employmentId)->first(['e.legal_entity_id', 'e.hire_date', 'a.site_id', 'a.org_unit_id', 'jp.job_level_id']);
        $years = $r?->hire_date === null ? null : CarbonImmutable::parse((string) $r->hire_date)->diffInYears(CarbonImmutable::parse($today));

        return [
            'segment_legal_entity_id' => $r?->legal_entity_id,
            'segment_site_id' => $r?->site_id,
            'segment_org_unit_id' => $r?->org_unit_id,
            'segment_job_level_id' => $r?->job_level_id,
            'tenure_band' => $years === null ? null : match (true) {
                $years < 1 => 'lt_1',
                $years < 3 => '1_3',
                $years < 5 => '3_5',
                default => '5_plus',
            },
        ];
    }

    private function newCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::table('survey_participations')->where('access_code_hash', self::codeHash($code))->exists());

        return $code;
    }

    private function dateTime(mixed $v, string $field): CarbonImmutable
    {
        if (! is_string($v) || $v === '') {
            throw SurveyAccess::invalid($field, (string) trans('surveys.validation.datetime'));
        }
        try {
            return CarbonImmutable::parse($v);
        } catch (\Throwable) {
            throw SurveyAccess::invalid($field, (string) trans('surveys.validation.datetime'));
        }
    }

    private function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }

    /**
     * Arreglo de texto de Postgres ({a,b}) a lista.
     *
     * @return list<string>
     */
    public function array(mixed $v): array
    {
        if ($v === null || $v === '' || $v === '{}') {
            return [];
        }
        if (is_array($v)) {
            return array_values(array_map(fn (mixed $x): string => is_scalar($x) ? (string) $x : '', $v));
        }
        $inner = trim((string) $v, '{}');

        return $inner === '' ? [] : array_map(fn (?string $x): string => trim((string) $x, '"'), str_getcsv($inner));
    }

    /**
     * @param  list<string>  $values
     */
    private function pgArray(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        return '{'.implode(',', array_map(fn (string $x): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $x).'"', $values)).'}';
    }
}
