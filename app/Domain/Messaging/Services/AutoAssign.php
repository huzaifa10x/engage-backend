<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Who gets a new chat (Inbox and CRM handoff II.3). Automatic, no setting and no manual mode; the
 * server decides and every screen only shows the result:
 *  1. a returning customer goes to their contact owner, if that person is available;
 *  2. otherwise to the available agent with the fewest chats waiting for a reply (ties take turns,
 *     counted per number);
 *  3. nobody available: the chat waits in Unassigned; when an agent becomes available, waiting chats
 *     go out oldest first by the same rule. Anyone can still reply sooner: the first reply claims it.
 * Outside business hours (hold mode) nothing is assigned until opening time.
 * The assignee gets one notification ("New chat assigned to you: Name"); claiming a chat yourself
 * sends none. Several assignments within a minute push as one ("3 new chats assigned to you").
 */
final class AutoAssign
{
    public function __construct(
        private readonly Presence $presence,
        private readonly TenantContext $context,
    ) {}

    /** A customer wrote (or a chatbot handed the chat to a person). */
    public function onCustomerMessage(Conversation $conversation): void
    {
        try {
            $conversation->refresh();
            if ($conversation->assigned_membership_id !== null && ! $this->ownerCanStay($conversation)) {
                // Resolving keeps the owner; one who left or lost the number gives the chat back.
                AssignmentReason::with('owner_left', fn () => $conversation->forceFill(['assigned_membership_id' => null])->save());
            }
            if ($conversation->assigned_membership_id === null && $this->mayAssignNow($conversation)) {
                $this->assign($conversation);
            }
        } catch (Throwable $e) {
            Log::warning('Automatic assignment failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    /** Assigns an unassigned chat by the rule; null when nobody is available (it waits in Unassigned). */
    public function assign(Conversation $conversation, string $why = 'available_agent'): ?TenantMembership
    {
        $number = PhoneNumber::query()->find($conversation->phone_number_id);
        if ($number === null) {
            return null;
        }
        $available = $this->presence->availableFor($number);
        if ($available->isEmpty()) {
            return null;
        }

        $owner = DB::table('contacts')->where('id', $conversation->contact_id)->value('owner_membership_id');
        $pick = $owner !== null ? $available->firstWhere('id', $owner) : null;
        $reason = 'contact_owner';
        if ($pick === null) {
            $reason = $why;
            $waiting = Conversation::query()->where('status', ConversationStatus::Open->value)->where('reply_state', ReplyState::NEEDS_REPLY)
                ->whereIn('assigned_membership_id', $available->pluck('id'))->groupBy('assigned_membership_id')
                ->selectRaw('assigned_membership_id, count(*) AS n')->pluck('n', 'assigned_membership_id');
            $least = $available->min(fn (TenantMembership $m) => (int) ($waiting[$m->id] ?? 0));
            $tied = $available->filter(fn (TenantMembership $m) => (int) ($waiting[$m->id] ?? 0) === $least)->sortBy('id')->values();
            // Ties take turns, counted per number.
            $turnKey = 'assign-turn:'.$conversation->tenant_id.':'.$number->id;
            $last = (string) Cache::get($turnKey, '');
            $pick = $tied->first(fn (TenantMembership $m) => strcmp($m->id, $last) > 0) ?? $tied->first();
            Cache::put($turnKey, $pick?->id, now()->addDays(7));
        }
        if ($pick === null) {
            return null;
        }

        $claimed = DB::transaction(function () use ($conversation, $pick, $reason) {
            /** @var ?Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();
            if ($locked === null || $locked->assigned_membership_id !== null) {
                return false;
            }
            AssignmentReason::with($reason, fn () => $locked->forceFill(['assigned_membership_id' => $pick->id])->save());
            $conversation->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
        if (! $claimed) {
            return null;
        }
        $this->notifyAssigned($pick, $conversation);

        return $pick;
    }

    /** An agent became available: chats waiting in Unassigned go out, oldest first, by the same rule. */
    public function handOut(TenantMembership $member): int
    {
        $assigned = 0;
        $waiting = Conversation::query()->where('status', ConversationStatus::Open->value)->whereNull('assigned_membership_id')
            ->where('reply_state', ReplyState::NEEDS_REPLY)->where(fn ($w) => $w->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->orderBy('needs_reply_since')->orderBy('last_message_at')->limit(100)->get();
        foreach ($waiting as $chat) {
            if ($this->mayAssignNow($chat) && $this->assign($chat, 'became_available') !== null) {
                $assigned++;
            }
        }

        return $assigned;
    }

    /** First reply claims: a reply or template on an unassigned chat makes the sender the owner. No notification. */
    public static function claim(Conversation $conversation, TenantMembership $sender): void
    {
        if ($conversation->assigned_membership_id !== null) {
            return;
        }
        AssignmentReason::with('first_reply', fn () => $conversation->forceFill(['assigned_membership_id' => $sender->id])->save());
    }

    /** Outside business hours in hold mode nothing is assigned; at opening time held chats go out. */
    public function mayAssignNow(Conversation $conversation): bool
    {
        $tenant = $this->context->tenantOrNull();
        if (($this->settings($tenant)['outside_hours'] ?? 'hold') !== 'hold') {
            return true;
        }

        return BusinessHours::isOpen($tenant, (string) $conversation->phone_number_id);
    }

    /** @return array<string, mixed> */
    private function settings(?Tenant $tenant): array
    {
        return $tenant === null ? [] : InboxTools::settings($tenant);
    }

    private function ownerCanStay(Conversation $conversation): bool
    {
        $owner = TenantMembership::query()->with('role')->find($conversation->assigned_membership_id);
        $number = PhoneNumber::query()->find($conversation->phone_number_id);

        return $owner !== null && $owner->isActive() && $number !== null && $this->presence->canReplyOn($owner, $number);
    }

    private function notifyAssigned(TenantMembership $member, Conversation $conversation): void
    {
        $name = $conversation->contact()->first()?->displayName();
        $recent = MemberNotification::query()->where('membership_id', $member->id)->where('type', 'assigned')
            ->where('created_at', '>=', now()->subMinute())->count();
        app(InboxTools::class)->notify($member, 'assigned', 'New chat assigned to you'.($name !== null ? ": {$name}" : ''), null, "/inbox?c={$conversation->id}",
            pushTitle: $recent > 0 ? ($recent + 1).' new chats assigned to you' : null);
    }
}
