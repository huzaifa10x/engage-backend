<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Access\PhoneVisibility;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Messaging\Enums\ConsentState;
use App\Domain\Messaging\Services\ContactConsents;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Support\Database\PgTextArray;
use App\Support\Phone\PhoneNumbers;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A WhatsApp user as seen by one workspace. Identified by phone (wa_id), BSUID, or both.
 *
 * @property string $id
 * @property string $tenant_id
 * @property ?string $wa_id
 * @property ?string $bsuid
 * @property ?string $parent_bsuid stored only (parent BSUIDs need enrolment through Meta)
 * @property ?string $bsuid_portfolio_id the business portfolio the BSUID belongs to
 * @property ?list<array{bsuid: string, portfolio_id?: ?string, until: string}> $bsuid_history previous BSUIDs, never sent to again
 * @property ?string $phone_source webhook | contact_request | import | manual
 * @property ?Carbon $username_seen_at
 * @property ?string $country
 * @property ?string $username
 * @property ?string $source_detail the link that brought the contact in (source wa_link)
 * @property ?string $profile_name
 * @property ?string $name
 * @property ?string $email
 * @property ?array<string, mixed> $custom_fields
 * @property list<string> $tags
 * @property string $source
 * @property ?string $synced_from_phone_number_id
 * @property ?PhoneNumber $syncedFrom
 * @property ConsentState $consent_state
 * @property ?Carbon $opted_out_at
 * @property ?Carbon $consent_requested_at
 * @property bool $marketing_opted_out
 * @property ?Carbon $last_inbound_at
 * @property ?string $stage_id
 * @property ?Carbon $stage_changed_at
 * @property ?Carbon $last_marketing_at when the last marketing campaign message went to this contact
 * @property ?CrmStage $stage
 * @property ?array<string, mixed> $contact_permission how the person agreed to be contacted (3.5)
 * @property-read mixed $last_activity_at selected by the Contacts list query (latest activity)
 */
