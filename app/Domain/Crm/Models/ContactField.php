<?php

declare(strict_types=1);

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $key
 * @property string $label
 * @property string $type
 * @property ?list<string> $options
 * @property ?array<string, mixed> $rules
 * @property ?string $group heading the field sits under on the contact record
 * @property ?string $help shown on hover
 * @property bool $required an empty value shows as Missing (never blocks saving)
 * @property bool $show_in_inbox shown in the Inbox panel and the phone's contact sheet
 * @property int $position field order
 */
class ContactField extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'contact_fields';

    protected $fillable = ['tenant_id', 'key', 'label', 'type', 'options', 'rules', 'group', 'help', 'required', 'show_in_inbox', 'position'];

    protected function casts(): array
    {
        return ['options' => 'array', 'rules' => 'array', 'required' => 'boolean', 'show_in_inbox' => 'boolean', 'position' => 'integer'];
    }
}
