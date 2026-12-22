<?php

namespace App\Modules\Surveys\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ENC-3 · ENC-4 · Responder una encuesta: desde el portal (con sesión) o por código de acceso (enlace o kiosko).
 *
 *  - RN-ENC-05 · Cada invitado responde una sola vez: la participación se marca dentro de la misma transacción con
 *    bloqueo de fila; en modo anónimo el código o la sesión sirven solo para saber si ya respondió y no se guardan en
 *    la respuesta.
 *  - RN-ENC-01 · En una encuesta anónima la respuesta guarda solo el segmento fijado al lanzar y la fecha (sin hora);
 *    su identificador y los de sus valores son aleatorios (v4, sin marca de tiempo). No se escribe la identidad, la
 *    dirección IP ni el dispositivo; no se audita la respuesta y el evento no lleva ni la persona ni la respuesta.
 *  - En una encuesta no anónima se registra la identidad aparte (survey_response_identities; un disparador de la
 *    base impide hacerlo si la encuesta es anónima).
 *  - Lógica de salto: una pregunta cuya condición no se cumple no se exige y su valor se descarta.
 */
final class SurveyResponses
{
    public function __construct(
        private readonly Surveys $surveys,
        private readonly SurveyAccess $access,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Encuestas abiertas a las que fui invitado.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);
        if ($own === []) {
            return [];
        }

