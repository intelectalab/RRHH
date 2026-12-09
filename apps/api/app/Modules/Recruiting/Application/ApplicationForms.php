<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-4 · Formulario de postulación configurable por vacante (si la vacante no tiene uno, el del portal; si tampoco,
 * el de fábrica): qué datos se piden (teléfono, documento, ubicación, CV, pretensión salarial, fuente, ajustes
 * razonables) y preguntas filtro.
 *
 * - Las preguntas filtro pueden marcar la postulación «para revisión» con la regla que define el reclutador; nunca la
 *   descartan ni la avanzan solas (C-08, RN-ATS-07). La regla no se publica en el portal.
 * - RN-ATS-11: los ajustes razonables (discapacidad) son siempre opcionales, con su finalidad explícita.
 * - RN-ATS-03: el aviso de privacidad (finalidad, plazo de conservación, derechos) se acepta antes de enviar; su
 *   versión y su huella quedan en el consentimiento.
 * - Protección contra envíos automáticos: un token del formulario firmado con la hora en que se abrió (no se acepta
 *   un envío inmediato ni uno viejo) y un campo trampa invisible; además el límite de solicitudes por IP de la ruta.
 */
final class ApplicationForms
{
    public const FIELDS = ['phone', 'document', 'location', 'cv', 'salary_expectation', 'source', 'accommodation'];

    public const MODES = ['required', 'optional', 'hidden'];

    public const QUESTION_TYPES = ['yes_no', 'choice', 'number', 'text'];

    public const PRIVACY_VERSION = 'ats-privacy-2026-12';

    /** Segundos mínimos entre abrir y enviar el formulario (debajo de esto, envío automático). */
    private const MIN_SECONDS = 3;

    /** Vigencia del token del formulario (segundos). */
    private const MAX_SECONDS = 7200;

    public function __construct(private readonly ParameterResolver $parameters) {}

    /**
     * @return array{fields: array<string, string>, questions: list<array<string, mixed>>}
     */
    public static function defaults(): array
    {
        return ['fields' => ['phone' => 'optional', 'document' => 'optional', 'location' => 'optional', 'cv' => 'required',
            'salary_expectation' => 'optional', 'source' => 'optional', 'accommodation' => 'optional'], 'questions' => []];
    }

    /**
     * Formulario efectivo de una vacante.
     *
     * @return array{fields: array<string, string>, questions: list<array<string, mixed>>}
     */
    public function forRequisition(\stdClass $r): array
    {
        $raw = $r->application_form ?? null;
        if ($raw === null) {
            $raw = DB::table('career_sites')->whereNull('deleted_at')->whereNull('legal_entity_id')->value('application_form');
        }
        $form = self::defaults();
        $decoded = $raw === null ? null : json_decode((string) $raw, true);
        if (is_array($decoded)) {
            $form['fields'] = array_merge($form['fields'], array_intersect_key((array) ($decoded['fields'] ?? []), $form['fields']));
            $form['questions'] = array_values(array_filter((array) ($decoded['questions'] ?? []), 'is_array'));
        }

        return $form;
    }

