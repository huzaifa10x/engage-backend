<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\WhatsApp\Enums\MarketingMessagesStatus;
use App\Domain\WhatsApp\Enums\WabaStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $waba_id
 * @property ?string $access_token_id
 * @property ?string $name
 * @property ?string $business_name
 * @property WabaStatus $status
 * @property bool $is_subscribed_to_webhooks
 * @property ?Carbon $connected_at
 * @property ?Carbon $disconnected_at
 * @property ?MetaAccessToken $accessToken
 * @property ?MarketingMessagesStatus $mm_status
 * @property ?Carbon $mm_status_synced_at
 * @property ?Carbon $mm_requested_at
 * @property ?Carbon $mm_onboarded_at
 * @property ?Carbon $permission_error_at
 * @property ?array<string, mixed> $permission_error
 * @property ?bool $events_permission
 * @property ?Carbon $events_permission_checked_at
 * @property string $connection_type signup (the customer's token) | own (a portfolio token, Super Admin)
 * @property ?string $platform_token_id
 * @property ?Carbon $subscription_checked_at
 */
class WabaAccount extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'tenant_id', 'waba_id', 'access_token_id', 'name', 'meta_business_id', 'business_name', 'currency', 'timezone_id',
        'message_template_namespace', 'account_review_status', 'ban_state', 'health_status', 'capabilities', 'status',
        'is_subscribed_to_webhooks', 'connected_at', 'disconnected_at', 'disconnect_reason', 'last_synced_at',
        'mm_status', 'mm_meta_status', 'mm_terms_status', 'mm_consent_source', 'mm_requested_at', 'mm_request_error',
        'mm_onboarded_at', 'mm_status_synced_at', 'permission_error_at', 'permission_error', 'events_permission', 'events_permission_checked_at',
        'connection_type', 'platform_token_id', 'subscription_checked_at',
    ];

    /** The account's numbers follow its business portfolio (PhoneNumber::$portfolio_id). */
    protected static function booted(): void
    {
        static::saved(function (WabaAccount $waba): void {
            if ($waba->wasChanged('meta_business_id') && $waba->meta_business_id !== null) {
                PhoneNumber::query()->where('waba_account_id', $waba->id)->update(['portfolio_id' => $waba->meta_business_id]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => WabaStatus::class,
            'health_status' => 'array',
            'capabilities' => 'array',
            'is_subscribed_to_webhooks' => 'boolean',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'attention_since' => 'datetime',
            'permission_error_at' => 'datetime',
            'permission_error' => 'array',
            'events_permission' => 'boolean',
            'events_permission_checked_at' => 'datetime',
            'subscription_checked_at' => 'datetime',
            'attention_detail' => 'array',
            'mm_status' => MarketingMessagesStatus::class,
            'mm_requested_at' => 'datetime',
            'mm_onboarded_at' => 'datetime',
            'mm_status_synced_at' => 'datetime',
        ];
    }

    /** Connected by 10X Digital with a portfolio token (Super Admin › Own numbers), not by the signup popup. */
    public function isOwn(): bool
    {
        return $this->getAttribute('connection_type') === 'own';
    }

    /** @return BelongsTo<MetaAccessToken, $this> */
    public function accessToken(): BelongsTo
    {
        return $this->belongsTo(MetaAccessToken::class, 'access_token_id');
    }

    /** Marketing templates sent from this account go through the Marketing Messages API. */
    public function usesMarketingMessagesApi(): bool
    {
        return ($this->mm_status ?? MarketingMessagesStatus::NotStarted)->sendsThroughMmApi();
    }

    /** @return HasMany<PhoneNumber, $this> */
    public function phoneNumbers(): HasMany
    {
        // chaperone(): each loaded number knows its account without another query (PhoneNumberResource reads it).
        return $this->hasMany(PhoneNumber::class)->chaperone('wabaAccount');
    }
}
