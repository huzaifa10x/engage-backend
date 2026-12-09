<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A system-user token for one of our own business portfolios (Connect own number, Super Admin).
 * The token itself lives in SecretStore (secret_id) and is read only by WhatsappCredentials.
 * Platform-only: read and written inside a TenantContext bypass.
 *
 * @property string $id
 * @property string $label
 * @property string $secret_id
 * @property string $masked
 * @property ?string $meta_app_id
 * @property ?string $system_user_id
 * @property ?list<string> $scopes
 * @property ?list<string> $waba_ids
 * @property string $status
 * @property ?array{message: string, code: ?string, at: string} $last_error
 * @property ?Carbon $last_checked_at
 * @property ?string $created_by
 */
class PlatformMetaToken extends Model
{
    use HasUuids;

    protected $fillable = ['label', 'secret_id', 'masked', 'meta_app_id', 'system_user_id', 'scopes', 'waba_ids', 'status', 'last_error', 'last_checked_at', 'created_by'];

    protected $hidden = ['secret_id'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'waba_ids' => 'array',
            'last_error' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }

    /** EAAJ…x9F2: enough to tell tokens apart, never enough to use one. */
    public static function mask(string $token): string
    {
        return mb_substr($token, 0, 4).'…'.mb_substr($token, -4);
    }
}
