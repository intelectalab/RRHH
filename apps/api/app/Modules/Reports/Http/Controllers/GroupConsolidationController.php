<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Reports\Application\GroupConsolidation;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Time\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * PAI-4 · GET /reports/group-consolidation: dotación y costo del grupo en una moneda de reporte.
 */
final class GroupConsolidationController extends Controller
{
    public function __construct(private readonly GroupConsolidation $report) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['currency' => ['sometimes', 'string', 'size:3'], 'as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $currency = strtoupper((string) ($data['currency'] ?? DB::table('current_tenant')->value('default_currency') ?? ''));
        $permissions = $request->attributes->get('effective_permissions');
        $withCost = $permissions instanceof EffectivePermissions && $permissions->has('payroll.periods.view');

        return response()->json(['data' => $this->report->build($currency, (string) ($data['as_of'] ?? LocalDate::string()), $withCost)]);
    }
}
