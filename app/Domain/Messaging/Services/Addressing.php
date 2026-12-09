<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Exceptions\MessagingException;
use App\Domain\Messaging\Models\Contact;
use App\Domain\WhatsApp\Models\PhoneNumber;

/**
 * The only place that builds a Cloud API recipient (Usernames and BSUID brief, III.1).
 *
 *  • Phone known: `to` (Meta recommends it, so the phone keeps arriving in webhooks). The phone wins
 *    when both are known.
 *  • Only a BSUID: `recipient`, without `to`.
 *
 * A BSUID belongs to one business portfolio. A number in another portfolio cannot message it, so a
 * BSUID-only send across portfolios is blocked here, before Meta is called (VI.2). A BSUID the
 * customer gave up (bsuid_history, after user_changed_user_id) is never sent to again.
 */
final class Addressing
{
    /**
     * @return array{to: string}|array{recipient: string}
     *
     * @throws MessagingException
     */
    public static function addressFor(Contact $contact, ?PhoneNumber $from = null): array
    {
        if ($contact->wa_id !== null) {
            return ['to' => $contact->wa_id];
        }
        if ($contact->bsuid === null) {
            throw MessagingException::noRecipient();
        }
        if (self::retired($contact->bsuid)) {
            throw MessagingException::retiredBsuid();
        }
        if ($from !== null && self::crossPortfolio($contact, $from)) {
            throw MessagingException::crossPortfolio();
        }

        return ['recipient' => $contact->bsuid];
    }

    /**
     * Would a send from this number fail because the contact can only be reached by a BSUID of
     * another portfolio? Unknown portfolios (older rows) are not blocked.
     */
    public static function crossPortfolio(Contact $contact, PhoneNumber $from): bool
    {
        if ($contact->wa_id !== null || $contact->bsuid === null) {
            return false;
        }
        $theirs = $contact->bsuid_portfolio_id;
        $ours = $from->portfolio_id;

        return $theirs !== null && $ours !== null && $theirs !== $ours;
    }

    /** Why a send from this number cannot reach the contact (null: it can). */
    public static function blocker(Contact $contact, PhoneNumber $from): ?string
    {
        try {
            self::addressFor($contact, $from);

            return null;
        } catch (MessagingException $e) {
            return $e->getMessage();
        }
    }

    /** A BSUID the customer replaced: kept in some contact's history, never messaged again. */
    public static function retired(string $bsuid): bool
    {
        return Contact::query()->withTrashed()->whereJsonContains('bsuid_history', [['bsuid' => $bsuid]])->exists();
    }
}
