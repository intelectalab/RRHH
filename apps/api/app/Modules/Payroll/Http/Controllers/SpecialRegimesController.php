<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\AgrarianRegime;
use App\Modules\Payroll\Application\ConstructionWorks;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * NOM-11 · Obras de construcción civil y categoría del trabajador por obra. NOM-12 · Opción del trabajador agrario
 * sobre la gratificación y la CTS, y convocatorias de temporada con derecho preferencial. El alcance por empresa se
 * aplica en la consulta (regla 6): una obra, relación o convocatoria fuera del alcance responde 404.
 */
final class SpecialRegimesController extends Controller
{
    public function __construct(
        private readonly ConstructionWorks $works,
        private readonly AgrarianRegime $agrarian,
        private readonly DataScope $scope,
    ) {}

    // ---------------------------------------------------------------- Obras

    public function works(Request $request): JsonResponse
    {
        $filter = (array) $request->query('filter', []);
        $entity = self::filterUuid($filter, 'legal_entity_id');
        $status = isset($filter['status']) && is_string($filter['status']) ? $filter['status'] : null;
        if ($status !== null && ! in_array($status, ['planned', 'in_progress', 'suspended', 'finished'], true)) {
            throw new AyniException('invalid_filter', 400, null, [['field' => 'filter[status]', 'rule' => 'in', 'message' => (string) trans('validation.in', ['attribute' => 'status'])]]);
        }
        $ids = $this->entities($request, 'payroll.construction_works.view');
        $rows = array_values(array_filter($this->works->list($entity, $status), fn ($r) => in_array($r['legal_entity_id'], $ids, true)));

        return self::page($rows);
    }

    public function storeWork(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_id' => ['required', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:200'],
            'budget' => ['sometimes', 'nullable', 'array'],
            'budget.amount' => ['required_with:budget', 'numeric', 'gt:0', 'decimal:0,2'],
            'budget.currency' => ['required_with:budget', 'string', 'size:3'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
        $this->entityInScope($request, (string) $data['legal_entity_id'], 'payroll.construction_works.create');

        /** @var array{legal_entity_id: string, site_id?: string|null, code: string, name: string, budget?: array{amount: string, currency: string}|null, starts_on: string, ends_on?: string|null} $input */
        $input = self::stringify($data);

        return response()->json(['data' => $this->works->create($input)], 201);
    }

