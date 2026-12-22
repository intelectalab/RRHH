<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\TimePolicyCatalog;
use App\Modules\Scheduling\Infrastructure\Models\TimePolicy;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * TUR-2 · Políticas de tiempo por organización, empresa, sede o unidad, con vigencia.
 * Leer: time.schedules.view. Crear: time.schedules.create. Cambiar desde una fecha: time.schedules.update.
 * Archivar (cerrar la vigencia): time.schedules.archive. Las políticas de empresas fuera del alcance no se ven.
 */
final class TimePolicyController
{
    use ResolvesScheduling;

    public function __construct(
        private readonly TimePolicyCatalog $catalog,
        private readonly DataScope $dataScope,
    ) {}

    protected function scope(): DataScope
    {
        return $this->dataScope;
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'filter' => ['sometimes', 'array:legal_entity_id,site_id,org_unit_id,scope_level'],
            'filter.legal_entity_id' => ['sometimes', 'uuid'],
            'filter.site_id' => ['sometimes', 'uuid'],
            'filter.org_unit_id' => ['sometimes', 'uuid'],
            'filter.scope_level' => ['sometimes', Rule::in(['organization', 'legal_entity', 'site', 'org_unit'])],
            'as_of' => ['sometimes'],
        ]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['legal_entity_id', 'site_id', 'org_unit_id', 'scope_level', 'as_of']);
        }
        $query = TimePolicy::query();
        if ($request->query('as_of') !== null) {
            EffectiveDated::applyAsOf($query->getQuery(), $this->asOf($request));
        } else {
            // Sin fecha: las vigentes y las programadas.
            $query->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', LocalDate::string()));
        }
        foreach (TimePolicyCatalog::SCOPE as $f) {
            if (is_string($value = $request->input('filter.'.$f))) {
                $query->where($f, $value);
            }
        }
        match ($request->input('filter.scope_level')) {
            'organization' => $query->whereNull('legal_entity_id')->whereNull('site_id')->whereNull('org_unit_id'),
            'legal_entity' => $query->whereNotNull('legal_entity_id'),
            'site' => $query->whereNotNull('site_id'),
            'org_unit' => $query->whereNotNull('org_unit_id'),
            default => null,
        };
        $this->limitToEntities($request, $query, 'time.schedules.view');
        $rows = array_map(fn (TimePolicy $p) => $this->catalog->present($p), array_values($query->orderBy('name')->orderBy('valid_from')->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->present($this->find($request, $id, 'time.schedules.view'))]);
    }

    public function versions(Request $request, string $id): JsonResponse
    {
        $policy = $this->find($request, $id, 'time.schedules.view');
        $rows = array_map(fn (TimePolicy $p) => $this->catalog->present($p), $this->catalog->history($policy));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('legal_entities', 'id')],
            'site_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('sites', 'id')],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('org_units', 'id')],
        ] + $this->rules());
        $this->assertEntityInScope($request, $data);

        return response()->json(['data' => $this->catalog->present($this->catalog->create($data))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $policy = $this->find($request, $id, 'time.schedules.update');
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:160']] + $this->rules());

        return response()->json(['data' => $this->catalog->present($this->catalog->change($policy, $data))]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $policy = $this->find($request, $id, 'time.schedules.archive');
        $data = $request->validate(['effective_to' => ['sometimes', 'date_format:Y-m-d'], 'reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->catalog->present($this->catalog->archive($policy, $data['effective_to'] ?? null, $data['reason'] ?? null))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $minutes = ['sometimes', 'nullable', 'integer', 'min:0', 'max:1440'];

        return [
            'effective_from' => ['sometimes', 'date_format:Y-m-d'],
            'tolerance_minutes' => $minutes,
            'rounding_minutes' => $minutes,
            'min_overtime_minutes' => $minutes,
            'overtime_requires_approval' => ['sometimes', 'boolean'],
            'overtime_compensation' => ['sometimes', Rule::in(['pay', 'time_bank', 'choice'])],
            'time_bank_expiry_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3660'],
            'night_start' => ['sometimes', 'nullable', 'date_format:H:i'],
            'night_end' => ['sometimes', 'nullable', 'date_format:H:i'],
            'allowed_punch_methods' => ['sometimes', 'nullable', 'array'],
            'allowed_punch_methods.*' => [Rule::in(['web', 'app', 'kiosk', 'qr', 'pin', 'crew', 'biometric', 'whatsapp'])],
            'require_geofence' => ['sometimes', 'boolean'],
            'require_selfie' => ['sometimes', 'boolean'],
            'offline_allowed' => ['sometimes', 'boolean'],
            'work_schedule_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('work_schedules', 'id')->whereNull('deleted_at')->where('status', 'active')],
            'limits_mode' => ['sometimes', Rule::in(['warn', 'block'])],
            'min_coverage' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
        ];
    }

    /**
     * @param  Builder<TimePolicy>  $query
     */
    private function limitToEntities(Request $request, Builder $query, string $permission): void
    {
        $entities = $this->dataScope->legalEntityIds($this->userId($request), $permission);
        if ($entities !== null) {
            $query->where(fn ($q) => $q->whereNull('legal_entity_id')->orWhereIn('legal_entity_id', $entities));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertEntityInScope(Request $request, array $data): void
    {
        $entity = $data['legal_entity_id'] ?? null;
        $entities = $this->dataScope->legalEntityIds($this->userId($request), 'time.schedules.create');
        if ($entity !== null && $entities !== null && ! in_array($entity, $entities, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('vacations.entity_out_of_scope'), [['field' => 'legal_entity_id', 'rule' => 'scope', 'message' => (string) trans('vacations.entity_out_of_scope')]]);
        }
    }

    private function find(Request $request, string $id, string $permission): TimePolicy
    {
        $policy = $this->findOr404(TimePolicy::class, $id);
        $entities = $this->dataScope->legalEntityIds($this->userId($request), $permission);
        abort_if($entities !== null && $policy->legal_entity_id !== null && ! in_array($policy->legal_entity_id, $entities, true), 404);

        return $policy;
    }
}
