<?php

namespace App\Modules\Communications\Infrastructure\Models;

use App\Modules\Communications\Database\Factories\AnnouncementFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CIN-1 · Publicación de comunicación interna (tabla posts).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Announcement extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AnnouncementFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'posts';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AnnouncementFactory
    {
        return AnnouncementFactory::new();
    }
}
