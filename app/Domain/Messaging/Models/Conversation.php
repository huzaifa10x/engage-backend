<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Events\ConversationAssigned;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One thread per business number × contact (WhatsApp model). Carries the customer service
 * window: free-form messages are only allowed while window_expires_at is in the future.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $phone_number_id
 * @property string $contact_id
 * @property ConversationStatus $status
 * @property ?string $assigned_membership_id
 * @property ?string $assigned_team_id the inbox team it was given to (InboxTeam)
 * @property int $unread_count
 * @property ?Carbon $last_message_at
 * @property ?Carbon $last_inbound_at
 * @property ?Carbon $window_expires_at
 * @property ?Carbon $closed_at
 * @property ?string $handler bot | human | null — who answers right now (see Chatbots)
 * @property ?string $bot_state running | handed_off | completed | abandoned | stopped
 * @property ?Contact $contact
 * @property ?PhoneNumber $phoneNumber
 */
class Conversation extends Model
{
    use BelongsToTenant, HasUuids;

    /** Assignment changes are pushed to the people whose chat list changes (ConversationAssigned). */
    protected static function booted(): void
    {
        static::updated(function (self $c): void {
            if ($c->wasChanged('assigned_membership_id')) {
                ConversationAssigned::dispatch((string) $c->tenant_id, (string) $c->id, (string) $c->phone_number_id, $c->getOriginal('assigned_membership_id'), $c->assigned_membership_id);
            }
        });
    }

    protected $attributes = [
        'status' => 'open',
        'unread_count' => 0,
    ];

    protected $fillable = [
        'tenant_id', 'phone_number_id', 'contact_id', 'status', 'assigned_membership_id', 'assigned_team_id', 'unread_count', 'last_message_at',
        'last_message_preview', 'last_message_direction', 'last_inbound_at', 'window_expires_at', 'closed_at',
        'reply_state', 'needs_reply_since', 'reply_due_at', 'after_hours', 'ad_lead', 'opened_at', 'held_until', 'away_sent_for', 'window_alert_sent_at', 'pinned_enquiry_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'window_expires_at' => 'datetime',
            'last_auto_reply_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'needs_reply_since' => 'datetime',
            'reply_due_at' => 'datetime',
            'opened_at' => 'datetime',
            'after_hours' => 'boolean',
            'held_until' => 'datetime',
            'away_sent_for' => 'datetime',
            'window_alert_sent_at' => 'datetime',
            'ad_lead' => 'boolean',
            'auto_reply_enabled' => 'boolean',
            'closed_at' => 'datetime',
            'handler_changed_at' => 'datetime',
        ];
    }

    public function isWindowOpen(): bool
    {
        return $this->window_expires_at !== null && $this->window_expires_at->isFuture();
    }

    /**
     * May a normal (free-form) message be sent in this conversation right now?
     *
     * The rule is the 24-hour customer service window: open → yes, closed → only a template.
     * An opted-out contact is not messaged by the business, but a customer who writes to us
     * AFTER opting out has started that conversation themselves, so we may answer them inside the
     * window it opened. The message that opted them out (STOP) does not count: it arrived before
     * the opt-out was recorded. Templates, campaigns and automations stay blocked for them.
     */
    public function acceptsFreeFormFrom(Contact $contact): bool
    {
        if (! $this->isWindowOpen()) {
            return false;
        }
        if (! $contact->isOptedOut((string) $this->phone_number_id)) {
            return true;
        }
        $at = $contact->optedOutAt((string) $this->phone_number_id);

        return $this->last_inbound_at !== null && $at !== null && $this->last_inbound_at->gt($at);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /** @return BelongsTo<PhoneNumber, $this> */
    public function phoneNumber(): BelongsTo
    {
        return $this->belongsTo(PhoneNumber::class);
    }

    /** @return BelongsTo<TenantMembership, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'assigned_membership_id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
