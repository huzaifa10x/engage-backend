<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\WhatsApp\Enums\CoexistenceStatus;
use App\Domain\WhatsApp\Enums\OnboardingType;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A registered business number. `max_mps` and `capabilities` are read by the outbound queue
 * and the UI: coexistence numbers are fixed at 20 mps by Meta (we send at most 15) and lose app
 * broadcast lists / groups.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $waba_account_id
 * @property string $phone_number_id
 * @property ?string $display_phone_number
 * @property ?array{welcome_enabled?: bool, welcome_flow_id?: ?string, ice_breakers?: list<array{text: string, flow_id: ?string}>, synced_at?: ?string} $conversational_automation
 * @property ?string $verified_name
 * @property ?string $quality_rating
 * @property ?string $messaging_limit_tier
 * @property PhoneNumberStatus $status
 * @property OnboardingType $onboarding_type
 * @property CoexistenceStatus $coexistence_status
 * @property int $max_mps
 * @property ?array<string, mixed> $capabilities
 * @property ?string $pin_secret_id
 * @property ?Carbon $app_sync_expires_at
 * @property ?Carbon $registered_at
 * @property ?string $name_status
 * @property ?string $platform_type
 * @property ?string $oba_status
 * @property ?Carbon $register_locked_until
 * @property ?string $test_wamid
 * @property ?Carbon $test_sent_at
 * @property ?Carbon $test_delivered_at
 * @property ?Carbon $last_webhook_at
 * @property ?string $billing_confirmed_by
 * @property ?Carbon $billing_confirmed_at
 * @property ?list<string> $health_problems
 * @property ?Carbon $health_checked_at
 * @property ?string $portfolio_id the business portfolio (meta_business_id): BSUIDs belong to one portfolio
 * @property ?WabaAccount $wabaAccount
 */
class PhoneNumber extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'tenant_id', 'waba_account_id', 'phone_number_id', 'display_phone_number', 'e164', 'verified_name', 'name_status',
        'quality_rating', 'messaging_limit_tier', 'throughput_level', 'code_verification_status', 'platform_type',
        'is_official_business_account', 'is_on_biz_app', 'status', 'onboarding_type', 'coexistence_status',
        'app_sync_started_at', 'app_sync_expires_at', 'max_mps', 'capabilities', 'pin_secret_id', 'registered_at', 'last_synced_at',
        'oba_status', 'register_locked_until', 'test_wamid', 'test_sent_at', 'test_delivered_at', 'last_webhook_at',
        'billing_confirmed_by', 'billing_confirmed_at', 'health_problems', 'health_checked_at', 'portfolio_id',
    ];

    protected $hidden = ['pin_secret_id'];

    /** A number takes its WhatsApp account's business portfolio (BSUIDs are scoped to it). */
    protected static function booted(): void
    {
        static::saving(function (PhoneNumber $number): void {
            if ($number->portfolio_id === null && (string) $number->waba_account_id !== '') {
                $number->portfolio_id = WabaAccount::query()->whereKey($number->waba_account_id)->value('meta_business_id');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => PhoneNumberStatus::class,
            'onboarding_type' => OnboardingType::class,
            'coexistence_status' => CoexistenceStatus::class,
            'is_official_business_account' => 'boolean',
            'is_on_biz_app' => 'boolean',
            'business_username_checked_at' => 'datetime',
            'capabilities' => 'array',
            'conversational_automation' => 'array',
            'max_mps' => 'integer',
            'app_sync_started_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'app_sync_expires_at' => 'datetime',
            'register_locked_until' => 'datetime',
            'test_sent_at' => 'datetime',
            'test_delivered_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'billing_confirmed_at' => 'datetime',
            'health_problems' => 'array',
            'health_checked_at' => 'datetime',
            'registered_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'attention_since' => 'datetime',
            'attention_detail' => 'array',
        ];
    }

    /** Meta's display form, always with a leading "+" (some numbers come back as "-971 …" or "971 …"). */
    public static function displayFormat(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        $v = (string) preg_replace('/^[\s\-–—+]+/u', '', $v);

        return $v === '' ? null : (ctype_digit($v[0]) ? '+'.$v : $v);
    }

    /** @return Attribute<?string, ?string> */
    protected function displayPhoneNumber(): Attribute
    {
        return Attribute::make(get: fn (?string $value) => self::displayFormat($value), set: fn (?string $value) => self::displayFormat($value));
    }

    /** @return BelongsTo<WabaAccount, $this> */
    public function wabaAccount(): BelongsTo
    {
        return $this->belongsTo(WabaAccount::class);
    }

    /** @param Builder<self> $query */
    public function scopeConnected(Builder $query): void
    {
        $query->where('status', PhoneNumberStatus::Connected);
    }

    public function isCoexistence(): bool
    {
        return $this->onboarding_type === OnboardingType::Coexistence;
    }

    /** @return array<string, bool> */
    public static function capabilitiesFor(OnboardingType $type): array
    {
        $coexistence = $type === OnboardingType::Coexistence;

        return [
            'broadcasts' => true,
            'app_broadcast_lists' => ! $coexistence,  // read-only in the app after coexistence onboarding
            'groups' => ! $coexistence,
            'calls' => ! $coexistence,
            'deregister' => ! $coexistence,           // coexistence offboards from the app, not the API
            'app_echoes' => $coexistence,
        ];
    }
}
