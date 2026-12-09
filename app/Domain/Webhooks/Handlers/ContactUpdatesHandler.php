<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Handlers;

use App\Domain\Messaging\Services\ConsentService;
use App\Domain\Messaging\Services\ContactIdentity;
use App\Domain\Messaging\Services\ContactResolver;
use App\Domain\Messaging\Services\IdentityChanges;
use App\Domain\Webhooks\ProcessResult;
use App\Domain\Webhooks\WebhookChange;
use App\Domain\WhatsApp\Models\PhoneNumber;

/**
 * field `user_id_update`: a user's BSUID changed (previous → current).
 * field `user_preferences`: the user stopped / resumed marketing messages inside WhatsApp.
 */
final class ContactUpdatesHandler implements WebhookHandler
{
    public function __construct(
        private readonly ContactResolver $contacts,
        private readonly ConsentService $consent,
        private readonly IdentityChanges $identityChanges,
    ) {}

    public function fields(): array
    {
        return ['user_id_update', 'user_preferences'];
    }

    public function handle(WebhookChange $change): ProcessResult
    {
        if ($change->waba === null) {
            return ProcessResult::Ignored;
        }

        // Account-level fields carry no number: the WABA's business portfolio scopes the BSUIDs.
        $number = $change->number ?? $change->waba->phoneNumbers()->orderBy('created_at')->first();

        return $change->field === 'user_id_update' ? $this->userIdUpdate($change->value, $number) : $this->preferences($change->value, $number);
    }

    /** @param array<string, mixed> $v */
    private function userIdUpdate(array $v, ?PhoneNumber $number): ProcessResult
    {
        foreach ((array) ($v['user_id_update'] ?? []) as $u) {
            $previous = $u['user_id']['previous'] ?? null;
            $current = $u['user_id']['current'] ?? null;
            if (! is_string($current) || $current === '') {
                continue;
            }
            $waId = isset($u['wa_id']) && is_scalar($u['wa_id']) && (string) $u['wa_id'] !== '' ? (string) $u['wa_id'] : null;

            // The old BSUID moves to the history and is never sent to again.
            $this->identityChanges->apply(
                $number?->portfolio_id,
                is_string($previous) && $previous !== '' ? $previous : null,
                $current,
                null,
                $waId !== null ? new ContactIdentity($waId, null) : null,
                'user_id_update',
            );
        }

        return ProcessResult::Processed;
    }

    /** @param array<string, mixed> $v */
    private function preferences(array $v, ?PhoneNumber $number): ProcessResult
    {
        foreach ((array) ($v['user_preferences'] ?? []) as $p) {
            if (($p['category'] ?? null) !== 'marketing_messages') {
                continue;
            }

            $contact = $this->contacts->resolve(new ContactIdentity(
                isset($p['wa_id']) ? (string) $p['wa_id'] : null,
                isset($p['user_id']) ? (string) $p['user_id'] : null,
            ), 'inbound', $number);

            if ($contact !== null) {
                $this->consent->setMarketingPreference($contact, strtolower((string) ($p['value'] ?? '')) === 'stop', $p['detail'] ?? null);
            }
        }

        return ProcessResult::Processed;
    }
}
