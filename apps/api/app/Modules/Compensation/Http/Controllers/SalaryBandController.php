<?php

namespace App\Modules\Compensation\Http\Controllers;

use App\Modules\Compensation\Application\BandResolver;
use App\Modules\Compensation\Application\CompensationAccess;
use App\Modules\Compensation\Application\SalaryBands;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\SensitiveFields;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COM-2 · COM-3 · Bandas salariales (esquema SalaryBand) y posición de cada trabajador en su banda.
 * Los montos de la banda son campos sensibles (SEG-9): sin el permiso no viajan y su lectura queda registrada.
 */
final class SalaryBandController
{
    public const SALARY_PERMISSION = 'people.employments.salary.view';

    public function __construct(
        private readonly SalaryBands $bands,
        private readonly BandResolver $resolver,
        private readonly CompensationAccess $access,
        private readonly SensitiveFields $sensitive,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'as_of' => ['sometimes', 'date_format:Y-m-d'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.job_profile_id' => ['sometimes', 'uuid'],
            'filter.job_level_id' => ['sometimes', 'uuid'],
            'filter.job_family_id' => ['sometimes', 'uuid'],
            'filter.job_category_id' => ['sometimes', 'uuid'],
            'filter.legal_entity_id' => ['sometimes', 'uuid'],
            'filter.site_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $userId = $this->access->userId($request);
        $perms = $this->access->permissions($userId);
        $this->sensitive->guardQuery('SalaryBand', $request, $perms);
        $q = DB::table('salary_bands')->whereNull('deleted_at');
        EffectiveDated::applyAsOf($q, (string) ($input['as_of'] ?? LocalDate::string()));
        foreach (($input['filter'] ?? []) as $k => $v) {
            $q->where($k, $v);
        }
        $term = trim((string) ($input['q'] ?? ''));
        if ($term !== '') {
            $q->where('name', 'ilike', '%'.$term.'%');
        }
        $total = (clone $q)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $q->orderBy('name')->forPage($page, $perPage)->get()->map(fn (\stdClass $b): array => $this->bands->present($b))->all();

        return response()->json(['data' => $this->sensitive->presentMany('SalaryBand', array_values($rows), $perms), 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->bands->create($input, $userId), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $band = $this->bands->find($id);
        if (isset($input['as_of'])) {
            $band = $this->resolver->versionAt($id, (string) $input['as_of']) ?? throw new AyniException('not_found', 404, (string) trans('compensation.bands.not_found'));
        }

        return $this->one($userId, $band);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $band = $this->bands->find($id);
        $input = $request->validate($this->rules(false));
        if (array_key_exists('band_key', $input) || array_key_exists('valid_to', $input)) {
            throw new AyniException('validation_failed', 422, (string) trans('compensation.bands.readonly_fields'), [['field' => 'valid_to', 'rule' => 'readonly', 'message' => (string) trans('compensation.bands.readonly_fields')]]);
        }

        return $this->one($userId, $this->bands->change($band, $input, $userId));
    }

    public function history(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $band = $this->bands->find($id);
        $rows = array_map(fn (\stdClass $b): array => $this->bands->present($b), $this->bands->history($band));

        return response()->json(['data' => $this->sensitive->presentMany('SalaryBand', $rows, $this->access->permissions($userId))]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $band = $this->bands->find($id);
        $input = $request->validate([
            'last_day' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return $this->one($userId, $this->bands->archive($band, (string) $input['last_day'], (string) $input['reason']));
    }

    /** COM-3 · Posición en banda de un colaborador; los montos y la posición solo con el permiso de sueldos. */
    public function position(Request $request, string $employmentId): JsonResponse
    {
        $input = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $userId = $this->access->userId($request);
        $employment = $this->access->requireEmployment($userId, 'compensation.bands.view', $employmentId);
        $data = $this->resolver->positionOf($employmentId, (string) ($input['as_of'] ?? LocalDate::string()));
        $perms = $this->access->permissions($userId);
        if ($data['band'] !== null) {
            $data['band'] = $this->sensitive->present('SalaryBand', $data['band'], $perms, 'api', (string) $employment->person_id);
        }
        if ($perms->has(self::SALARY_PERMISSION)) {
            $this->access->logAccess($userId, 'EmploymentBandPosition', $employmentId, (string) $employment->person_id, ['base_salary', 'band_position', 'compa_ratio']);
        } else {
            foreach (['base_salary', 'salary_in_band_currency', 'compa_ratio', 'penetration_pct', 'band_position', 'exchange_rate'] as $f) {
                unset($data[$f]);
            }
        }

        return response()->json(['data' => $data]);
    }

    /** COM-3 · Colaboradores fuera de banda (debajo del mínimo o encima del máximo), filtrables por unidad. */
    public function outliers(Request $request): JsonResponse
    {
        $input = $request->validate([
            'as_of' => ['sometimes', 'date_format:Y-m-d'],
            'org_unit_id' => ['sometimes', 'uuid'],
            'position' => ['sometimes', 'in:below,above'],
            'legal_entity_id' => ['sometimes', 'uuid'],
        ]);
        $userId = $this->access->userId($request);
        if (! $this->access->has($userId, self::SALARY_PERMISSION)) {
            throw new AyniException('forbidden', 403, (string) trans('compensation.salary_permission_required'), [], ['required_permission' => self::SALARY_PERMISSION]);
        }
        $date = (string) ($input['as_of'] ?? LocalDate::string());
        $q = DB::table('employment_assignments as a')->join('employments as e', 'e.id', '=', 'a.employment_id')
            ->join('people as p', 'p.id', '=', 'e.person_id')->leftJoin('org_units as u', 'u.id', '=', 'a.org_unit_id')
            ->whereNull('a.deleted_at')->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating']);
        EffectiveDated::applyAsOf($q, $date, 'a.valid_from', 'a.valid_to');
        $this->access->applyScope($q, $userId, 'compensation.bands.view', 'e.id');
        if (isset($input['legal_entity_id'])) {
            $q->where('e.legal_entity_id', $input['legal_entity_id']);
        }
        if (isset($input['org_unit_id'])) {
            $q->whereRaw('a.org_unit_id IN (WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ? UNION ALL SELECT o.id FROM org_units o JOIN t ON o.parent_id = t.id) SELECT id FROM t)', [$input['org_unit_id']]);
        }
        $rows = [];
        foreach ($q->get(['e.id', 'e.person_id', 'e.employee_code', 'u.name as org_unit_name', 'a.org_unit_id', DB::raw("concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname) as full_name")]) as $e) {
            $pos = $this->resolver->positionOf((string) $e->id, $date);
            if (! in_array($pos['band_position'], ['below', 'above'], true) || (isset($input['position']) && $pos['band_position'] !== $input['position'])) {
                continue;
            }
            $rows[] = [
                'employment_id' => $e->id,
                'employee_code' => $e->employee_code,
                'full_name' => $e->full_name,
                'org_unit_id' => $e->org_unit_id,
                'org_unit_name' => $e->org_unit_name,
                'band_position' => $pos['band_position'],
                'band' => $pos['band'] === null ? null : ['id' => $pos['band']['id'], 'name' => $pos['band']['name'], 'min' => $pos['band']['min'], 'max' => $pos['band']['max']],
                'base_salary' => $pos['base_salary'],
                'salary_in_band_currency' => $pos['salary_in_band_currency'],
                'compa_ratio' => $pos['compa_ratio'],
            ];
            $this->access->logAccess($userId, 'EmploymentBandPosition', (string) $e->id, (string) $e->person_id, ['base_salary', 'band_position', 'compa_ratio']);
        }
        usort($rows, fn (array $a, array $b): int => [$a['band_position'], $a['full_name']] <=> [$b['band_position'], $b['full_name']]);

        return response()->json(['data' => $rows, 'meta' => ['as_of' => $date, 'total' => count($rows)]]);
    }

    private function one(string $userId, \stdClass $band, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('SalaryBand', $this->bands->present($band), $this->access->permissions($userId))], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:150'],
            'job_level_id' => ['sometimes', 'nullable', 'uuid'],
            'job_family_id' => ['sometimes', 'nullable', 'uuid'],
            'job_category_id' => ['sometimes', 'nullable', 'uuid'],
            'job_profile_id' => ['sometimes', 'nullable', 'uuid'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'min' => [$req, 'array'],
            'min.amount' => [$creating ? 'required_with:min' : 'required_with:min', 'numeric', 'min:0'],
            'min.currency' => ['required_with:min', 'string', 'size:3'],
            'mid' => ['sometimes', 'nullable', 'array'],
            'mid.amount' => ['required_with:mid', 'numeric', 'min:0'],
            'mid.currency' => ['required_with:mid', 'string', 'size:3'],
            'max' => [$req, 'array'],
            'max.amount' => ['required_with:max', 'numeric', 'min:0'],
            'max.currency' => ['required_with:max', 'string', 'size:3'],
            'valid_from' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'valid_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'effective_on' => ['sometimes', 'date_format:Y-m-d'],
            'change_reason' => [$creating ? 'sometimes' : 'required', 'nullable', 'string', 'min:3', 'max:500'],
            'band_key' => ['sometimes'],
        ];
    }
}
