<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\CorrectiveActionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-4 · Medida correctiva o preventiva (tabla corrective_actions). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CorrectiveAction extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CorrectiveActionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'corrective_actions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CorrectiveActionFactory
    {
        return CorrectiveActionFactory::new();
    }
}
