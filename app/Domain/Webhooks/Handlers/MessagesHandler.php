<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Handlers;

use App\Domain\Messaging\Enums\MessageOrigin;
use App\Domain\Messaging\Services\ContactIdentity;
use App\Domain\Messaging\Services\ContactRequests;
use App\Domain\Messaging\Services\ContactResolver;
use App\Domain\Messaging\Services\IdentityChanges;
use App\Domain\Messaging\Services\MessageRecorder;
use App\Domain\Messaging\Services\StatusApplier;
use App\Domain\Webhooks\ProcessResult;
use App\Domain\Webhooks\WebhookChange;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use Illuminate\Support\Facades\Log;

/**
 * field `messages`: customer messages (value.messages[]) and delivery statuses (value.statuses[]).
 * Group messages are ignored (groups are not a product feature). Runs inside the tenant context
 * and one DB transaction per change; MessageNotYetKnown bubbles up so the change is retried.
 */
final class MessagesHandler implements WebhookHandler
{
    public function __construct(
        private readonly ContactResolver $contacts,
        private readonly MessageRecorder $recorder,
        private readonly StatusApplier $statuses,
        private readonly IdentityChanges $identityChanges,
        private readonly ContactRequests $contactRequests,
    ) {}

    public function fields(): array
    {
        return ['messages'];
    }

    public function handle(WebhookChange $change): ProcessResult
    {
        $number = $change->number;
        if ($number === null) {
            return ProcessResult::Ignored; // number not (yet) known to us
        }
        if ($number->status === PhoneNumberStatus::Pending) {
            $number->forceFill(['status' => PhoneNumberStatus::Connected])->save(); // traffic proves it works
        }

        $v = $change->value;
        $contactBlocks = array_values(array_filter((array) ($v['contacts'] ?? []), 'is_array'));

        foreach ((array) ($v['messages'] ?? []) as $raw) {
            if (! is_array($raw) || isset($raw['group_id'])) {
                continue;
            }

            $identity = ContactIdentity::fromInbound($raw, $contactBlocks);
            // A number change (type: system) applies to the contact holding the previous BSUID.
            $contact = ($raw['type'] ?? null) === 'system'
                ? $this->identityChanges->fromSystemMessage($number, (array) ($raw['system'] ?? []), $identity)
                : null;
            $contact ??= $this->contacts->resolve($identity, 'inbound', $number);
            if ($contact === null) {
                Log::warning('Inbound message without any user identifier.', ['wamid' => $raw['id'] ?? null]);

                continue;
            }

            $this->recorder->record($number, $contact, $raw, MessageOrigin::Customer);
            // The answer to "Ask for phone number" (origin: contact_request) saves the shared phone.
            $this->contactRequests->received($contact, $raw, $number);
        }

        foreach ((array) ($v['statuses'] ?? []) as $status) {
            if (is_array($status)) {
                $this->statuses->apply($status);
            }
        }

        // Status webhooks now carry usernames / BSUIDs: enrich contacts we already know.
        if (! empty($v['statuses'])) {
            foreach ($contactBlocks as $block) {
                $identity = ContactIdentity::fromContactBlock($block);
                if ($this->contacts->find($identity, $number->portfolio_id) !== null) {
                    $this->contacts->resolve($identity, 'inbound', $number);
                }
            }
        }

        return ProcessResult::Processed;
    }
}
