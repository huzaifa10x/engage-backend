<?php

declare(strict_types=1);

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A reason agents pick when a deal moves to Lost (handoff IV.3). The deal stores the reason's text;
 * one typed under Other is stored as "Other: …".
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property int $position
 */
class LostReason extends Model
{
    use BelongsToTenant, HasUuids;

    /** Default reasons for a new workspace. */
    public const DEFAULTS = ['Price too high', 'Chose another company', 'No reply from the customer', 'Not available on their dates', 'Not a real enquiry'];

    /** Stored on Lost deals that were closed before reasons were asked for, or by an automation. */
    public const NONE = 'No reason recorded';

    public const OTHER_PREFIX = 'Other: ';

    protected $table = 'lost_reasons';

    protected $fillable = ['tenant_id', 'name', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
