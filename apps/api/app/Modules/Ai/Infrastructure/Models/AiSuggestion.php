<?php

namespace App\Modules\Ai\Infrastructure\Models;

use App\Modules\Ai\Database\Factories\AiSuggestionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * IAR-4 · Borrador o sugerencia de IA. Los casos de uso escriben por AiDrafts; el modelo existe para las pruebas de
 * aislamiento y las fábricas.
 *
 * @property string $id
 * @property string $status
 */
class AiSuggestion extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AiSuggestionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'ai_suggestions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AiSuggestionFactory
    {
        return AiSuggestionFactory::new();
    }
}