class Contact extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    /** Set while the contact is shown inside a chat: the phone follows that number's 30-day rule (PhoneSightings). */
    public ?string $viewedOnNumberId = null;

    /** Mirror the column defaults so freshly created models are complete without a refetch. */
    protected $attributes = [
        'source' => 'inbound',
        'consent_state' => 'unknown',
        'marketing_opted_out' => false,
    ];

    protected $fillable = [
        'tenant_id', 'wa_id', 'bsuid', 'parent_bsuid', 'username', 'profile_name', 'name', 'email', 'custom_fields', 'tags', 'source',
        'consent_state', 'opted_in_at', 'opted_out_at', 'consent_requested_at', 'marketing_opted_out', 'last_inbound_at', 'synced_from_phone_number_id',
        'company', 'job_title', 'city', 'country', 'language', 'lead_status', 'owner_membership_id', 'contact_permission',
        'bsuid_portfolio_id', 'phone_source', 'username_seen_at', 'bsuid_history',
    ];

    /** A phone always says where it came from: webhook, contact_request, import or manual. */
    protected static function booted(): void
    {
        static::saving(function (Contact $contact): void {
            if ($contact->wa_id !== null && ($contact->phone_source === null || $contact->isDirty('wa_id') && ! $contact->isDirty('phone_source'))) {
                $contact->phone_source = match ($contact->source) {
                    'import' => 'import',
                    'inbound', 'echo', 'history', 'app_sync' => 'webhook',
                    default => 'manual',
                };
            }
        });
    }

    /**
     * The contact's current CRM pipeline stage. Changed only through EnquiryStages: the current enquiry's stage (history kept).
     *
     * @return BelongsTo<CrmStage, $this>
     */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(CrmStage::class, 'stage_id');
    }

    /**
     * The number whose WhatsApp Business app this contact was synced from, if it came from a sync.
     *
     * @return BelongsTo<PhoneNumber, $this>
     */
    public function syncedFrom(): BelongsTo
    {
        return $this->belongsTo(PhoneNumber::class, 'synced_from_phone_number_id');
    }

    protected function casts(): array
    {
        return [
            'custom_fields' => 'array',
            'contact_permission' => 'array',
            'tags' => PgTextArray::class,
            'consent_state' => ConsentState::class,
            'opted_in_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'consent_requested_at' => 'datetime',
            'marketing_opted_out' => 'boolean',
            'last_inbound_at' => 'datetime',
            // Growth Hub projection (written only by EvidenceRecorder).
            'acquisition_original' => 'array',
            'acquisition_latest' => 'array',
            'first_tracked_enquiry_at' => 'datetime',
            'stage_changed_at' => 'datetime',
            'last_marketing_at' => 'datetime',
            'username_seen_at' => 'datetime',
            'bsuid_history' => 'array',
        ];
    }

    /**
     * The name shown everywhere (brief IV.1): saved name → WhatsApp profile name → @username →
     * phone (masked for teammates who may not see numbers) → "WhatsApp user · <country>".
     * Never the BSUID.
     */
    public function displayName(): string
    {
        return $this->name ?? $this->profile_name ?? ($this->username !== null ? '@'.ltrim($this->username, '@') : null)
            ?? ($this->wa_id ? (string) app(PhoneVisibility::class)->show($this->wa_id) : null)
            ?? 'WhatsApp user'.(($country = self::countryLabel($this->country ?? self::bsuidCountry($this->bsuid))) !== null ? ' · '.$country : '');
    }

    /** Is a phone number known for this contact (it may still be masked for some teammates)? */
    public function phoneKnown(): bool
    {
        return $this->wa_id !== null;
    }

    /** The country code a BSUID starts with ("AE.1349…" → "AE"). */
    public static function bsuidCountry(?string $bsuid): ?string
    {
        return $bsuid !== null && preg_match('/^([A-Za-z]{2})\./', $bsuid, $m) === 1 ? strtoupper($m[1]) : null;
    }

    /** A short country name for a code ("AE" → "UAE"); anything that is not a code is shown as typed. */
    public static function countryLabel(?string $country): ?string
    {
        if ($country === null || trim($country) === '') {
            return null;
        }
        $code = strtoupper(trim($country));
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return $country;
        }
        $short = ['AE' => 'UAE', 'US' => 'USA', 'GB' => 'UK'];
        $name = $short[$code] ?? (class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : '');

        return $name !== '' && $name !== $code ? $name : $code;
    }

    /**
     * The customer's BSUID changed (user_changed_user_id / user_changed_number / user_id_update):
     * the old one moves to the history and is never sent to again.
     */
    public function swapBsuid(string $new, ?string $portfolioId): void
    {
        if ($this->bsuid === $new) {
            return;
        }
        $history = $this->bsuid_history ?? [];
        if ($this->bsuid !== null) {
            $history[] = ['bsuid' => $this->bsuid, 'portfolio_id' => $this->bsuid_portfolio_id, 'until' => now()->toIso8601String()];
        }
        $this->forceFill(['bsuid' => $new, 'bsuid_portfolio_id' => $portfolioId ?? $this->bsuid_portfolio_id, 'bsuid_history' => $history]);
    }

    /**
     * May this contact receive a business-initiated message of this template category?
     * Never to someone who opted out (STOP) or stopped marketing in WhatsApp. Marketing also needs a
     * recorded opt-in, unless the sender chose to include contacts who have not opted in
     * ($requireMarketingOptIn = false: a campaign's "Include contacts who have not opted in").
     *
     * @return ?string null when allowed, otherwise the reason it is not
     */
    /**
     * Why a template may not go to this contact (null: it may). Marketing: never to anyone who opted
     * out (STOP) or stopped marketing messages in WhatsApp; Unknown and opted-in contacts receive it.
     * Utility and authentication templates (order updates, codes) go to every contact with a number.
     */
    public function campaignBlocker(?string $category, bool $optedInOnly = false, ?string $numberId = null): ?string
    {
        if ($this->wa_id === null && $this->bsuid === null) {
            return 'No WhatsApp number';
        }
        // One-tap, zero-tap and copy-code authentication templates still need the phone number.
        if (strtoupper((string) $category) === 'AUTHENTICATION' && $this->wa_id === null) {
            return 'Needs a phone number';
        }
        // A BSUID-only contact can only be messaged from a number of the BSUID's business portfolio.
        if ($numberId !== null && $this->wa_id === null && $this->bsuid_portfolio_id !== null
            && ($ours = self::numberPortfolio($numberId)) !== null && $ours !== $this->bsuid_portfolio_id) {
            return 'Another business portfolio';
        }
        if (strtoupper((string) $category) === 'MARKETING') {
            $state = ContactConsents::stateFor($this, $numberId);
            if ($state === ConsentState::OptedOut) {
                return 'Opted out';
            }
            if ($this->marketing_opted_out) {
                return 'Opted out of marketing';
            }
            if ($numberId !== null && $state !== ConsentState::OptedIn && $this->customerOfAnotherNumber($numberId)) {
                return 'Customer of another number';
            }
            if ($optedInOnly && $state !== ConsentState::OptedIn) {
                return 'No consent record (this campaign sends only to opted-in contacts)';
            }
        }

        return null;
    }

    /** @var array<string, ?string> number id → business portfolio, loaded once per request */
    private static array $numberPortfolios = [];

    private static function numberPortfolio(string $numberId): ?string
    {
        if (! array_key_exists($numberId, self::$numberPortfolios)) {
            self::$numberPortfolios[$numberId] = PhoneNumber::query()->whereKey($numberId)->value('portfolio_id');
        }

        return self::$numberPortfolios[$numberId];
    }

    /**
     * Consent for marketing, in three states: opted_in (a recorded opt-in), opted_out (STOP, the
     * WhatsApp setting, manual, or "No" to the consent question) or unknown (no record either way).
     */
    public function marketingConsent(?string $numberId = null): string
    {
        $state = ContactConsents::stateFor($this, $numberId);

        return match (true) {
            $state === ConsentState::OptedOut || $this->marketing_opted_out => 'opted_out',
            $state === ConsentState::OptedIn => 'opted_in',
            default => 'unknown',
        };
    }

    /** Opted out of this number (handoff VI.2); without a number, the contact's summary. */
    public function isOptedOut(?string $numberId = null): bool
    {
        return ContactConsents::stateFor($this, $numberId) === ConsentState::OptedOut;
    }

    /** Chats with another of the workspace's numbers and never with this one. */
    public function customerOfAnotherNumber(string $numberId): bool
    {
        $numbers = DB::table('conversations')->where('contact_id', $this->id)->distinct()->pluck('phone_number_id')->map(fn ($v) => (string) $v)->all();

        return $numbers !== [] && ! in_array($numberId, $numbers, true);
    }

    /** @var array<string, string>|null phone number id → consent state, loaded once */
    private ?array $consentByNumber = null;

    /** @return array<string, string> */
    public function consentByNumber(): array
    {
        return $this->consentByNumber ??= ContactConsent::query()->where('contact_id', $this->id)->pluck('state', 'phone_number_id')
            ->mapWithKeys(fn ($state, $number) => [(string) $number => (string) $state])->all();
    }

    public function forgetConsentByNumber(): void
    {
        $this->consentByNumber = null;
    }

    /** When the contact opted out of this number (its own record), or of everything. */
    public function optedOutAt(?string $numberId = null): ?Carbon
    {
        if ($numberId !== null) {
            $at = ContactConsent::query()->where('contact_id', $this->id)->where('phone_number_id', $numberId)->where('state', ConsentState::OptedOut->value)->value('changed_at');
            if ($at !== null) {
                return Carbon::parse((string) $at);
            }
        }

        return $this->opted_out_at;
    }

    /**
     * A number typed by a person, checked: the Cloud API digits, or a validation error on $field.
     * Numbers without a country code are read in the workspace's country (Settings › Company).
     */
    public static function checkedPhone(string $phone, string $field = 'phone'): string
    {
        $result = PhoneNumbers::parse($phone, self::workspaceCountry());

        return $result['digits'] ?? throw ValidationException::withMessages([$field => $result['error']]);
    }

    /** Like checkedPhone, without the error (null when the number is not valid). */
    public static function validPhone(string $phone): ?string
    {
        return PhoneNumbers::normalize($phone, self::workspaceCountry());
    }

    private static function workspaceCountry(): ?string
    {
        return app(TenantContext::class)->tenantOrNull()?->country;
    }

    /** Normalise a phone to Cloud API digits (no '+', no spaces), without checking the country rules. */
    public static function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $digits = ltrim(str_starts_with(trim($phone), '00') ? substr($digits, 2) : $digits, '0');

        return strlen($digits) >= 7 && strlen($digits) <= 15 ? $digits : null;
    }
}