    public function work(Request $request, string $id): JsonResponse
    {
        $row = $this->works->show($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.construction_works.view');

        return response()->json(['data' => $row]);
    }

    public function updateWork(Request $request, string $id): JsonResponse
    {
        $row = $this->works->show($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.construction_works.update');
        // Regla 3: el estado solo cambia con acciones; el costo en UIT y si aplica el régimen se calculan.
        $data = $request->validate([
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'name' => ['sometimes', 'string', 'max:200'],
            'budget' => ['sometimes', 'nullable', 'array'],
            'budget.amount' => ['required_with:budget', 'numeric', 'gt:0', 'decimal:0,2'],
            'budget.currency' => ['required_with:budget', 'string', 'size:3'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['prohibited'], 'budget_in_uit' => ['prohibited'], 'special_regime_applies' => ['prohibited'], 'legal_entity_id' => ['prohibited'], 'code' => ['prohibited'],
        ]);

        /** @var array{site_id?: string|null, name?: string, budget?: array{amount: string, currency: string}|null, starts_on?: string, ends_on?: string|null} $input */
        $input = self::stringify($data);

        return response()->json(['data' => $this->works->update($id, $input)]);
    }

    public function finishWork(Request $request, string $id): JsonResponse
    {
        $row = $this->works->show($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.construction_works.finish');
        $data = $request->validate(['effective_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->works->finish($id, $data['effective_on'] ?? null, $data['reason'] ?? null)]);
    }

    // ---------------------------------------------------------------- Asignaciones a obra

    public function assignments(Request $request): JsonResponse
    {
        $filter = (array) $request->query('filter', []);
        $employment = self::filterUuid($filter, 'employment_id');
        $work = self::filterUuid($filter, 'construction_work_id');
        $asOf = $request->query('as_of');
        if ($asOf !== null && (! is_string($asOf) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1)) {
            throw new AyniException('invalid_filter', 400, null, [['field' => 'as_of', 'rule' => 'date', 'message' => (string) trans('validation.date_format', ['attribute' => 'as_of', 'format' => 'AAAA-MM-DD'])]]);
        }
        $allowed = $this->employments($request, 'payroll.construction_assignments.view');
        $rows = array_values(array_filter($this->works->assignments($employment, $work, is_string($asOf) ? $asOf : null),
            fn ($r) => in_array($r['employment_id'], $allowed, true)));

        return self::page($rows);
    }

    public function storeAssignment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'construction_work_id' => ['required', 'uuid'],
            'category' => ['required', 'in:operario,oficial,peon'],
            'specialty_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->employmentInScope($request, (string) $data['employment_id'], 'payroll.construction_assignments.create');
        $work = $this->works->show((string) $data['construction_work_id']);
        $this->entityInScope($request, $work['legal_entity_id'], 'payroll.construction_assignments.create');

        /** @var array{employment_id: string, construction_work_id: string, category: string, specialty_code?: string|null, valid_from: string} $input */
        $input = self::stringify($data);

        return response()->json(['data' => $this->works->assign($input, self::userId($request))], 201);
    }

    public function assignment(Request $request, string $id): JsonResponse
    {
        $row = $this->works->assignment($id);
        $this->employmentInScope($request, $row['employment_id'], 'payroll.construction_assignments.view');

        return response()->json(['data' => $row]);
    }

    public function cancelAssignment(Request $request, string $id): JsonResponse
    {
        $row = $this->works->assignment($id);
        $this->employmentInScope($request, $row['employment_id'], 'payroll.construction_assignments.cancel');
        $data = $request->validate(['effective_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->works->cancelAssignment($id, $data['effective_on'] ?? null, $data['reason'] ?? null)]);
    }

    // ---------------------------------------------------------------- Agrario

    public function agrarianOptions(Request $request): JsonResponse
    {
        $employment = self::filterUuid((array) $request->query('filter', []), 'employment_id');
        $allowed = $this->employments($request, 'payroll.agrarian_benefit_options.view');
        $rows = array_values(array_filter($this->agrarian->options($employment), fn ($r) => in_array($r['employment_id'], $allowed, true)));

        return self::page($rows);
    }

    public function storeAgrarianOption(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'benefit_payment' => ['required', 'in:prorated_daily,semiannual'],
            'document_id' => ['sometimes', 'nullable', 'uuid'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $this->employmentInScope($request, (string) $data['employment_id'], 'payroll.agrarian_benefit_options.create');

        /** @var array{employment_id: string, benefit_payment: string, document_id?: string|null, valid_from: string, reason?: string|null} $input */
        $input = self::stringify($data);

        return response()->json(['data' => $this->agrarian->choose($input, self::userId($request))], 201);
    }

    public function agrarianOption(Request $request, string $id): JsonResponse
    {
        $row = $this->agrarian->option($id);
        $this->employmentInScope($request, $row['employment_id'], 'payroll.agrarian_benefit_options.view');

        return response()->json(['data' => $row]);
    }

    public function preferentialWorkers(Request $request, string $legalEntityId): JsonResponse
    {
        $this->entityInScope($request, $legalEntityId, 'payroll.agrarian_season_calls.view');
        $data = $request->validate(['season_starts_on' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->agrarian->preferentialWorkers($legalEntityId, (string) $data['season_starts_on'])]);
    }

    public function seasonCalls(Request $request): JsonResponse
    {
        $entity = self::filterUuid((array) $request->query('filter', []), 'legal_entity_id');
        $ids = $this->entities($request, 'payroll.agrarian_season_calls.view');
        $rows = array_values(array_filter($this->agrarian->calls($entity), fn ($r) => in_array($r['legal_entity_id'], $ids, true)));

        return self::page($rows);
    }

    public function storeSeasonCall(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_id' => ['required', 'uuid'],
            'season_name' => ['required', 'string', 'max:200'],
            'season_starts_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->entityInScope($request, (string) $data['legal_entity_id'], 'payroll.agrarian_season_calls.create');

        /** @var array{legal_entity_id: string, season_name: string, season_starts_on: string} $input */
        $input = self::stringify($data);

        return response()->json(['data' => $this->agrarian->createCall($input, self::userId($request))], 201);
    }

    public function seasonCall(Request $request, string $id): JsonResponse
    {
        $row = $this->agrarian->call($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.agrarian_season_calls.view');

        return response()->json(['data' => $row]);
    }

    public function sendSeasonCall(Request $request, string $id): JsonResponse
    {
        $row = $this->agrarian->call($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.agrarian_season_calls.send');

        return response()->json(['data' => $this->agrarian->send($id, self::userId($request))]);
    }

    public function closeSeasonCall(Request $request, string $id): JsonResponse
    {
        $row = $this->agrarian->call($id);
        $this->entityInScope($request, $row['legal_entity_id'], 'payroll.agrarian_season_calls.close');
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->agrarian->close($id, $data['reason'] ?? null)]);
    }

    // ---------------------------------------------------------------- Apoyo

    /** @return list<string> razones sociales del alcance del permiso */
    private function entities(Request $request, string $permission): array
    {
        $q = DB::table('legal_entities');
        $this->scope->applyLegalEntity($q, $request, $permission, 'id');

        return array_values($q->pluck('id')->map(fn ($v) => (string) $v)->all());
    }

    /** @return list<string> relaciones laborales del alcance del permiso */
    private function employments(Request $request, string $permission): array
    {
        $q = DB::table('employments')->whereNull('deleted_at');
        $this->scope->applyEmployment($q, $request, $permission, 'id');

        return array_values($q->pluck('id')->map(fn ($v) => (string) $v)->all());
    }

    private function entityInScope(Request $request, string $legalEntityId, string $permission): void
    {
        $q = DB::table('legal_entities')->where('id', $legalEntityId);
        $this->scope->applyLegalEntity($q, $request, $permission, 'id');
        if (! $q->exists()) {
            throw new AyniException('not_found', 404);
        }
    }

    private function employmentInScope(Request $request, string $employmentId, string $permission): void
    {
        $q = DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at');
        $this->scope->applyEmployment($q, $request, $permission, 'id');
        if (! $q->exists()) {
            throw new AyniException('not_found', 404);
        }
    }

    /** @param array<array-key, mixed> $filter */
    private static function filterUuid(array $filter, string $key): ?string
    {
        $v = $filter[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1) {
            throw new AyniException('invalid_filter', 400, null, [['field' => 'filter['.$key.']', 'rule' => 'uuid', 'message' => (string) trans('validation.uuid', ['attribute' => $key])]]);
        }

        return $v;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stringify(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[$k] = is_array($v) ? array_map(fn ($x) => $x === null ? null : (string) $x, $v) : ($v === null ? null : (string) $v);
        }

        return $out;
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function page(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['page' => 1, 'per_page' => count($rows), 'total' => count($rows)]]);
    }
}
