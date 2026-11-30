<?php

declare(strict_types=1);

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the phone clean-up could not decide on its own (handoff VIII.2): a number that can't be
 * converted, or two contacts that may be the same person.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $contact_id
 * @property ?string $other_contact_id
 * @property string $reason invalid_number | possible_duplicate
 * @property ?string $detail
 * @property ?Carbon $resolved_at
 * @property ?string $resolution merged | kept | fixed
 */
class ContactReview extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'contact_reviews';

    protected $fillable = ['tenant_id', 'contact_id', 'other_contact_id', 'reason', 'detail', 'resolved_at', 'resolution', 'resolved_by_membership_id'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }
}
