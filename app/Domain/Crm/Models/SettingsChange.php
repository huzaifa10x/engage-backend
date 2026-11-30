<?php

declare(strict_types=1);

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One saved change on a settings page (handoff VIII.1), shown as "Last changed by [name], [time]".
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $page stages | lost_reasons | fields | hours
 * @property ?string $membership_id
 * @property ?string $user_name
 * @property string $summary
 * @property Carbon $changed_at
 */
class SettingsChange extends Model
{
    use BelongsToTenant, HasUuids;

    public const PAGES = ['stages', 'lost_reasons', 'fields', 'hours'];

    public $timestamps = false;

    protected $table = 'settings_changes';

    protected $fillable = ['tenant_id', 'page', 'membership_id', 'user_name', 'summary', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }
}
