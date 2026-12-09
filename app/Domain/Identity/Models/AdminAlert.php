<?php

declare(strict_types=1);

namespace App\Domain\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An in-app alert for one platform admin (the bell in the Super Admin), sent alongside the
 * email for the same event. Platform-only table (RLS: bypass).
 *
 * @property string $id
 * @property string $platform_admin_id
 * @property string $kind
 * @property string $title
 * @property string $body
 * @property ?string $path
 * @property ?Carbon $read_at
 * @property Carbon $created_at
 */
final class AdminAlert extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['platform_admin_id', 'kind', 'title', 'body', 'path', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
