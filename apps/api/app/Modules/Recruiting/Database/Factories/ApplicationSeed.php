<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\JobRequisition;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Postulación mínima (vacante, candidato y postulación) para las fábricas de entrevistas y ofertas.
 */
final class ApplicationSeed
{
    public static function create(?string $requisitionId = null, string $status = 'active'): string
    {
        $tenant = TenancyScope::requireTenant();
        $requisitionId ??= (string) JobRequisition::factory()->create()->getKey();
        $candidate = (string) DB::table('candidates')->insertGetId(['tenant_id' => $tenant, 'first_names' => 'Lucía',
            'surnames' => 'Ramos '.Str::random(5), 'email' => 'lucia.'.Str::lower(Str::random(8)).'@example.com', 'source' => 'manual']);

        return (string) DB::table('applications')->insertGetId(['tenant_id' => $tenant, 'candidate_id' => $candidate,
            'job_requisition_id' => $requisitionId, 'status' => $status]);
    }
}
