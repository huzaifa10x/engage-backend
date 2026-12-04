<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Enums\ConsentState;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\ContactConsent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * Consent belongs to a WhatsApp number, not to the person (Inbox and CRM handoff VI.2): a customer
 * opted in to Desert Drive Rentals has not opted in to Reem Jewels, and STOP on one number opts out of
 * that number only. One record per contact per number, each with its source and date.
 *
 * The contact keeps a summary (consent_state) for lists, filters and segments: opted in when any
 * number has an opt-in, opted out when every recorded number is opted out, otherwise unknown. Sending
 * always checks the number it sends from.
 */
final class ContactConsents
{
    /**
     * The numbers a consent change applies to: the one named, else the number the message came in on,
     * else every number the customer chats with, else every number of the workspace.
     *
     * @return list<string>
     */
    public static function numbersFor(Contact $contact, ?string $numberId = null, ?string $messageId = null): array
    {
        if ($numberId !== null) {
            return [$numberId];
        }
        if ($messageId !== null && ($n = Message::query()->whereKey($messageId)->value('phone_number_id')) !== null) {
            return [(string) $n];
        }
        /** @var list<string> $chats */
        $chats = DB::table('conversations')->where('contact_id', $contact->id)->distinct()->pluck('phone_number_id')->map(fn ($v) => (string) $v)->all();
        if ($chats !== []) {
            return $chats;
        }

        /** @var list<string> */
        return PhoneNumber::query()->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    public static function stateFor(Contact $contact, ?string $numberId): ConsentState
    {
        $records = $numberId === null ? [] : $contact->consentByNumber();
        // No record for any number yet (nothing recorded since consent moved to numbers): the contact's own state.
        if ($records === []) {
            return $contact->consent_state;
        }
        $state = $records[$numberId] ?? null;

        return $state !== null ? ConsentState::from($state) : ConsentState::Unknown;
    }

    /**
     * Sets the state on these numbers. Returns the numbers that actually changed.
     *
     * @param  list<string>  $numbers
     * @return list<string>
     */
    public static function set(Contact $contact, array $numbers, ConsentState $state, string $source, ?string $detail, ?string $membershipId): array
    {
        $changed = [];
        $now = now();
        foreach (array_values(array_unique($numbers)) as $number) {
            $row = ContactConsent::query()->where('contact_id', $contact->id)->where('phone_number_id', $number)->first();
            if ($row !== null && $row->state === $state->value) {
                continue;
            }
            ContactConsent::query()->updateOrCreate(['contact_id' => $contact->id, 'phone_number_id' => $number], [
                'state' => $state->value, 'source' => mb_substr($source, 0, 24), 'detail' => $detail !== null ? mb_substr($detail, 0, 190) : null,
                'membership_id' => $membershipId, 'changed_at' => $now,
            ]);
            $changed[] = $number;
        }
        if ($changed !== []) {
            $contact->forgetConsentByNumber();
            self::summarize($contact);
        }

        return $changed;
    }

    /** The contact's summary state, from its per-number records. */
    public static function summarize(Contact $contact): void
    {
        $states = array_values($contact->consentByNumber());
        $summary = match (true) {
            in_array(ConsentState::OptedIn->value, $states, true) => ConsentState::OptedIn,
            $states !== [] && array_unique($states) === [ConsentState::OptedOut->value] => ConsentState::OptedOut,
            default => ConsentState::Unknown,
        };
        if ($contact->consent_state === $summary) {
            return;
        }
        $contact->forceFill(['consent_state' => $summary] + match ($summary) {
            ConsentState::OptedIn => ['opted_in_at' => now(), 'opted_out_at' => null, 'consent_requested_at' => null],
            ConsentState::OptedOut => ['opted_out_at' => now(), 'consent_requested_at' => null],
            default => [],
        })->save();
    }

    /**
     * What the contact record and the Inbox show: "Marketing consent · Desert Drive Rentals".
     *
     * @return list<array{phone_number_id: string, number: ?string, name: ?string, state: string, source: ?string, changed_at: ?string}>
     */
    public static function list(Contact $contact): array
    {
        $rows = ContactConsent::query()->where('contact_id', $contact->id)->get()->keyBy('phone_number_id');
        $numbers = PhoneNumber::query()->get(['id', 'display_phone_number', 'verified_name']);
        // The numbers this contact actually chats with: the record shows consent for those (and any number with a record).
        $chats = Conversation::query()->where('contact_id', $contact->id)->distinct()->pluck('phone_number_id')->map(fn ($id) => (string) $id)->all();

        return $numbers->map(fn (PhoneNumber $n) => [
            'phone_number_id' => (string) $n->id,
            'number' => $n->display_phone_number,
            'name' => $n->verified_name,
            'state' => $rows[$n->id]->state ?? ConsentState::Unknown->value,
            'source' => $rows[$n->id]->source ?? null,
            'changed_at' => isset($rows[$n->id]) ? $rows[$n->id]->changed_at?->toIso8601String() : null,
            'chats' => in_array((string) $n->id, $chats, true),
        ])->values()->all();
    }
}
