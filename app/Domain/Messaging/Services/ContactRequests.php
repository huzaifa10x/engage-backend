<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Application\Crm\MergeContacts;
use App\Domain\Crm\Models\ContactReview;
use App\Domain\Crm\Services\ContactRecord;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Timeline\Timeline;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Infrastructure\Meta\MetaShape;

/**
 * "Ask for phone number" (brief III.3). Meta's fixed share-contact-info button
 * (REQUEST_CONTACT_INFO), sent as an interactive message inside the service window. Agents can't
 * change the button; only the body text. The customer's answer arrives as a `contacts` message
 * with origin: contact_request: its phone is saved with phone_source = contact_request.
 */
final class ContactRequests
{
    public const TIMELINE_TYPE = 'contact.phone_shared';

    public const DEFAULT_BODY = 'Could you share your phone number with us? Tap the button below.';

    /** Only for customers whose phone is hidden (in this chat). */
    public static function canAsk(Contact $contact, ?string $numberId): bool
    {
        return $contact->bsuid !== null && ! PhoneSightings::visibleOn($contact, $numberId);
    }

    /**
     * The send payload (SendMessage): the body is the agent's text, the button is Meta's own.
     *
     * @return array{type: string, body: string, content: array<string, mixed>}
     */
    public static function payload(?string $body): array
    {
        $text = trim((string) $body) !== '' ? mb_substr(trim((string) $body), 0, 1024) : self::DEFAULT_BODY;

        return ['type' => 'interactive', 'body' => $text, 'content' => [
            'type' => (string) MetaShape::config('contact_request.interactive_type'),
            'body' => ['text' => $text],
            'action' => (array) MetaShape::config('contact_request.action'),
        ]];
    }

    /**
     * An inbound `contacts` message: when it answers our request (origin: contact_request), the
     * shared phone is saved on the contact. A card forwarded on their own (origin: other) may be
     * someone else's and is left alone.
     *
     * @param  array<string, mixed>  $message
     * @return ?Contact the contact the phone was saved on (it may be the older one after a merge)
     */
    public function received(Contact $contact, array $message, PhoneNumber $number): ?Contact
    {
        if (($message['type'] ?? null) !== 'contacts') {
            return null;
        }
        $card = (array) ($message['contacts'][0] ?? []);
        // Where `origin` sits and which phone field to read: config meta_identity.contact_request.
        $origin = MetaShape::string(['card' => $card, 'message' => $message], 'contact_request.origin_keys');
        if ($origin !== MetaShape::config('contact_request.origin_value')) {
            return null;
        }
        $digits = null;
        foreach ((array) ($card['phones'] ?? []) as $phone) {
            $digits = is_array($phone) ? self::digits(MetaShape::string($phone, 'contact_request.phone_keys')) : null;
            if ($digits !== null) {
                break;
            }
        }
        if ($digits === null) {
            return null; // the customer left the phone out
        }

        if ($contact->wa_id === $digits) {
            PhoneSightings::seen($contact, $number);

            return $contact;
        }
        if ($contact->wa_id !== null) {
            ContactReview::query()->create(['contact_id' => $contact->id, 'reason' => 'phone_conflict',
                'detail' => mb_substr('The customer shared +'.$digits.', which is not the phone on their record.', 0, 190)]);

            return $contact;
        }

        $other = Contact::query()->withTrashed()->where('wa_id', $digits)->whereKeyNot($contact->id)->first();
        if ($other !== null && $other->bsuid !== null && $other->bsuid !== $contact->bsuid && ! str_starts_with((string) $other->bsuid, 'merged:')
            && ($other->bsuid_portfolio_id === null || $other->bsuid_portfolio_id === $contact->bsuid_portfolio_id)) {
            ContactReview::query()->create(['contact_id' => $contact->id, 'other_contact_id' => $other->id, 'reason' => 'phone_conflict',
                'detail' => 'The customer shared a phone that belongs to another contact with a different WhatsApp user ID.']);

            return $contact;
        }
        if ($other !== null) {
            // They confirmed it is their phone: one person, kept on the older record.
            if ($other->trashed()) {
                $other->restore();
            }
            [$keep, $drop] = $other->created_at <= $contact->created_at ? [$other, $contact] : [$contact, $other];
            app(MergeContacts::class)->merge($keep, $drop, automatic: true);
            $contact = $keep->refresh();
            if ($contact->wa_id === $digits) {
                $contact->forceFill(['phone_source' => 'contact_request'])->save();
            }
        } else {
            $contact->forceFill(['wa_id' => $digits, 'phone_source' => 'contact_request'])->save();
        }

        PhoneSightings::seen($contact, $number);
        app(ContactRecord::class)->note($contact, 'phone', 'WhatsApp phone', null, '+'.$digits, 'system');
        Timeline::record($contact->id, self::TIMELINE_TYPE, Timeline::CUSTOMER, 'contact', $contact->id, ['note' => 'Customer shared their phone number']);

        return $contact;
    }

    private static function digits(mixed $v): ?string
    {
        return is_scalar($v) ? Contact::normalizePhone((string) $v) : null;
    }
}
