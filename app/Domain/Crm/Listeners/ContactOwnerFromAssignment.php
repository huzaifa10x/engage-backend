<?php

declare(strict_types=1);

namespace App\Domain\Crm\Listeners;

use App\Domain\Messaging\Events\ConversationAssigned;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Contact owner (Inbox and CRM handoff VIII.1): set by hand, or by the first assignment when the
 * contact has none. Covering a chat for someone never changes it, so only an empty owner is filled.
 */
final class ContactOwnerFromAssignment
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(ConversationAssigned $event): void
    {
        if ($event->to === null) {
            return;
        }
        $this->context->bypass(function () use ($event) {
            $contact = DB::table('conversations')->where('tenant_id', $event->tenantId)->where('id', $event->conversationId)->value('contact_id');
            if ($contact !== null) {
                DB::table('contacts')->where('tenant_id', $event->tenantId)->where('id', $contact)->whereNull('owner_membership_id')
                    ->update(['owner_membership_id' => $event->to, 'updated_at' => now()]);
            }
        });
    }
}
