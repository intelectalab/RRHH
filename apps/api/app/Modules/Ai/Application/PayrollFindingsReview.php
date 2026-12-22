<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Exceptions\AyniException;
use App\Shared\Payroll\PeriodFindings;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * IAR-5 · PER-7 · Ayudante de planilla: ordena en lenguaje claro los hallazgos que ya detectó el cálculo. No calcula, no
 * marca nada como revisado ni cierra el periodo. Al proveedor solo viajan la regla, el porcentaje y los conceptos: ni
 * nombres, ni códigos, ni montos. El nombre se vuelve a poner aquí, para quien ya tiene permiso de verlo.
 */
final class PayrollFindingsReview
{
    public const LOG = 'revision_planilla';

    private const PERMISSION = 'payroll.results.view';

    private const MAX_FINDINGS = 60;

    public function __construct(
        private readonly AiAccess $access,
        private readonly AiProvider $provider,
        private readonly AiUsageLog $log,
        private readonly PeriodFindings $findings,
    ) {}

    /** @return array<string, mixed> */
    public function review(Request $request, string $periodId, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        if (! $permissions->has(self::PERMISSION) || ! $permissions->has('payroll.periods.view')) {
            throw new AyniException('forbidden', 403, (string) trans('errors.forbidden'), [], ['permission' => self::PERMISSION]);
        }
        $data = Str::isUuid($periodId) ? $this->findings->open($request, $periodId) : null;
        if ($data === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $this->access->require(AiUseCaseSettings::SUMMARIES, $userId);
        $total = count($data['findings']);
        $base = [
            'subject_type' => 'payroll_period', 'subject_id' => $periodId, 'findings_total' => $total,
            'findings_critical' => count(array_filter($data['findings'], fn (array $f): bool => $f['severity'] === 'critical')),
            'findings_considered' => min($total, self::MAX_FINDINGS), 'decides' => false, 'is_ai_draft' => true, 'provider_is_fake' => $this->provider->isFake(),
        ];
        if ($total === 0) {
            return ['id' => null, 'summary' => (string) trans('ai.payroll.none', [], $locale), 'explanation' => (string) trans('ai.payroll.explanation', ['count' => 0], $locale), 'citations' => []] + $base;
        }
        $sources = [];
        $byId = [];
        foreach (array_slice($data['findings'], 0, self::MAX_FINDINGS) as $i => $f) {
            $id = 'h'.($i + 1);
            $body = (string) trans('ai.payroll.rules.'.$f['rule'], [], $locale);
            if ($f['variation_pct'] !== null) {
                $body .= ' '.trans('ai.payroll.variation', ['pct' => $f['variation_pct']], $locale);
            }
            if ($f['concepts'] !== []) {
                $body .= ' '.trans('ai.payroll.concepts', ['concepts' => implode(', ', $f['concepts'])], $locale);
            }
            $sources[] = ['id' => $id, 'title' => (string) trans('ai.payroll.finding.'.($f['severity'] === 'critical' ? 'critical' : 'warning'), ['n' => $i + 1], $locale), 'body' => $body];
            $byId[$id] = ['finding' => $f, 'excerpt' => $body];
        }
        $completion = $this->provider->answer(new AiPrompt(self::LOG, (string) trans('ai.payroll.question', [], $locale), $locale, $sources));
        $citations = array_values(array_unique(array_filter($completion->citations, fn (string $id): bool => isset($byId[$id]))));
        $logId = $this->log->record(useCase: self::LOG, userId: $userId, question: 'payroll_period:'.$periodId, response: $completion->text, dataScopes: ['payroll_findings'],
            permissions: ['ai.summaries.create', self::PERMISSION], citations: [], provider: $this->provider->name(), model: $completion->model,
            inputTokens: $completion->inputTokens, outputTokens: $completion->outputTokens, references: ['payroll_period_id' => $periodId, 'findings' => count($sources)]);

        return [
            'id' => $logId,
            'summary' => $completion->text !== '' ? $completion->text : (string) trans('ai.payroll.no_summary', [], $locale),
            'explanation' => (string) trans('ai.payroll.explanation', ['count' => count($sources)], $locale),
            'citations' => array_map(fn (string $id): array => ['id' => $byId[$id]['finding']['id'],
                'label' => $byId[$id]['finding']['person'] ?? (string) trans('ai.payroll.no_person', [], $locale), 'excerpt' => $byId[$id]['excerpt']], $citations),
        ] + $base;
    }
}
