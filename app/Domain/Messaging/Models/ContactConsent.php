<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A contact's marketing consent for one WhatsApp number (Inbox and CRM handoff VI.2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $contact_id
 * @property string $phone_number_id
 * @property string $state opted_in | opted_out | unknown
 * @property ?string $source
 * @property ?string $detail
 * @property ?string $membership_id
 * @property ?Carbon $changed_at
 */
class ContactConsent extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'contact_consents';

    protected $fillable = ['tenant_id', 'contact_id', 'phone_number_id', 'state', 'source', 'detail', 'membership_id', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }
}
