<?php

namespace App\Shared\Privacy;

use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PRI-6 · RN-PRI · Retención por litigio: mientras está vigente, nada de la persona o del registro retenido se anonimiza
 * ni se borra, aunque su plazo haya vencido. La consultan la retención y los barridos propios de cada módulo.
 */
final class LegalHolds
{
    public function isHeld(?string $personId, ?string $entityType = null, ?string $entityId = null): bool
    {
        if ($personId === null && $entityId === null) {
            return false;
        }

        return $this->active()->where(function (Builder $q) use ($personId, $entityType, $entityId): void {
            if ($personId !== null) {
                $q->orWhere('person_id', $personId);
            }
            if ($entityType !== null && $entityId !== null) {
                $q->orWhere(fn (Builder $w) => $w->where('entity_type', $entityType)->where('entity_id', $entityId));
            }
        })->exists();
    }

    /** @return array{people: list<string>, entities: list<string>} personas y registros («tipo:id») retenidos hoy */
    public function heldKeys(): array
    {
        $rows = $this->active()->get(['person_id', 'entity_type', 'entity_id']);
        $people = $entities = [];
        foreach ($rows as $r) {
            if ($r->person_id !== null) {
                $people[] = (string) $r->person_id;
            }
            if ($r->entity_type !== null && $r->entity_id !== null) {
                $entities[] = $r->entity_type.':'.$r->entity_id;
            }
        }

        return ['people' => array_values(array_unique($people)), 'entities' => array_values(array_unique($entities))];
    }

    private function active(): Builder
    {
        $today = LocalDate::string();

        return DB::table('legal_holds')->whereNull('deleted_at')->where('starts_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('released_on')->orWhere('released_on', '>', $today));
    }
}
