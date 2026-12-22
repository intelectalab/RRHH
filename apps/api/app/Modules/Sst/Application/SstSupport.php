<?php

namespace App\Modules\Sst\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Notifications\Notifier;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Time\LocalDate;
use App\Shared\Time\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Apoyo común del módulo de SST: errores con el formato de la API, validaciones de entrada, parámetros (de la
 * organización y legales con vigencia, regla 4), dotación de una empresa, alcance de permisos (regla 6) y avisos al
 * rol de SST.
 */
final class SstSupport
{
    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly LegalParameters $legal,
        private readonly PermissionResolver $permissions,
        private readonly DataScope $scope,
        private readonly Notifier $notifier,
        private readonly WorkingDays $workingDays,
    ) {}

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public static function conflict(string $code, string $message): AyniException
    {
        return new AyniException($code, 409, $message);
    }

    public static function isUuid(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
    }

    /**
     * Texto obligatorio u opcional, recortado.
     *
     * @param  array<string, mixed>  $in
     */
    public static function text(array $in, string $field, bool $required = false, int $max = 5000): ?string
    {
        $v = $in[$field] ?? null;
        $v = is_string($v) ? trim($v) : null;
        if ($v === null || $v === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }

        return mb_substr($v, 0, $max);
    }

    /** Fecha AAAA-MM-DD. */
    public static function date(mixed $v, string $field, bool $required = false): ?string
    {
        if ($v === null || $v === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw self::invalid($field, (string) trans('sst.validation.date', ['field' => $field]));
        }

        return $v;
    }

    /** Fecha y hora ISO 8601. */
    public static function dateTime(mixed $v, string $field, bool $required = false): ?string
    {
        if ($v === null || $v === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        if (! is_string($v) || strtotime($v) === false) {
            throw self::invalid($field, (string) trans('sst.validation.datetime', ['field' => $field]));
        }

        return CarbonImmutable::parse($v)->utc()->format('Y-m-d H:i:sP');
    }

    /**
     * @param  list<string>  $allowed
     * @param  array<string, mixed>  $in
     */
    public static function enum(array $in, string $field, array $allowed, bool $required = false, ?string $default = null): ?string
    {
        $v = $in[$field] ?? $default;
        if ($v === null || $v === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        if (! is_string($v) || ! in_array($v, $allowed, true)) {
            throw self::invalid($field, (string) trans('sst.validation.enum', ['field' => $field, 'values' => implode(', ', $allowed)]));
        }

        return $v;
    }

    /**
     * @param  array<string, mixed>  $in
     */
    public static function int(array $in, string $field, int $min = 0, ?int $max = null, bool $required = false): ?int
    {
        $v = $in[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        if (! is_int($v) && ! (is_string($v) && preg_match('/^-?\d+$/', $v) === 1)) {
            throw self::invalid($field, (string) trans('sst.validation.integer', ['field' => $field]));
        }
        $n = (int) $v;
        if ($n < $min || ($max !== null && $n > $max)) {
            throw self::invalid($field, (string) trans('sst.validation.range', ['field' => $field, 'min' => $min, 'max' => $max ?? '∞']));
        }

        return $n;
    }

    /** Referencia a una fila existente de la organización (422 si no existe). */
    public static function ref(string $table, mixed $id, string $field, bool $required = false): ?string
    {
        if ($id === null || $id === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        $q = DB::table($table)->where('id', $id);
        if (in_array($table, ['employments', 'legal_entities', 'sites', 'job_profiles', 'courses', 'stored_files', 'org_units'], true)) {
            $q->whereNull('deleted_at');
        }
        if (! self::isUuid($id) || ! $q->exists()) {
            throw self::invalid($field, (string) trans('sst.validation.reference', ['field' => $field]));
        }

        return (string) $id;
    }

    /** Usuario activo de la organización. */
    public static function userRef(mixed $id, string $field, bool $required = false): ?string
    {
        if ($id === null || $id === '') {
            if ($required) {
                throw self::invalid($field, (string) trans('sst.validation.required', ['field' => $field]));
            }

            return null;
        }
        if (! self::isUuid($id) || ! DB::table('users')->where('id', $id)->where('status', 'active')->exists()) {
            throw self::invalid($field, (string) trans('sst.validation.reference', ['field' => $field]));
        }

        return (string) $id;
    }

    // ---- Parámetros (regla 4)

    public function param(string $code, ?string $legalEntityId = null): mixed
    {
        return $this->parameters->value($code, $legalEntityId);
    }

    /**
     * Parámetro legal vigente a la fecha (con su marca de «por validar»).
     *
     * @return array{value: mixed, pending_validation: bool, legal_source: string|null}|null
     */
    public function legal(string $code, ?string $date = null): ?array
    {
        $r = $this->legal->at(CountryPackData::tenantCountry(), $code, $date);

        return $r === null ? null : ['value' => $r['value'], 'pending_validation' => $r['pending_validation'], 'legal_source' => $r['legal_source']];
    }

    /** Número entero de un parámetro legal o null si no está vigente o no tiene valor. */
    public function legalInt(string $code, ?string $date = null): ?int
    {
        $r = $this->legal($code, $date);

        return $r === null || ! is_numeric($r['value']) ? null : (int) $r['value'];
    }

    /** Fecha que resulta de sumar días hábiles (descanso semanal de la empresa y feriados de la sede). */
    public function addWorkingDays(string $legalEntityId, ?string $siteId, string $from, int $days): string
    {
        $rest = $this->workingDays->restDays($legalEntityId);
        $d = CarbonImmutable::parse($from);
        $holidays = $this->workingDays->holidays($siteId, $d->toDateString(), $d->addDays($days * 3 + 15)->toDateString());
        $names = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];
        $left = $days;
        while ($left > 0) {
            $d = $d->addDay();
            if (! in_array($names[$d->dayOfWeekIso], $rest, true) && ! in_array($d->toDateString(), $holidays, true)) {
                $left--;
            }
        }

        return $d->toDateString();
    }

    // ---- Dotación y alcance

    /** Trabajadores con relación laboral vigente en la empresa (y sede, si se indica) a una fecha. */
    public static function headcount(string $legalEntityId, ?string $siteId = null, ?string $asOf = null): int
    {
        $day = $asOf ?? LocalDate::string();
        $q = DB::table('employments as e')->where('e.legal_entity_id', $legalEntityId)->whereNull('e.deleted_at')
            ->where('e.hire_date', '<=', $day)->where(fn ($w) => $w->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $day))
            ->whereIn('e.status', ['active', 'suspended', 'terminating']);
        if ($siteId !== null) {
            $q->whereExists(fn ($s) => $s->from('employment_assignments as a')->whereColumn('a.employment_id', 'e.id')->where('a.site_id', $siteId)
                ->where('a.valid_from', '<=', $day)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $day)));
        }

        return $q->count();
    }

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
    }

    /** Aplica el alcance del permiso (regla 6) a una consulta por su columna de relación laboral. */
    public function applyScope(Builder $query, string $userId, string $permission, string $column): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return;
        }
        [$sql, $bindings] = $scope;
        $query->whereRaw("{$column} IN ({$sql})", $bindings);
    }

    public function reaches(string $userId, string $permission, string $employmentId): bool
    {
        if (! $this->has($userId, $permission)) {
            return false;
        }
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return true;
        }
        [$sql, $bindings] = $scope;

        return DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists();
    }

    // ---- Personas y avisos

    /** Usuarios activos del rol de sistema de SST. */
    /** @return list<string> */
    public function sstUsers(): array
    {
        $role = DB::table('roles')->where('system_role_code', 'sst')->value('id');

        return $role === null ? [] : array_values($this->notifier->usersWithRole((string) $role));
    }

    /**
     * @param  array<int, string>  $userIds
     * @param  array<string, string|int>  $variables
     */
    public function notify(string $category, array $userIds, array $variables, string $subjectType, string $subjectId): void
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids !== []) {
            $this->notifier->notify($category, $ids, $variables, $subjectType, $subjectId);
        }
    }

    /**
     * Usuarios de la persona de una relación laboral.
     *
     * @return list<string>
     */
    public static function usersOf(string $employmentId): array
    {
        return array_values(DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $employmentId)->where('u.status', 'active')->pluck('u.id')->map(fn ($id): string => (string) $id)->all());
    }

    /** Relación laboral vigente de un usuario (la más antigua) o null. */
    public static function employmentOfUser(string $userId): ?string
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return null;
        }
        $id = DB::table('employments')->where('person_id', $person)->whereIn('status', ['active', 'suspended', 'terminating'])
            ->whereNull('deleted_at')->orderBy('hire_date')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Usuarios del jefe vigente de una relación laboral.
     *
     * @return list<string>
     */
    public static function managerUsersOf(string $employmentId): array
    {
        $day = LocalDate::string();
        $manager = DB::table('employment_assignments')->where('employment_id', $employmentId)->where('valid_from', '<=', $day)
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->orderByDesc('valid_from')->value('manager_employment_id');

        return $manager === null ? [] : self::usersOf((string) $manager);
    }

    /** Nombre visible de una relación laboral. */
    public static function personName(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? null : trim(((string) $p->first_names).' '.((string) $p->paternal_surname).' '.((string) $p->maternal_surname));
    }

    public static function userName(?string $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $name = DB::table('users')->where('id', $userId)->value('display_name');

        return $name === null ? null : (string) $name;
    }
}
