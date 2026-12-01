<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\AutoAssign;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Every minute (Inbox and CRM handoff II.5): at opening time the chats held while the business was
 * closed go out, oldest first, to the contact owner if available, otherwise by the normal rule. Chats
 * already owned stay with their owner. Nobody available: they wait in Unassigned as usual.
 */
final class ReleaseHeldChats extends Command
{
    protected $signature = 'engage:inbox:release-held';

    protected $description = 'Hand out chats held outside business hours, at opening time.';

    public function handle(TenantContext $context, AutoAssign $assign): int
    {
        $due = $context->bypass(fn () => Conversation::query()->whereNotNull('held_until')->where('held_until', '<=', now())
            ->orderBy('needs_reply_since')->orderBy('held_until')->limit(2000)->get(['id', 'tenant_id']));
        $assigned = 0;
        foreach ($due->groupBy('tenant_id') as $tenantId => $chats) {
            $tenant = $context->bypass(fn () => Tenant::query()->find($tenantId));
            if ($tenant === null) {
                continue;
            }
            $context->run($tenant, function () use ($chats, $assign, &$assigned) {
                foreach ($chats as $row) {
                    $chat = Conversation::query()->find($row->id);
                    if ($chat === null) {
                        continue;
                    }
                    $chat->forceFill(['held_until' => null])->saveQuietly();
                    if ($chat->status === ConversationStatus::Open && $chat->assigned_membership_id === null && $assign->mayAssignNow($chat)
                        && $assign->assign($chat, 'opening') !== null) {
                        $assigned++;
                    }
                }
            });
        }
        $this->info("Released {$due->count()} held chats, assigned {$assigned}.");

        return self::SUCCESS;
    }
}
