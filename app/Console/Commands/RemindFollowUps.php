<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Crm\Models\NextStep;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\InboxTools;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Every minute (Inbox and CRM handoff V.2): a follow-up that falls due gives its assignee one
 * reminder: a push on the phone and an entry in the bell with Open chat. Rescheduling reminds again
 * at the new time; completing stops it. When the chat's window has closed, the reminder says
 * "window closed, template needed" and opening it selects the template picker.
 */
final class RemindFollowUps extends Command
{
    protected $signature = 'engage:followups:remind';

    protected $description = 'Remind assignees of follow-ups that fall due.';

    public function handle(TenantContext $context, InboxTools $tools): int
    {
        $due = $context->bypass(fn () => NextStep::query()->whereNull('done_at')->whereNull('cancelled_at')->whereNotNull('assigned_membership_id')
            ->where('due_at', '<=', now())->where('due_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhereColumn('reminded_at', '<', 'due_at'))
            ->orderBy('due_at')->limit(1000)->get());
        $sent = 0;
        foreach ($due->groupBy('tenant_id') as $tenantId => $steps) {
            $tenant = $context->bypass(fn () => Tenant::query()->find($tenantId));
            if ($tenant === null) {
                continue;
            }
            $context->run($tenant, function () use ($steps, $tools, &$sent) {
                foreach ($steps as $step) {
                    $claimed = NextStep::query()->whereKey($step->id)
                        ->where(fn ($q) => $q->whereNull('reminded_at')->orWhereColumn('reminded_at', '<', 'due_at'))->update(['reminded_at' => now()]);
                    $member = $claimed === 1 ? TenantMembership::query()->find($step->assigned_membership_id) : null;
                    if ($member === null || ! $member->isActive()) {
                        continue;
                    }
                    $name = Contact::query()->find($step->contact_id)?->displayName() ?? 'A customer';
                    $chat = Conversation::query()->where('contact_id', $step->contact_id)->orderByDesc('last_message_at')->first();
                    $closed = $chat !== null && ! $chat->isWindowOpen();
                    $url = $chat === null ? '/next-steps' : "/inbox?c={$chat->id}".($closed ? '&compose=template' : '');
                    $tools->notify($member, 'followup_due', "Follow-up due: {$step->title} · {$name}",
                        $closed ? 'Window closed, template needed.' : null, $url);
                    $sent++;
                }
            });
        }
        $this->info("Sent {$sent} follow-up reminders.");

        return self::SUCCESS;
    }
}
