<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\ReviewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla reviews. Evaluación de un evaluador sobre un evaluado (DES-3 · DES-4 · ME-26).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class Review extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReviewFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'reviews';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReviewFactory
    {
        return ReviewFactory::new();
    }
}
