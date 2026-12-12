<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRI-7 · Historial de accesos a los datos de una persona: cada lectura de un dato sensible, cada exportación y cada
 * descarga quedan en data_access_logs, que es de solo inserción (un disparador rechaza UPDATE, DELETE y TRUNCATE).
 * Consultar el historial también queda registrado.
 */
final class AccessLog
{
    public function __construct(private readonly PersonalDataExport $export) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function forPerson(string $userId, string $personId, array $filters): array
    {
        if (! DB::table('people')->where('id', $personId)->exists()) {
            throw Access::notFound();
        }
        $q = DB::table('data_access_logs AS l')->leftJoin('users AS u', 'u.id', '=', 'l.user_id')->where('l.subject_person_id', $personId)
            ->select('l.*', 'u.display_name AS user_name');
        if (($filters['from'] ?? '') !== '') {
            $q->where('l.occurred_at', '>=', $filters['from']);
        }
        if (($filters['to'] ?? '') !== '') {
            $q->where('l.occurred_at', '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString());
        }
        if (($filters['data_category'] ?? '') !== '') {
            $q->where('l.data_category', $filters['data_category']);
        }
        $rows = $q->orderByDesc('l.occurred_at')->limit(1000)->get()->map(fn (\stdClass $l): array => [
            'id' => (string) $l->id, 'occurred_at' => S::iso($l->occurred_at), 'user_id' => $l->user_id === null ? null : (string) $l->user_id,
            'user_name' => $l->user_name, 'access_kind' => $l->access_kind, 'data_category' => $l->data_category, 'fields' => S::fromPg($l->fields),
            'entity_type' => $l->entity_type, 'entity_id' => $l->entity_id === null ? null : (string) $l->entity_id, 'purpose' => $l->purpose,
        ])->all();
        DB::transaction(fn () => $this->export->logAccess($personId, $userId, 'view', 'AccessLog', null));

        return array_values($rows);
    }
}
