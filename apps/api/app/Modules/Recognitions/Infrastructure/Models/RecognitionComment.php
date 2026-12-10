<?php

namespace App\Modules\Recognitions\Infrastructure\Models;

use App\Modules\Recognitions\Database\Factories\RecognitionCommentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REC-3 · Comentario del muro (tabla recognition_comments), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class RecognitionComment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RecognitionCommentFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'recognition_comments';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RecognitionCommentFactory
    {
        return RecognitionCommentFactory::new();
    }
}
