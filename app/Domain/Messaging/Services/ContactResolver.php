<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Application\Crm\MergeContacts;
use App\Domain\Crm\Models\ContactReview;
use App\Domain\Messaging\Models\Contact;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Finds or creates the contact for an identity inside the current workspace (Usernames and BSUID
 * brief, II.2). The BSUID is the main key, the phone an extra that may be missing:
 *
 *  1. the BSUID within the sending number's business portfolio (a BSUID the customer replaced
 *     still finds them: it is in their bsuid_history);
 *  2. otherwise the phone, and the BSUID is filled in (this gradually backfills older contacts);
 *  3. otherwise a new contact, which may have only a BSUID.
 *
 * Nothing is keyed on messages[].from or wa_id alone. Soft-deleted contacts are restored: a
 * customer who writes again must never be dropped.
 */
final class ContactResolver
{
    /** How the phone reached us, by the contact's source. */
    private const PHONE_SOURCE = ['import' => 'import', 'api' => 'manual', 'manual' => 'manual'];

    public function resolve(ContactIdentity $identity, string $source, ?PhoneNumber $number = null): ?Contact
    {
        if ($identity->isEmpty()) {
            return null;
        }
        $portfolio = $number?->portfolio_id;

        $contact = $this->find($identity, $portfolio);

        if ($contact === null) {
            try {
                // Savepoint: a unique violation must not abort the surrounding transaction.
                $contact = DB::transaction(fn () => Contact::query()->create([
                    'wa_id' => $identity->waId,
                    'phone_source' => $identity->waId !== null ? self::phoneSource($source) : null,
                    'bsuid' => $identity->bsuid,
                    'bsuid_portfolio_id' => $identity->bsuid !== null ? $portfolio : null,
                    'parent_bsuid' => $identity->parentBsuid,
                    'username' => self::username($identity->username),
                    'username_seen_at' => $identity->username !== null ? now() : null,
                    'profile_name' => $identity->profileName,
                    // No phone: the BSUID's country code keeps country segments (AE, SA …) working.
                    'country' => $identity->waId === null ? Contact::bsuidCountry($identity->bsuid) : null,
                    'source' => $source,
                ]));
                if ($number !== null && $identity->waId !== null) {
                    PhoneSightings::seen($contact, $number);
                }

                return $contact;
            } catch (QueryException $e) {
                // Concurrent webhook created it first (unique wa_id / bsuid): use theirs.
                if ($e->getCode() !== '23505' || ($contact = $this->find($identity, $portfolio)) === null) {
                    throw $e;
                }
            }
        }

        $contact = $this->reconcile($contact, $identity, $portfolio);
        $this->enrich($contact, $identity, $portfolio, $source);
        if ($number !== null && $identity->waId !== null && $contact->wa_id === $identity->waId) {
            PhoneSightings::seen($contact, $number);
        }

        return $contact;
    }

    /**
     * A webhook with both the phone and the BSUID (brief II.5). When the BSUID's contact and the
     * phone's contact are two records (an imported phone-only contact who later wrote with only a
     * username), they are the same person: merged automatically into the older one, which keeps its
     * owner, deals and consent. Values that conflict (another phone for this BSUID, or another BSUID
     * of this portfolio on the phone's contact) are never merged: a manager is asked to check.
     */
    private function reconcile(Contact $contact, ContactIdentity $identity, ?string $portfolio): Contact
    {
        if ($identity->waId === null || $identity->bsuid === null || $contact->bsuid !== $identity->bsuid) {
            return $contact;
        }
        if ($contact->wa_id !== null && $contact->wa_id !== $identity->waId) {
            $other = Contact::query()->where('wa_id', $identity->waId)->first();
            $this->flagConflict($contact, $other, 'WhatsApp sent another phone (+'.$identity->waId.') for this customer’s WhatsApp user ID.');

            return $contact;
        }
        if ($contact->wa_id !== null) {
            return $contact; // already the phone's contact
        }

        $other = Contact::query()->withTrashed()->where('wa_id', $identity->waId)->whereKeyNot($contact->id)->first();
        if ($other === null) {
            return $contact;
        }
        if ($other->trashed()) {
            $other->restore();
        }
        $samePortfolio = $other->bsuid_portfolio_id === null || $portfolio === null || $other->bsuid_portfolio_id === $portfolio;
        if ($other->bsuid !== null && $other->bsuid !== $identity->bsuid && $samePortfolio) {
            $this->flagConflict($contact, $other, 'The contact with this phone has another WhatsApp user ID.');

            return $contact;
        }

        [$keep, $drop] = $other->created_at <= $contact->created_at ? [$other, $contact] : [$contact, $other];
        app(MergeContacts::class)->merge($keep, $drop, automatic: true);

        return $keep->refresh();
    }

    /** "Might be the same person, the phones don't match": for a manager (Settings › Duplicates). */
    private function flagConflict(Contact $contact, ?Contact $other, string $detail): void
    {
        $open = ContactReview::query()->whereNull('resolved_at')->where('reason', 'phone_conflict')
            ->where(fn ($q) => $q->where('contact_id', $contact->id)->orWhere('other_contact_id', $contact->id))->exists();
        if (! $open) {
            ContactReview::query()->create(['contact_id' => $contact->id, 'other_contact_id' => $other?->id, 'reason' => 'phone_conflict', 'detail' => mb_substr($detail, 0, 190)]);
        }
    }

