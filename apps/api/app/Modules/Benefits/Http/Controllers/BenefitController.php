<?php

namespace App\Modules\Benefits\Http\Controllers;

use App\Modules\Benefits\Application\BenefitCatalog;
use App\Modules\Benefits\Application\BenefitCharges;
use App\Modules\Benefits\Domain\BenefitStateMachine as M;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * BNF-1 · Catálogo de beneficios con planes y reglas de elegibilidad (BNF-2) · ventanas de inscripción · BNF-5 ·
 * costo de beneficios por unidad. El costo para la empresa solo viaja con benefits.benefits.cost.view.
 */
final class BenefitController extends BenefitsController
{
    public function __construct(private readonly BenefitCatalog $catalog, private readonly BenefitCharges $charges) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->costs($this->catalog->list($this->filters($request)), $request));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->costs([$this->catalog->show($id)], $request)[0]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->costs([$this->catalog->create($request->all(), $this->userId($request))], $request)[0], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->costs([$this->catalog->update($id, $request->all())], $request)[0]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->one($this->costs([$this->catalog->transition($id, M::ARCHIVE, $this->reason($request))], $request)[0]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return $this->one($this->costs([$this->catalog->transition($id, M::RESTORE, null)], $request)[0]);
    }

    public function windows(Request $request): JsonResponse
    {
        return $this->many($this->catalog->windows($this->filters($request)));
    }

    public function showWindow(string $id): JsonResponse
    {
        return $this->one($this->catalog->showWindow($id));
    }

    public function storeWindow(Request $request): JsonResponse
    {
        return $this->one($this->catalog->saveWindow(null, $request->all()), 201);
    }

    public function updateWindow(Request $request, string $id): JsonResponse
    {
        return $this->one($this->catalog->saveWindow($id, $request->all()));
    }

    public function archiveWindow(string $id): JsonResponse
    {
        return $this->one($this->catalog->archiveWindow($id));
    }

    /** BNF-5 · Costo de beneficios por unidad (con permiso de costo; la lectura queda registrada). */
    public function costByUnit(Request $request): JsonResponse
    {
        $asOf = $request->query('as_of');
        $entity = $request->query('legal_entity_id');
        $date = is_string($asOf) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) === 1 ? $asOf : LocalDate::string();
        $report = $this->charges->costByUnit($date, is_string($entity) && $entity !== '' ? $entity : null);
        // Regla 7 · La lectura del costo de beneficios queda en el registro de accesos.
        DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $this->userId($request), 'access_kind' => 'api',
            'data_category' => 'other', 'entity_type' => 'BenefitCostReport', 'fields' => '{employer_cost,employee_cost}', 'ip' => $request->ip(),
            'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);

        return $this->one($report);
    }

    /**
     * Quita el costo para la empresa (también el de cada plan) sin permiso y registra la lectura con permiso.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function costs(array $rows, Request $request): array
    {
        $can = $this->permissions($request)->has('benefits.benefits.cost.view');
        $rows = $this->sensitiveMany('Benefit', $rows, $request);
        if (! $can) {
            foreach ($rows as $i => $r) {
                $rows[$i]['plans'] = array_map(function (array $p): array {
                    unset($p['cost_employer']);

                    return $p;
                }, is_array($r['plans'] ?? null) ? $r['plans'] : []);
            }
        }

        return $rows;
    }
}
