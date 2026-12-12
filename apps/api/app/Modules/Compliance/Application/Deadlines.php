<?php

namespace App\Modules\Compliance\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CUM-7 · Plazos legales en curso (compliance_deadlines): cada uno guarda el parámetro y el valor con que se calculó,
 * para poder explicar el vencimiento aunque el parámetro cambie después.
 */
final class Deadlines
{
    public function __construct(private readonly ComplianceAccess $access) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base()->whereIn('d.legal_entity_id', $this->access->entities($userId, 'compliance.deadlines.view') ?: ['00000000-0000-0000-0000-000000000000']);
        foreach (['legal_entity_id', 'status', 'subject_type'] as $f) {
            if (is_string($filters[$f] ?? null) && $filters[$f] !== '') {
                $q->where('d.'.$f, $filters[$f]);
            }
        }

        return array_values($q->orderBy('d.due_at')->get()->map(fn (\stdClass $d): array => $this->present($d))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        $d = $this->base()->where('d.id', $id)->first();
        if ($d === null || ! $this->access->reachesEntity($userId, 'compliance.deadlines.view', (string) $d->legal_entity_id)) {
            throw ComplianceAccess::notFound();
        }

        return $this->present($d);
    }

    private function base(): Builder
    {
        return DB::table('compliance_deadlines as d')->select('d.*');
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $d): array
    {
        return ['id' => (string) $d->id, 'legal_entity_id' => (string) $d->legal_entity_id, 'subject_type' => (string) $d->subject_type, 'subject_id' => (string) $d->subject_id,
            'deadline_code' => (string) $d->deadline_code, 'parameter_code' => (string) $d->parameter_code, 'parameter_value' => (float) $d->parameter_value,
            'day_kind' => (string) $d->day_kind, 'starts_at' => (string) $d->starts_at, 'due_at' => (string) $d->due_at, 'met_at' => $d->met_at,
            'responsible_user_id' => $d->responsible_user_id, 'status' => (string) $d->status];
    }
}
