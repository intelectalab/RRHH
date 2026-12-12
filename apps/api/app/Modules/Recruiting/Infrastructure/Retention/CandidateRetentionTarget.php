<?php

namespace App\Modules\Recruiting\Infrastructure\Retention;

use App\Modules\Recruiting\Application\Candidates;
use App\Shared\Privacy\RetentionTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRI-6 · RN-ATS-04 · Candidatos no contratados: vencen cuando pasa el plazo consentido (retention_until) o, si no lo
 * tienen, el plazo de la política desde su última actividad. Nunca con postulaciones abiertas ni contratados.
 */
final class CandidateRetentionTarget implements RetentionTarget
{
    public function __construct(private readonly Candidates $candidates) {}

    public function type(): string
    {
        return Candidates::SUBJECT;
    }

    /** @return list<string> */
    public function actions(): array
    {
        return ['anonymize'];
    }

    public function startEvent(): string
    {
        return 'last_activity';
    }

    public function due(CarbonImmutable $cutoff, CarbonImmutable $today, int $limit): array
    {
        $rows = DB::table('candidates AS c')->whereNull('c.deleted_at')->whereNull('c.anonymized_at')->whereNull('c.employment_id')
            ->where(fn ($q) => $q->where('c.retention_until', '<', $today->toDateString())
                ->orWhere(fn ($w) => $w->whereNull('c.retention_until')->where('c.updated_at', '<', $cutoff)))
            ->whereNotExists(fn ($q) => $q->from('applications AS a')->whereColumn('a.candidate_id', 'c.id')->whereNull('a.deleted_at')
                ->whereIn('a.status', ['new', 'active', 'offer', 'hired']))
            ->orderBy('c.id')->limit($limit)->get(['c.id', 'c.person_id']);

        return array_values($rows->map(fn (\stdClass $c): array => ['id' => (string) $c->id,
            'person_id' => $c->person_id === null ? null : (string) $c->person_id, 'label' => substr((string) $c->id, 0, 8)])->all());
    }

    public function apply(string $id, string $action, string $reason): bool
    {
        return $action === 'anonymize' && $this->candidates->anonymizeForRetention($id, $reason);
    }
}
