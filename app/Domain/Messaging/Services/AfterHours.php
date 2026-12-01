<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Application\Messaging\SendMessage;
use App\Domain\Chatbots\Engine\BotInput;
use App\Domain\Messaging\Enums\MessageOrigin;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A customer writes while the business is closed (Inbox and CRM handoff II.5):
 *  - the chat stores the next opening time; in hold mode (the default) nobody is assigned until then,
 *    and at opening time held chats go out oldest first (engage:inbox:release-held);
 *  - the customer gets one away message per closed period, sent as a normal message inside the
 *    window they just opened (no template), never if a teammate wrote to them in the last 30
 *    minutes, never on a disconnected number. It doesn't count as a reply: the chat stays Needs reply;
 *  - when the 24-hour window ends before opening, the chat is labelled "Closes before you open" and
 *    the chosen alert person gets one bell entry and push.
 * Business hours off = always open: nothing here happens.
 */
final class AfterHours
{
    public function __construct(private readonly TenantContext $context, private readonly ConsentService $consent) {}

    /** True when the business is closed for this chat's number now. */
    public function closed(Conversation $conversation, ?Carbon $at = null): bool
    {
        $tenant = $this->context->tenantOrNull();

        return BusinessHours::enabled($tenant) && ! BusinessHours::isOpen($tenant, (string) $conversation->phone_number_id, $at);
    }

    public function onCustomerMessage(Message $inbound, Conversation $conversation): void
    {
        try {
            $tenant = $this->context->tenantOrNull();
            if (! $this->closed($conversation)) {
                return;
            }
            $next = BusinessHours::nextOpen($tenant, (string) $conversation->phone_number_id)?->copy()->utc();
            if ($next === null) {
                return;
            }
            $conversation->refresh();
            $conversation->forceFill(['held_until' => $next])->saveQuietly();
            $this->awayMessage($tenant, $inbound, $conversation, $next);
            $this->windowAlert($tenant, $conversation, $next);
        } catch (Throwable $e) {
            Log::warning('After-hours handling failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    private function awayMessage(?Tenant $tenant, Message $inbound, Conversation $conversation, Carbon $next): void
    {
        $away = InboxTools::settings($tenant)['away'];
        $number = PhoneNumber::query()->find($conversation->phone_number_id);
        $contact = Contact::query()->find($conversation->contact_id);
        if (! $away['enabled'] || $number === null || $number->status !== PhoneNumberStatus::Connected || $contact === null
            || $contact->isOptedOut((string) $conversation->phone_number_id)
            || $this->consent->intentFor($inbound, BotInput::textFor($inbound)) !== null) {   // STOP / START get their own answer
            return;
        }
        $teammateWrote = Message::query()->where('conversation_id', $conversation->id)->where('direction', Message::OUTBOUND)
            ->whereIn('origin', [MessageOrigin::Agent->value, MessageOrigin::Api->value, MessageOrigin::AppEcho->value])
            ->where('created_at', '>=', now()->subMinutes(30))->exists();
        if ($teammateWrote) {
            return;
        }
        // Once per customer per closed period: claimed first, so two messages at once send one.
        $claimed = Conversation::query()->whereKey($conversation->id)
            ->where(fn ($q) => $q->whereNull('away_sent_for')->orWhere('away_sent_for', '!=', $next))
            ->update(['away_sent_for' => $next]);
        if ($claimed !== 1) {
            return;
        }
        app(SendMessage::class)->toConversation($conversation, [
            'type' => 'text',
            'body' => self::render($away['text'], $tenant, (string) $conversation->phone_number_id, $contact),
            'content' => ['preview_url' => false, 'automatic' => 'away'],
        ], MessageOrigin::Automation, null, 'away:'.$conversation->id.':'.$next->timestamp);
    }

    /** The away message with {first_name}, {opens_at} and {hours} filled in. */
    public static function render(string $text, ?Tenant $tenant, ?string $numberId, ?Contact $contact, ?Carbon $at = null): string
    {
        $full = $contact === null ? '' : trim((string) ($contact->name ?? $contact->profile_name ?? ''));
        $first = trim(explode(' ', $full)[0]);

        return strtr($text, [
            '{first_name}' => $first !== '' ? $first : 'there',
            '{opens_at}' => BusinessHours::nextOpenLabel($tenant, $numberId, $at),
            '{hours}' => BusinessHours::hoursLine($tenant, $numberId),
        ]);
    }

    private function windowAlert(?Tenant $tenant, Conversation $conversation, Carbon $next): void
    {
        $ends = $conversation->window_expires_at;
        if ($ends === null || $ends->gte($next) || $conversation->getAttribute('window_alert_sent_at') !== null) {
            return;
        }
        $conversation->forceFill(['window_alert_sent_at' => now()])->saveQuietly();
        $alert = InboxTools::settings($tenant)['alert_membership_id'];
        $member = $alert !== null ? TenantMembership::query()->find($alert) : null;
        if ($member === null || ! $member->isActive()) {
            return; // nobody chosen: the label still shows
        }
        $name = Contact::query()->find($conversation->contact_id)?->displayName() ?? 'A customer';
        $tz = BusinessHours::timezone($tenant);
        app(InboxTools::class)->notify($member, 'window_alert', "Window closes before you open: {$name}",
            'Their 24-hour window ends '.$ends->copy()->setTimezone($tz)->format('D j M, H:i').', before you open '.BusinessHours::nextOpenLabel($tenant, (string) $conversation->phone_number_id).'. Reply now, or send a template later.',
            "/inbox?c={$conversation->id}");
    }

    /** "Closes before you open": the window ends before the stored opening time. */
    public static function closesBeforeOpen(Conversation $conversation): bool
    {
        $held = $conversation->getAttribute('held_until');
        $ends = $conversation->window_expires_at;

        return $held !== null && $ends !== null && $ends->lt($held);
    }
}
