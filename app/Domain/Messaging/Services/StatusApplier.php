<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Application\WhatsApp\MarketingMessages;
use App\Application\WhatsApp\OwnNumbers;
use App\Domain\Chatbots\Jobs\ChatbotDelivery;
use App\Domain\Messaging\Enums\MessageStatus;
use App\Domain\Messaging\Events\MessageStored;
use App\Domain\Messaging\Exceptions\MessageNotYetKnown;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageStatusEvent;
use App\Infrastructure\Meta\MetaShape;
use App\Support\Meta\MetaErrorCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Applies `statuses[]` webhooks. Meta delivers them out of order and more than once, so:
 *   - every event is recorded (history),
 *   - the message only moves FORWARD (queued < accepted < sent < delivered < read),
 *   - failed wins over queued/accepted/sent but never over delivered/read.
 */
final class StatusApplier
{
    /** @param array<string, mixed> $status one entry of value.statuses[] */
    public function apply(array $status): ?Message
    {
        $wamid = (string) ($status['id'] ?? '');
        $new = MessageStatus::fromWebhook((string) ($status['status'] ?? ''));
        if ($wamid === '' || $new === null) {
            return null;
        }

        $message = Message::query()->where('wamid', $wamid)->lockForUpdate()->first();
        // The test message of Connect own number (Super Admin): it is no chat message.
        if ($message === null && app(OwnNumbers::class)->testStatus($wamid, $status)) {
            return null;
        }
        if ($message === null) {
            // The send job may not have stored the wamid yet (status webhook raced the API
            // response): retry the webhook later. A status still unknown 10 minutes after Meta sent
            // it belongs to a message Engage never sent (another tool on the same number): ignored.
            $sentAt = isset($status['timestamp']) && is_numeric($status['timestamp']) ? Carbon::createFromTimestamp((int) $status['timestamp']) : null;
            if ($sentAt !== null && $sentAt->lt(now()->subMinutes(10))) {
                Log::info('Status for a message Engage did not send: ignored.', ['wamid' => $wamid, 'status' => $status['status'] ?? null]);

                return null;
            }
            throw new MessageNotYetKnown($wamid);
        }

        $at = isset($status['timestamp']) && is_numeric($status['timestamp']) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();

        MessageStatusEvent::query()->create([
            'message_id' => $message->id,
            'status' => $new->value,
            'occurred_at' => $at,
            'payload' => array_intersect_key($status, array_flip(['pricing', 'errors', 'conversation', 'recipient_id', 'recipient_user_id', 'recipient_type', 'recipient_participant_id', 'recipient_participant_user_id'])) ?: null,
            // Groups: each member's status, by their BSUID (the phone-based participant ID is missing for username users).
            // Group member (config meta_identity.statuses.participant_keys: Meta's recipient_participant_id first).
            'participant_user_id' => ($p = MetaShape::string($status, 'statuses.participant_keys')) !== null ? mb_substr($p, 0, 160) : null,
        ]);

        $current = $message->status;
        $updates = [];

        if ($new === MessageStatus::Failed) {
            if (in_array($current, [MessageStatus::Queued, MessageStatus::Accepted, MessageStatus::Sent], true)) {
                $error = (array) ($status['errors'][0] ?? []);
                $updates = [
                    'status' => MessageStatus::Failed,
                    'failed_at' => $at,
                    'error_code' => isset($error['code']) ? (string) $error['code'] : null,
                    'error_title' => ($title = MetaErrorCatalog::title($error['code'] ?? null, isset($error['title']) ? (string) $error['title'] : null)) !== null ? mb_substr($title, 0, 255) : null,
                    'error_details' => $error ?: null,
                ];
            }
        } elseif ($new === MessageStatus::Deleted) {
            $updates = ['status' => MessageStatus::Deleted, 'revoked_at' => $at];
        } elseif ($current !== MessageStatus::Failed && $new->rank() > $current->rank()) {
            $updates['status'] = $new;
        }

        // Timestamps fill in even when the status itself does not move (e.g. read before delivered).
        match ($new) {
            MessageStatus::Sent => $updates['sent_at'] = $message->getAttribute('sent_at') ?? $at,
            MessageStatus::Delivered => $updates['delivered_at'] = $message->getAttribute('delivered_at') ?? $at,
            MessageStatus::Read => $updates['read_at'] = $message->getAttribute('read_at') ?? $at,
            default => null,
        };
        // Voice notes: Meta sends "played" the first time the customer listens (it also counts as read).
        if (strtolower((string) ($status['status'] ?? '')) === 'played') {
            $updates['played_at'] = $message->getAttribute('played_at') ?? $at;
        }

        if (isset($status['pricing']) && is_array($status['pricing'])) {
            $updates['pricing'] = $status['pricing'];

            // Meta's pricing shows the path that really delivered it: marketing_lite = Marketing Messages API.
            // Sent to the MM API but priced as plain marketing = Meta delivered it through the Cloud API.
            $category = strtolower((string) ($status['pricing']['category'] ?? ''));
            $route = $message->getAttribute('send_route');
            if ($category === 'marketing_lite' && $route !== MarketingMessages::ROUTE_MM) {
                $updates['send_route'] = MarketingMessages::ROUTE_MM;
            } elseif ($category === 'marketing' && $route === MarketingMessages::ROUTE_MM) {
                $updates['send_route'] = MarketingMessages::ROUTE_MM_FALLBACK;
            }
        }

        if ($updates !== []) {
            $message->forceFill($updates)->save();
            if (($updates['status'] ?? null) === MessageStatus::Failed) {
                ReplyState::failed($message);
            }
            MessageStored::dispatch($message, false);
            // A chatbot template with a "Not delivered" branch waits for this report.
            if (isset($updates['status']) && in_array($updates['status'], [MessageStatus::Failed, MessageStatus::Delivered, MessageStatus::Read], true)
                && str_starts_with((string) $message->getAttribute('idempotency_key'), 'bot:')) {
                ChatbotDelivery::dispatch($message->id)->afterCommit();
            }
        }

        return $message;
    }
}