    /**
     * Valida la configuración que guarda el reclutador. Devuelve el JSON a guardar.
     */
    public function validateConfig(mixed $form): string
    {
        $errors = [];
        if (! is_array($form)) {
            throw ValidationException::withMessages(['application_form' => [(string) trans('recruiting.forms.invalid')]]);
        }
        $fields = $form['fields'] ?? [];
        if (! is_array($fields) || array_diff(array_keys($fields), self::FIELDS) !== [] || array_diff(array_values($fields), self::MODES) !== []) {
            $errors['application_form.fields'] = [(string) trans('recruiting.forms.invalid_fields')];
        } elseif (($fields['accommodation'] ?? 'optional') === 'required') {
            // RN-ATS-11 · Un dato sensible nunca es obligatorio.
            $errors['application_form.fields'] = [(string) trans('recruiting.forms.accommodation_optional')];
        }
        $questions = $form['questions'] ?? [];
        if (! is_array($questions) || ! array_is_list($questions) || count($questions) > 20) {
            $errors['application_form.questions'] = [(string) trans('recruiting.forms.invalid_questions')];
            $questions = [];
        }
        $clean = [];
        $ids = [];
        foreach ($questions as $i => $q) {
            $text = is_array($q) && is_string($q['text'] ?? null) ? trim((string) $q['text']) : '';
            $type = is_array($q) ? ($q['type'] ?? null) : null;
            $id = is_array($q) && is_string($q['id'] ?? null) && preg_match('/^[a-z0-9_]{1,30}$/', (string) $q['id']) === 1 ? (string) $q['id'] : 'q'.($i + 1);
            $options = is_array($q) && is_array($q['options'] ?? null) ? array_values(array_filter($q['options'], fn ($o) => is_string($o) && trim($o) !== '')) : [];
            if ($text === '' || mb_strlen($text) > 300 || ! in_array($type, self::QUESTION_TYPES, true) || ($type === 'choice' && count($options) < 2) || in_array($id, $ids, true)) {
                $errors["application_form.questions.{$i}"] = [(string) trans('recruiting.forms.invalid_question')];

                continue;
            }
            $ids[] = $id;
            $rule = is_array($q['review_if'] ?? null) ? $q['review_if'] : null;
            if ($rule !== null && (! in_array($rule['op'] ?? null, ['equals', 'not_equals', 'lt', 'gt', 'in'], true) || ! array_key_exists('value', $rule)
                || (in_array($rule['op'], ['lt', 'gt'], true) && ($type !== 'number' || ! is_numeric($rule['value']))))) {
                $errors["application_form.questions.{$i}.review_if"] = [(string) trans('recruiting.forms.invalid_rule')];

                continue;
            }
            $clean[] = ['id' => $id, 'text' => $text, 'type' => $type, 'options' => $options, 'required' => (bool) ($q['required'] ?? false),
                'review_if' => $rule === null ? null : ['op' => $rule['op'], 'value' => $rule['value']]];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return (string) json_encode(['fields' => array_merge(self::defaults()['fields'], is_array($fields) ? $fields : []), 'questions' => $clean]);
    }

    /**
     * Lo que ve el candidato: campos, preguntas (sin la regla de revisión), aviso de privacidad y token del formulario.
     *
     * @return array<string, mixed>
     */
    public function publicView(\stdClass $r, string $slug): array
    {
        $form = $this->forRequisition($r);

        return ['fields' => $form['fields'],
            'questions' => array_map(fn ($q) => ['id' => $q['id'], 'text' => $q['text'], 'type' => $q['type'], 'options' => $q['options'] ?? [],
                'required' => (bool) ($q['required'] ?? false)], $form['questions']),
            'privacy' => $this->privacyNotice(),
            'form_token' => Crypt::encryptString((string) json_encode(['t' => now()->getTimestamp(), 's' => $slug]))];
    }

    /**
     * @return array{version: string, text: string, retention_months: int}
     */
    public function privacyNotice(): array
    {
        $months = $this->parameters->value('reclutamiento.retencion_candidatos_meses');
        $months = is_numeric($months) ? (int) $months : 0;
        $company = (string) (DB::table('current_tenant')->value('name') ?? '');

        return ['version' => self::PRIVACY_VERSION, 'retention_months' => $months,
            'text' => (string) trans('recruiting.privacy.notice', ['company' => $company, 'months' => $months])];
    }

    /**
     * Rechaza los envíos automáticos (campo trampa con contenido, token ausente, ajeno, inmediato o vencido).
     */
    public function assertHuman(mixed $token, mixed $honeypot, string $slug): void
    {
        $ok = false;
        if (($honeypot === null || $honeypot === '') && is_string($token) && $token !== '') {
            try {
                $data = json_decode(Crypt::decryptString($token), true);
                $age = is_array($data) ? now()->getTimestamp() - (int) ($data['t'] ?? 0) : -1;
                $ok = is_array($data) && ($data['s'] ?? null) === $slug && $age >= self::MIN_SECONDS && $age <= self::MAX_SECONDS;
            } catch (\Throwable) {
                $ok = false;
            }
        }
        if (! $ok) {
            throw new AyniException('automated_submission', 422, (string) trans('recruiting.applications.automated'));
        }
    }

    /**
     * Valida las respuestas y calcula las marcas para revisión. Nunca descarta.
     *
     * @param  array{fields: array<string, string>, questions: list<array<string, mixed>>}  $form
     * @return array{answers: array<string, mixed>, flags: list<array<string, mixed>>}
     */
    public function evaluate(array $form, mixed $answers): array
    {
        $answers = is_array($answers) ? $answers : [];
        $clean = [];
        $flags = [];
        $errors = [];
        foreach ($form['questions'] as $q) {
            $id = (string) $q['id'];
            $v = $answers[$id] ?? null;
            if ($v === null || $v === '') {
                if ((bool) ($q['required'] ?? false)) {
                    $errors["answers.{$id}"] = [(string) trans('validation.required', ['attribute' => $q['text']])];
                }

                continue;
            }
            $valid = match ($q['type']) {
                'yes_no' => is_bool($v) || in_array($v, ['yes', 'no'], true),
                'choice' => is_string($v) && in_array($v, (array) ($q['options'] ?? []), true),
                'number' => is_numeric($v),
                default => is_string($v) && mb_strlen($v) <= 2000,
            };
            if (! $valid) {
                $errors["answers.{$id}"] = [(string) trans('validation.in', ['attribute' => $q['text']])];

                continue;
            }
            if ($q['type'] === 'yes_no') {
                $v = $v === true || $v === 'yes' ? 'yes' : 'no';
            }
            $clean[$id] = $v;
            $rule = $q['review_if'] ?? null;
            if (is_array($rule) && self::matches($rule, $v)) {
                $flags[] = ['question_id' => $id, 'question' => $q['text'], 'answer' => $v];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['answers' => $clean, 'flags' => $flags];
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private static function matches(array $rule, mixed $v): bool
    {
        $target = $rule['value'];
        if (is_bool($target)) {
            $target = $target ? 'yes' : 'no';
        }

        return match ($rule['op']) {
            'equals' => (string) $v === (string) (is_array($target) ? '' : $target),
            'not_equals' => (string) $v !== (string) (is_array($target) ? '' : $target),
            'lt' => is_numeric($v) && is_numeric($target) && BigDecimal::of((string) $v)->isLessThan(BigDecimal::of((string) $target)),
            'gt' => is_numeric($v) && is_numeric($target) && BigDecimal::of((string) $v)->isGreaterThan(BigDecimal::of((string) $target)),
            'in' => is_array($target) && in_array((string) $v, array_map('strval', $target), true),
            default => false,
        };
    }
}
