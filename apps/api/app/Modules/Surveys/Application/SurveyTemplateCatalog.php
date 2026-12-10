<?php

namespace App\Modules\Surveys\Application;

/**
 * ENC-2 · Plantillas de fábrica: clima, compromiso, onboarding, salida, pulso, eNPS y personalizada. Cada una trae sus
 * dimensiones (para agrupar resultados y comparar mediciones sucesivas) y sus preguntas sugeridas. Los textos están en
 * lang/{es,en,pt}/surveys.php (regla 12); al crear una encuesta desde una plantilla, las preguntas se copian con sus
 * traducciones y desde ahí la organización las ajusta.
 */
final class SurveyTemplateCatalog
{
    private const SCALE = ['kind' => 'scale', 'scale_min' => 1, 'scale_max' => 5];

    private const ENPS = ['kind' => 'enps', 'scale_min' => 0, 'scale_max' => 10];

    private const TEXT = ['kind' => 'text', 'is_required' => false];

    /** @var array<string, array{kind: string, dimensions: list<string>, questions: array<string, array<string, mixed>>}> */
    private const TEMPLATES = [
        'climate' => ['kind' => 'climate', 'dimensions' => ['leadership', 'workload', 'recognition', 'communication', 'growth', 'wellbeing'], 'questions' => [
            'leadership_support' => ['dimension' => 'leadership'] + self::SCALE,
            'leadership_feedback' => ['dimension' => 'leadership'] + self::SCALE,
            'workload_balance' => ['dimension' => 'workload'] + self::SCALE,
            'recognition_valued' => ['dimension' => 'recognition'] + self::SCALE,
            'communication_informed' => ['dimension' => 'communication'] + self::SCALE,
            'growth_opportunities' => ['dimension' => 'growth'] + self::SCALE,
            'wellbeing_safe' => ['dimension' => 'wellbeing'] + self::SCALE,
            'enps' => ['dimension' => 'enps'] + self::ENPS,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'engagement' => ['kind' => 'engagement', 'dimensions' => ['commitment', 'pride', 'intention_to_stay'], 'questions' => [
            'commitment_effort' => ['dimension' => 'commitment'] + self::SCALE,
            'pride_company' => ['dimension' => 'pride'] + self::SCALE,
            'stay_next_year' => ['dimension' => 'intention_to_stay'] + self::SCALE,
            'enps' => ['dimension' => 'enps'] + self::ENPS,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'onboarding' => ['kind' => 'onboarding', 'dimensions' => ['welcome', 'role_clarity', 'tools', 'team'], 'questions' => [
            'welcome_received' => ['dimension' => 'welcome'] + self::SCALE,
            'role_clear' => ['dimension' => 'role_clarity'] + self::SCALE,
            'tools_ready' => ['dimension' => 'tools'] + self::SCALE,
            'team_integration' => ['dimension' => 'team'] + self::SCALE,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'exit' => ['kind' => 'exit', 'dimensions' => ['reason', 'leadership', 'growth', 'compensation'], 'questions' => [
            'main_reason' => ['dimension' => 'reason', 'kind' => 'single_choice', 'options' => ['growth', 'compensation', 'leadership', 'workload', 'personal', 'other']],
            'leadership_support' => ['dimension' => 'leadership'] + self::SCALE,
            'growth_opportunities' => ['dimension' => 'growth'] + self::SCALE,
            'compensation_fair' => ['dimension' => 'compensation'] + self::SCALE,
            'enps' => ['dimension' => 'enps'] + self::ENPS,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'pulse' => ['kind' => 'pulse', 'dimensions' => ['wellbeing', 'workload'], 'questions' => [
            'wellbeing_week' => ['dimension' => 'wellbeing'] + self::SCALE,
            'workload_balance' => ['dimension' => 'workload'] + self::SCALE,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'enps' => ['kind' => 'enps', 'dimensions' => ['enps'], 'questions' => [
            'enps' => ['dimension' => 'enps'] + self::ENPS,
            'comment' => ['dimension' => 'comments'] + self::TEXT,
        ]],
        'custom' => ['kind' => 'custom', 'dimensions' => [], 'questions' => []],
    ];

    public const LANGUAGES = ['es', 'en', 'pt'];

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return array_map(fn (string $code): array => (array) $this->get($code), array_keys(self::TEMPLATES));
    }

    public function exists(string $code): bool
    {
        return isset(self::TEMPLATES[$code]);
    }

    /**
     * Plantilla con sus textos en el idioma de la petición y las traducciones de cada pregunta.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $code): ?array
    {
        $t = self::TEMPLATES[$code] ?? null;
        if ($t === null) {
            return null;
        }
        $questions = [];
        $order = 0;
        foreach ($t['questions'] as $qcode => $q) {
            $translations = [];
            foreach (self::LANGUAGES as $lang) {
                $tr = ['text' => (string) trans("surveys.templates.questions.{$qcode}", [], $lang)];
                if (isset($q['options'])) {
                    $tr['options'] = array_map(fn (string $o): array => ['value' => $o, 'label' => (string) trans("surveys.templates.options.{$o}", [], $lang)], $q['options']);
                }
                $translations[$lang] = $tr;
            }
            $questions[] = [
                'question_code' => $qcode,
                'section' => (string) trans("surveys.dimensions.{$q['dimension']}"),
                'text' => (string) trans("surveys.templates.questions.{$qcode}"),
                'kind' => $q['kind'],
                'dimension' => $q['dimension'],
                'options' => isset($q['options']) ? array_map(fn (string $o): array => ['value' => $o, 'label' => (string) trans("surveys.templates.options.{$o}")], $q['options']) : null,
                'scale_min' => $q['scale_min'] ?? null,
                'scale_max' => $q['scale_max'] ?? null,
                'is_required' => $q['is_required'] ?? true,
                'translations' => $translations,
                'sort_order' => $order++,
            ];
        }

        return [
            'id' => null,
            'template_code' => $code,
            'is_system' => true,
            'name' => (string) trans("surveys.templates.names.{$code}"),
            'description' => (string) trans("surveys.templates.descriptions.{$code}"),
            'kind' => $t['kind'],
            'dimensions' => $t['dimensions'],
            'questions' => $questions,
        ];
    }
}
