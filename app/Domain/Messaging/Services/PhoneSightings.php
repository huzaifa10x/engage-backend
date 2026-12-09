<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Models\Contact;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meta's phone lookback for customers with a username (brief I.2): a business number gets the
 * customer's phone only within 30 days of a chat on that same number (or from the portfolio's
 * contact book). The 30 days are counted per number: a chat on number A doesn't bring back the
 * phone on number B. engageX follows the same rule when showing the phone in a chat.
 *
 * Customers without a username always share their phone, and a phone the business entered itself
 * (import, typed in, or shared through "Ask for phone number") is always shown.
 */
final class PhoneSightings
{
    public const DAYS = 30;

    /** Phone sources that don't depend on WhatsApp's lookback. */
    private const OWN_SOURCES = ['import', 'manual', 'contact_request'];

    /** WhatsApp gave this number the phone (a webhook carried it, or the number messaged it by phone). */
    public static function seen(Contact $contact, PhoneNumber $number): void
    {
        if ($contact->wa_id === null) {
            return;
        }
        DB::statement(<<<'SQL'
            INSERT INTO contact_phone_sightings (id, tenant_id, contact_id, phone_number_id, last_seen_at)
            VALUES (?, ?, ?, ?, now())
            ON CONFLICT (contact_id, phone_number_id) DO UPDATE SET last_seen_at = excluded.last_seen_at
            WHERE contact_phone_sightings.last_seen_at < now() - interval '5 minutes'
        SQL, [(string) Str::uuid7(), $contact->tenant_id, $contact->id, $number->id]);
    }

    /** Is the phone shown in a chat on this number? (No number: the contact record, where it is.) */
    public static function visibleOn(Contact $contact, ?string $numberId): bool
    {
        if ($contact->wa_id === null) {
            return false;
        }
        if ($numberId === null || $contact->username === null || $contact->username === '' || in_array($contact->phone_source, self::OWN_SOURCES, true)) {
            return true;
        }

        return DB::table('contact_phone_sightings')
            ->where('contact_id', $contact->id)->where('phone_number_id', $numberId)
            ->where('last_seen_at', '>=', now()->subDays(self::DAYS))->exists();
    }
}
