<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Crm\Services\LostReasons;
use App\Domain\Tenancy\Enums\DateFormat;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Domain\Tenancy\TenantContext;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A client business (workspace). Global table — rows are protected by RLS so a user can only
 * see tenants they are a member of (or the active tenant).
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property TenantStatus $status
 * @property string $timezone
 * @property DateFormat $date_format
 * @property string $locale
 * @property string $currency
 * @property ?string $country
 * @property ?string $billing_email
 * @property ?string $legal_name
 * @property ?string $tax_trn
 * @property ?string $stripe_customer_id
 * @property ?string $website
 * @property ?string $phone
 * @property ?string $industry
 * @property ?string $company_size
 * @property ?string $address_line1
 * @property ?string $address_line2
 * @property ?string $city
 * @property ?string $region
 * @property ?string $postal_code
 * @property array<string, mixed>|null $settings
 * @property ?Carbon $deletion_requested_at the Owner asked to delete the workspace (item 14)
 * @property ?Carbon $deletion_scheduled_for deleted then unless cancelled
 * @property ?string $deletion_requested_by user id
 */
class Tenant extends Model
{
    protected static function booted(): void
    {
        // Every workspace starts with the default lost reasons (handoff IV.3), however it was created.
        static::created(function (Tenant $tenant): void {
            app(TenantContext::class)->run($tenant, fn () => LostReasons::seedDefaults((string) $tenant->getKey()));
        });
    }

    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /** @var array<string, mixed> Defaults before the row is read back (a new workspace reads dates day-first). */
    protected $attributes = ['date_format' => 'dmy'];

    protected $fillable = [
        'name', 'slug', 'status', 'timezone', 'date_format', 'locale', 'currency', 'country',
        'billing_email', 'settings', 'created_by_user_id', 'legal_name', 'tax_trn', 'stripe_customer_id',
        'website', 'phone', 'industry', 'company_size', 'address_line1', 'address_line2', 'city', 'region', 'postal_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'date_format' => DateFormat::class,
            'settings' => 'array',
            'suspended_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'deletion_scheduled_for' => 'datetime',
        ];
    }

    /**
     * Relation is constrained by tenant_id already — skip the context scope (RLS still applies).
     *
     * @return HasMany<TenantMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * The single live (trialing/active/past_due) subscription — unique per tenant in the DB.
     *
     * @return HasOne<Subscription, $this>
     */
    public function liveSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('status', array_map(fn (SubscriptionStatus $s) => $s->value, SubscriptionStatus::live()));
    }

    protected static function newFactory(): TenantFactory
    {
        return TenantFactory::new();
    }
}
