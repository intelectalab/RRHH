<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstChecklistTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-3 · Plantilla de lista de verificación (tabla sst_checklist_templates).
 *
 * @extends Factory<SstChecklistTemplate>
 */
class SstChecklistTemplateFactory extends Factory
{
    protected $model = SstChecklistTemplate::class;

    public function definition(): array
    {
        return ['name' => 'Lista '.Str::random(6), 'inspection_kind' => 'planned', 'items' => json_encode([['key' => 'k1', 'label' => 'Ítem', 'required' => false]]), 'status' => 'active'];
    }
}
