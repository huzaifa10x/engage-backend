<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Messaging\Services\Presence;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Every minute: an agent set to Available with no activity for 30 minutes on any device is set to
 * Away, so new chats go to teammates, and is told why (handoff II.3). Chats they own stay theirs.
 */
final class SweepPresence extends Command
{
    protected $signature = 'engage:presence:sweep';

    protected $description = 'Set agents to Away after 30 minutes without activity.';

    public function handle(TenantContext $context): int
    {
        $idle = $context->bypass(fn () => TenantMembership::query()->active()->where('availability', 'available')
            ->whereNotNull('last_active_at')->where('last_active_at', '<', now()->subMinutes(Presence::IDLE_AWAY_MINUTES))->limit(1000)->get());
        foreach ($idle as $member) {
            $context->bypass(function () use ($member) {
                Presence::set($member, 'away', 'idle');
                MemberNotification::query()->create([
                    'tenant_id' => $member->tenant_id, 'membership_id' => $member->id, 'type' => 'presence',
                    'title' => 'You were set to Away', 'body' => 'No activity for 30 minutes, so new chats go to teammates. Switch back to Available when you’re back.',
                    'url' => '/inbox',
                ]);
            });
        }
        $this->info("Set {$idle->count()} to Away.");

        return self::SUCCESS;
    }
}