    /** BSUID within the portfolio first (current, then replaced ones), then the phone. */
    public function find(ContactIdentity $identity, ?string $portfolioId = null): ?Contact
    {
        if ($identity->bsuid !== null) {
            $contact = $this->byBsuid($identity->bsuid, $portfolioId)->first()
                ?? Contact::query()->withTrashed()->whereJsonContains('bsuid_history', [['bsuid' => $identity->bsuid]])->first();
            if ($contact !== null) {
                return $contact;
            }
        }

        return $identity->waId !== null ? Contact::query()->withTrashed()->where('wa_id', $identity->waId)->first() : null;
    }

    /**
     * A send response names who it reached (contacts[].wa_id / contacts[].user_id): keep both, so the
     * BSUID is known even for contacts we only ever messaged by phone.
     */
    public function learnFromSend(Contact $contact, PhoneNumber $number, ?string $waId, ?string $bsuid): void
    {
        $updates = [];
        if ($contact->wa_id === null && $waId !== null && ! $this->phoneTaken($waId, $contact->id)) {
            $updates += ['wa_id' => $waId, 'phone_source' => 'webhook'];
        }
        if ($contact->bsuid === null && $bsuid !== null && ! $this->bsuidTaken($bsuid, $number->portfolio_id, $contact->id) && ! Addressing::retired($bsuid)) {
            $updates += ['bsuid' => $bsuid, 'bsuid_portfolio_id' => $number->portfolio_id];
        } elseif ($contact->bsuid !== null && $contact->bsuid === $bsuid && $contact->bsuid_portfolio_id === null && $number->portfolio_id !== null) {
            $updates['bsuid_portfolio_id'] = $number->portfolio_id;
        }
        if ($updates !== []) {
            $contact->forceFill($updates)->save();
        }
        // The number messaged them by phone: WhatsApp shares the phone with it for 30 days.
        if ($contact->wa_id !== null) {
            PhoneSightings::seen($contact, $number);
        }
    }

    private function enrich(Contact $contact, ContactIdentity $identity, ?string $portfolio, string $source): void
    {
        if ($contact->trashed()) {
            $contact->restore();
        }

        $updates = [];
        if ($contact->wa_id === null && $identity->waId !== null && ! $this->phoneTaken($identity->waId, $contact->id)) {
            $updates += ['wa_id' => $identity->waId, 'phone_source' => self::phoneSource($source)];
        }

        $bsuid = $identity->bsuid;
        $replaced = $bsuid !== null && in_array($bsuid, array_column($contact->bsuid_history ?? [], 'bsuid'), true);
        if ($bsuid !== null && ! $replaced) {
            if ($contact->bsuid === null && ! $this->bsuidTaken($bsuid, $portfolio, $contact->id) && ! Addressing::retired($bsuid)) {
                $updates += ['bsuid' => $bsuid, 'bsuid_portfolio_id' => $portfolio];
            } elseif ($contact->bsuid === $bsuid && $contact->bsuid_portfolio_id === null && $portfolio !== null) {
                $updates['bsuid_portfolio_id'] = $portfolio;
            }
        }

        if ($identity->parentBsuid !== null && $identity->parentBsuid !== $contact->parent_bsuid) {
            $updates['parent_bsuid'] = $identity->parentBsuid; // stored only
        }
        // The username: always the latest value (customers can change it).
        $username = self::username($identity->username);
        if ($username !== null && ! $replaced) {
            if ($username !== $contact->username) {
                $updates['username'] = $username;
            }
            if ($username !== $contact->username || $contact->username_seen_at === null || $contact->username_seen_at->lt(now()->subHour())) {
                $updates['username_seen_at'] = now();
            }
        }
        if ($identity->profileName !== null && $identity->profileName !== $contact->profile_name) {
            $updates['profile_name'] = $identity->profileName;
        }
        if (($contact->country === null || $contact->country === '') && ($updates['wa_id'] ?? $contact->wa_id) === null
            && ($code = Contact::bsuidCountry($updates['bsuid'] ?? $contact->bsuid)) !== null) {
            $updates['country'] = $code;
        }

        if ($updates !== []) {
            $contact->forceFill($updates)->save();
        }
    }

    /** @return Builder<Contact> */
    private function byBsuid(string $bsuid, ?string $portfolio): Builder
    {
        return Contact::query()->withTrashed()->where('bsuid', $bsuid)
            ->when($portfolio !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('bsuid_portfolio_id', $portfolio)->orWhereNull('bsuid_portfolio_id')));
    }

    private function bsuidTaken(string $bsuid, ?string $portfolio, string $exceptId): bool
    {
        return $this->byBsuid($bsuid, $portfolio)->whereKeyNot($exceptId)->exists();
    }

    private function phoneTaken(string $waId, string $exceptId): bool
    {
        return Contact::query()->withTrashed()->where('wa_id', $waId)->whereKeyNot($exceptId)->exists();
    }

    private static function phoneSource(string $source): string
    {
        return self::PHONE_SOURCE[$source] ?? 'webhook';
    }

    private static function username(?string $username): ?string
    {
        $u = $username !== null ? ltrim(trim($username), '@') : '';

        return $u !== '' ? mb_substr($u, 0, 64) : null;
    }
}