        return array_values(DB::table('survey_participations as p')->join('surveys as s', 's.id', '=', 'p.survey_id')
            ->whereIn('p.employment_id', $own)->where('s.status', 'open')->whereNull('s.deleted_at')
            ->orderBy('s.closes_at')->get(['s.id', 's.title', 's.kind', 's.is_anonymous', 's.closes_at', 'p.has_responded'])
            ->map(fn (\stdClass $r): array => ['id' => (string) $r->id, 'title' => (string) $r->title, 'kind' => (string) $r->kind,
                'is_anonymous' => (bool) $r->is_anonymous, 'closes_at' => $r->closes_at === null ? null : now()->parse((string) $r->closes_at)->toIso8601String(),
                'has_responded' => (bool) $r->has_responded])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function myForm(string $surveyId, string $userId, ?string $language): array
    {
        [$s, $p] = $this->ownParticipation($surveyId, $userId);

        return $this->surveys->form($s, $this->language($language)) + ['has_responded' => (bool) $p->has_responded];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function respond(string $surveyId, string $userId, array $input): array
    {
        [$s, $p] = $this->ownParticipation($surveyId, $userId);

        return $this->submit($s, (string) $p->id, $input);
    }

    /**
     * Encuesta por código de acceso (enlace o kiosko), sin sesión.
     *
     * @return array<string, mixed>
     */
    public function formByCode(string $code, ?string $language): array
    {
        [$s, $p] = $this->byCode($code);

        return $this->surveys->form($s, $this->language($language)) + ['has_responded' => (bool) $p->has_responded];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function respondByCode(string $code, array $input): array
    {
        [$s, $p] = $this->byCode($code);

        return $this->submit($s, (string) $p->id, $input);
    }

    /**
     * @return array{0: \stdClass, 1: \stdClass}
     */
    private function ownParticipation(string $surveyId, string $userId): array
    {
        if (! SurveyAccess::isUuid($surveyId)) {
            throw SurveyAccess::notFound();
        }
        $own = $this->access->ownEmployments($userId);
        $p = $own === [] ? null : DB::table('survey_participations')->where('survey_id', $surveyId)->whereIn('employment_id', $own)->first();
        $s = $p === null ? null : DB::table('surveys')->where('id', $surveyId)->whereNull('deleted_at')->first();
        if ($p === null || $s === null) {
            throw SurveyAccess::notFound();
        }
        if ($s->status !== 'open') {
            throw new AyniException('survey_not_open', 409, (string) trans('surveys.not_open'));
        }

        return [$s, $p];
    }

    /**
     * @return array{0: \stdClass, 1: \stdClass}
     */
    private function byCode(string $code): array
    {
        $p = preg_match('/^[A-Za-z0-9]{6,12}$/', $code) === 1 ? DB::table('survey_participations')->where('access_code_hash', Surveys::codeHash($code))->first() : null;
        $s = $p === null ? null : DB::table('surveys')->where('id', $p->survey_id)->whereNull('deleted_at')->first();
        if ($p === null || $s === null || ! in_array($s->status, ['open'], true)) {
            throw new AyniException('not_found', 404, (string) trans('surveys.code_invalid'));
        }

        return [$s, $p];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function submit(\stdClass $s, string $participationId, array $input): array
    {
        $answers = $this->validate($s, $input['answers'] ?? null);

        DB::transaction(function () use ($s, $participationId, $answers): void {
            $p = DB::table('survey_participations')->where('id', $participationId)->lockForUpdate()->first();
            if ($p === null) {
                throw SurveyAccess::notFound();
            }
            if ($p->has_responded) {
                throw new AyniException('already_responded', 409, (string) trans('surveys.already_responded'));
            }
            DB::table('survey_participations')->where('id', $participationId)->update(['has_responded' => true]);
            $tenant = TenancyScope::requireTenant();
            // RN-ENC-01 · Identificador aleatorio y fecha sin hora: nada que permita cruzarla con la participación.
            $responseId = (string) Str::uuid();
            DB::table('survey_responses')->insert(['id' => $responseId, 'tenant_id' => $tenant, 'survey_id' => $s->id,
                'segment_legal_entity_id' => $p->segment_legal_entity_id, 'segment_site_id' => $p->segment_site_id, 'segment_org_unit_id' => $p->segment_org_unit_id,
                'segment_job_level_id' => $p->segment_job_level_id, 'tenure_band' => $p->tenure_band, 'submitted_on' => LocalDate::string()]);
            foreach ($answers as $a) {
                DB::table('survey_answers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'survey_response_id' => $responseId] + $a);
            }
            if (! $s->is_anonymous) {
                DB::table('survey_response_identities')->insert(['tenant_id' => $tenant, 'survey_response_id' => $responseId, 'employment_id' => $p->employment_id]);
            }
            $this->outbox->record(DomainEventTypes::SURVEY_RESPONSE_SUBMITTED, 'survey', (string) $s->id, ['survey_id' => (string) $s->id, 'is_anonymous' => (bool) $s->is_anonymous]);
        });

        return ['survey_id' => (string) $s->id, 'submitted' => true, 'is_anonymous' => (bool) $s->is_anonymous];
    }

    /**
     * @return list<array{survey_question_id: string, value_numeric: string|null, value_text: string|null, value_options: string|null}>
     */
    private function validate(\stdClass $s, mixed $answers): array
    {
        if (! is_array($answers)) {
            throw SurveyAccess::invalid('answers', (string) trans('surveys.validation.answers_required'));
        }
        $questions = DB::table('survey_questions')->where('survey_id', $s->id)->whereNull('deleted_at')->orderBy('sort_order')->get();
        $byCode = [];
        foreach ($answers as $key => $value) {
            $byCode[(string) $key] = $value;
        }
        $given = [];
        $out = [];
        foreach ($questions as $q) {
            $code = (string) $q->question_code;
            $logic = json_decode((string) ($q->logic ?? 'null'), true);
            if (is_array($logic)) {
                $ref = $given[(string) $logic['question_code']] ?? null;
                $refValues = is_array($ref) ? array_map('strval', $ref) : ($ref === null ? [] : [(string) $ref]);
                if (array_intersect($refValues, (array) $logic['in']) === []) {
                    continue;
                }
            }
            $value = $byCode[$code] ?? $byCode[(string) $q->id] ?? null;
            if ($value === null || $value === '' || $value === []) {
                if ($q->is_required) {
                    throw SurveyAccess::invalid("answers.{$code}", (string) trans('surveys.validation.answer_required'));
                }

                continue;
            }
            $field = "answers.{$code}";
            $options = array_column(json_decode((string) ($q->options ?? '[]'), true) ?: [], 'value');
            $row = ['survey_question_id' => (string) $q->id, 'value_numeric' => null, 'value_text' => null, 'value_options' => null];
            switch ($q->kind) {
                case 'scale':
                case 'enps':
                    if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_scale'));
                    }
                    if ((int) $value < (int) $q->scale_min || (int) $value > (int) $q->scale_max) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_scale'));
                    }
                    $row['value_numeric'] = (string) (int) $value;
                    break;
                case 'single_choice':
                    if (! is_string($value) || ! in_array($value, $options, true)) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_option'));
                    }
                    $row['value_options'] = json_encode([$value], JSON_THROW_ON_ERROR);
                    break;
                case 'multiple_choice':
                    if (! is_array($value) || ! array_is_list($value) || array_diff($value, $options) !== []) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_option'));
                    }
                    $row['value_options'] = json_encode(array_values(array_unique(array_map('strval', $value))), JSON_THROW_ON_ERROR);
                    break;
                case 'matrix':
                    // Una fila por opción, cada una con un valor de la escala.
                    if (! is_array($value) || array_diff(array_keys($value), $options) !== []) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_option'));
                    }
                    foreach ($value as $v) {
                        if (! is_int($v) || $v < (int) $q->scale_min || $v > (int) $q->scale_max) {
                            throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_scale'));
                        }
                    }
                    $row['value_options'] = json_encode($value, JSON_THROW_ON_ERROR);
                    $row['value_numeric'] = bcdiv((string) array_sum($value), (string) count($value), 2);
                    break;
                default:
                    if (! is_string($value) || mb_strlen($value) > 4000) {
                        throw SurveyAccess::invalid($field, (string) trans('surveys.validation.answer_text'));
                    }
                    $row['value_text'] = trim($value);
            }
            $given[$code] = $q->kind === 'single_choice' ? [$value] : $value;
            $out[] = $row;
        }
        if ($out === []) {
            throw SurveyAccess::invalid('answers', (string) trans('surveys.validation.answers_required'));
        }

        return $out;
    }

    private function language(?string $language): ?string
    {
        return in_array($language, SurveyTemplateCatalog::LANGUAGES, true) ? $language : null;
    }
}
