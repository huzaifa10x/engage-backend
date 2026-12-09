<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Models\Contact;
use App\Domain\Timeline\Timeline;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * A customer changed their WhatsApp number (brief II.4). Meta tells us on the `messages` field as
 * `type: system` messages, and on `user_id_update`:
 *
 *  • user_changed_number: a new phone (when it can be shared) and a new BSUID: both are updated.
 *  • user_changed_user_id: only the BSUID changed. The contact is found by system.previous_user_id
 *    and system.user_id is swapped in.
 *
 * The old BSUID moves to bsuid_history and is never sent to again (Addressing), and the timeline
 * shows "Customer changed their WhatsApp number".
 */
final class IdentityChanges
{
    public const TIMELINE_TYPE = 'contact.number_changed';

    public function __construct(private readonly ContactResolver $contacts) {}

    /**
     * @param  array<string, mixed>  $system  the message's `system` object
     * @return ?Contact the contact the change applied to (null: not known yet, resolve as usual)
     */
    public function fromSystemMessage(?PhoneNumber $number, array $system, ContactIdentity $sender): ?Contact
    {
        $type = (string) ($system['type'] ?? '');
        if (! in_array($type, ['user_changed_number', 'user_changed_user_id'], true)) {
            return null;
        }

        return $this->apply(
            $number?->portfolio_id,
            self::str($system['previous_user_id'] ?? null),
            self::str($system['user_id'] ?? null),
            $type === 'user_changed_number' ? self::str($system['wa_id'] ?? $system['new_wa_id'] ?? null) : null,
            $sender,
            $type,
        );
    }

    /**
     * Applies a change. The contact is the one holding the previous BSUID (in this portfolio), or else
     * the one the sender identity matches.
     */
    public function apply(?string $portfolio, ?string $previousBsuid, ?string $newBsuid, ?string $newPhone, ?ContactIdentity $sender, string $how): ?Contact
    {
        $contact = ($previousBsuid !== null ? $this->contacts->find(new ContactIdentity(null, $previousBsuid), $portfolio) : null)
            ?? ($sender !== null && ! $sender->isEmpty() ? $this->contacts->find($sender, $portfolio) : null);
        if ($contact === null) {
            return null;
        }
        if ($contact->trashed()) {
            $contact->restore();
        }

        $changed = false;
        if ($newPhone !== null && $newPhone !== $contact->wa_id
            && ! Contact::query()->withTrashed()->where('wa_id', $newPhone)->whereKeyNot($contact->id)->exists()) {
            $contact->forceFill(['wa_id' => $newPhone, 'phone_source' => 'webhook']);
            $changed = true;
        }
        if ($newBsuid !== null && $newBsuid !== $contact->bsuid && ! $this->taken($newBsuid, $portfolio ?? $contact->bsuid_portfolio_id, $contact->id)) {
            $contact->swapBsuid($newBsuid, $portfolio);
            $changed = true;
        }
        if (! $changed) {
            return $contact;
        }

        $contact->save();
        Timeline::record($contact->id, self::TIMELINE_TYPE, Timeline::CUSTOMER, 'contact', $contact->id, [
            'note' => 'Customer changed their WhatsApp number',
            'how' => $how,
            'phone_changed' => $newPhone !== null,
        ]);

        return $contact;
    }

    private function taken(string $bsuid, ?string $portfolio, string $exceptId): bool
    {
        return Contact::query()->withTrashed()->where('bsuid', $bsuid)->whereKeyNot($exceptId)
            ->where(DB::raw("coalesce(bsuid_portfolio_id, '')"), $portfolio ?? '')->exists();
    }

    private static function str(mixed $v): ?string
    {
        return is_scalar($v) && (string) $v !== '' ? (string) $v : null;
    }
}
