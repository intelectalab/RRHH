<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Infrastructure\Models\ComplianceObligation;
use App\Modules\Compliance\Infrastructure\Models\EvidenceExport;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CUM-8 · Exportación de evidencia (inmutable) (tabla evidence_exports).
 *
 * @extends Factory<EvidenceExport>
 */
class EvidenceExportFactory extends Factory
{
    protected $model = EvidenceExport::class;

    public function definition(): array
    {
        return [
            'subject_type' => 'obligation',
            'subject_id' => fn (): string => (string) ComplianceObligation::factory()->createOne()->getKey(),
            'requested_by_user_id' => fn (): string => self::user(),
            'purpose' => 'Inspección',
            'manifest' => '{}',
            'manifest_sha256' => str_repeat('a', 64),
            'chain_heads' => '{}',
        ];
    }

    public static function user(): string
    {
        return (string) DB::table('users')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'email' => Str::random(10).'@example.test', 'display_name' => 'Usuario '.Str::random(4), 'status' => 'active',
        ]);
    }
}
