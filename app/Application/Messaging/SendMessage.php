<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use App\Domain\Commerce\Services\ChatLinks;
use App\Domain\Messaging\Enums\MessageOrigin;
use App\Domain\Messaging\Enums\MessageStatus;
use App\Domain\Messaging\Events\MessageStored;
use App\Domain\Messaging\Exceptions\MessagingException;
use App\Domain\Messaging\Jobs\SendWhatsappMessage;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Media;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\Addressing;
use App\Domain\Messaging\Services\AutoAssign;
use App\Domain\Messaging\Services\ConversationTracker;
use App\Domain\Messaging\Services\MessagingLimits;
use App\Domain\Messaging\Services\ReplyPromise;
use App\Domain\Plans\Entitlements\ReplySeats;
use App\Domain\Templates\Models\MessageTemplate;
use App\Domain\Templates\Services\TemplateMessage;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every outbound message goes through here (inbox reply, API, campaigns, chatbots, automations):
 *   idempotency → number connected → contact not opted out → 24h window (free-form only)
 *   → Meta's daily messaging limit (templates outside the window) → store as `queued`
 *   → SendWhatsappMessage (rate limited per number).
 */
final class SendMessage
{
    private const FREE_FORM = ['text', 'image', 'video', 'audio', 'document', 'sticker', 'reaction', 'location', 'interactive'];

    private const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    public function __construct(private readonly ConversationTracker $conversations, private readonly TemplateMessage $templates, private readonly MessagingLimits $limits, private readonly ChatLinks $links) {}

    /**
     * @param  array{type: string, body?: ?string, media_id?: ?string, template?: ?array<string, mixed>, reply_to?: ?string, content?: ?array<string, mixed>}  $data
     */
    public function toConversation(Conversation $conversation, array $data, MessageOrigin $origin, ?TenantMembership $sender = null, ?string $idempotencyKey = null, bool $consentNotice = false): Message
    {
        if ($idempotencyKey !== null && ($existing = Message::query()->where('idempotency_key', $idempotencyKey)->first()) !== null) {
            return $existing;
        }

        /** @var PhoneNumber $number */
        $number = $conversation->phoneNumber()->firstOrFail();
        /** @var Contact $contact */
        $contact = $conversation->contact()->firstOrFail();

        if ($number->status !== PhoneNumberStatus::Connected) {
            throw MessagingException::numberUnavailable();
        }
        if ($origin === MessageOrigin::Agent && $sender !== null) {
            $seats = app(ReplySeats::class);
            $tenant = app(TenantContext::class)->tenant();
            if (! $seats->canReply($tenant, $sender)) {
                throw MessagingException::seatNotPaid($seats->limit($tenant));
            }
        }
        // The agent's name in the first reply of each conversation (reply alerts: "Sara here from Desert Drive 👋").
        // The inbox shows the same line above the reply box before the agent sends (ReplyPromise::introLine).
        if ($origin === MessageOrigin::Agent && $sender !== null && $data['type'] === 'text' && trim((string) ($data['body'] ?? '')) !== '') {
            $intro = ReplyPromise::introLine($conversation, $sender, $number);
            $first = $intro !== null ? (string) Str::of($intro)->before(' here from') : '';
            if ($intro !== null && ! Str::startsWith(Str::lower((string) $data['body']), Str::lower($first))) {
                $data['body'] = "{$intro}\n".$data['body'];
            }
        }
        $freeForm = in_array($data['type'], self::FREE_FORM, true);
        // Opted out (STOP): no marketing, ever, until they send START. Utility and authentication templates
        // (order updates, codes) still go. Free-form replies only inside a window the customer opened by
        // writing to us after opting out, plus the confirmation of the opt-out itself.
        $category = $data['type'] === 'template' ? $this->templateCategory($number, (array) ($data['template'] ?? [])) : null;
        if ($data['type'] === 'template' && $category === 'MARKETING' && $contact->marketing_opted_out && ! $contact->isOptedOut((string) $conversation->phone_number_id)) {
            throw MessagingException::marketingStopped();
        }
        if ($contact->isOptedOut((string) $conversation->phone_number_id) && ! $consentNotice && ! ($freeForm && $conversation->acceptsFreeFormFrom($contact))
            && ! ($data['type'] === 'template' && in_array($category, ['UTILITY', 'AUTHENTICATION'], true))) {
            throw MessagingException::optedOut();
        }
        // Phone or BSUID; a BSUID-only contact of another portfolio is refused here, before anything is queued.
        Addressing::addressFor($contact, $number);
        // Free-form needs the 24-hour window, whatever the consent state; templates do not.
        if ($freeForm && ! $conversation->isWindowOpen()) {
            throw MessagingException::windowClosed();
        }

        $media = null;
        if (! empty($data['media_id'])) {
            $media = Media::query()->find($data['media_id']); // tenant-scoped
            if ($media === null || ! $media->isReady()) {
                throw MessagingException::mediaNotReady();
            }
        }
        // Chatbot media blocks send a public https file by its link (Meta fetches it) instead of an upload.
        $link = in_array($data['type'], ['image', 'video', 'document'], true) && $media === null ? ($data['content']['link'] ?? null) : null;
        if (is_string($link) && ! str_starts_with(strtolower($link), 'https://')) {
            throw MessagingException::mediaNotReady();
        }
        if (in_array($data['type'], self::MEDIA_TYPES, true) && $link === null) {
            // The file decides the message type (an .mp3 is audio, a .pdf a document), never the client.
            if ($media === null) {
                throw MessagingException::mediaNotReady();
            }
            if (Media::whatsappTypeFor((string) $media->mime_type) !== $data['type']) {
                throw MessagingException::mediaMismatch($data['type'] === 'image' ? 'an image' : 'a '.$data['type']);
            }
        }

        // Templates: must be approved on this number's WhatsApp account, with matching variables.
        if ($data['type'] === 'template') {
            $prepared = $this->templates->prepare($number, (array) ($data['template'] ?? []), $media);
            $data['template'] = $prepared['template'];
            $data['body'] = $prepared['body'];
            if (! isset($prepared['template']['header_media'])) {
                $media = null; // an attachment is only meaningful for a media header
            }
        }

        $message = DB::transaction(function () use ($conversation, $number, $contact, $data, $origin, $sender, $idempotencyKey, $media) {
            // Links to a connected store get the chat-to-order token (Engagement Plan step D).
            [$data, $linkTokens] = $this->links->tag($conversation, $contact, $data, $origin, $sender);
            $content = (array) ($data['content'] ?? []);
            if ($data['type'] === 'reaction' && ! empty($data['reply_to'])) {
                $content['message_id'] = $data['reply_to'];
            }
            if ($media !== null && $data['type'] === 'document') {
                $content['filename'] = $content['filename'] ?? $media->filename;
            }
            // Voice notes (push-to-talk bubble) must be OGG/Opus; anything else is a plain audio file.
            if ($data['type'] === 'audio') {
                $content['voice'] = ($content['voice'] ?? false) === true && $media?->mime_type === 'audio/ogg';
            }

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'phone_number_id' => $number->id,
                'contact_id' => $contact->id,
                'direction' => Message::OUTBOUND,
                'origin' => $origin,
                'type' => $data['type'],
                'status' => MessageStatus::Queued,
                'context_wamid' => $data['type'] === 'reaction' ? null : ($data['reply_to'] ?? null),
                'body' => $data['body'] ?? null,
                'content' => $content ?: null,
                'media_id' => $media?->id,
                'template' => $data['template'] ?? null,
                'sent_by_membership_id' => $sender?->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            $this->links->attach($linkTokens, $message->id);

            // Before the conversation is touched: refusing here rolls the whole message back.
            $this->limits->reserve($message, $conversation, $contact, $number);

            $this->conversations->apply($message);

            if ($sender !== null && $conversation->assigned_membership_id === null && $origin === MessageOrigin::Agent) {
                AutoAssign::claim($conversation, $sender); // first reply claims (handoff II.3); notes never do
            }

            return $message;
        });

        SendWhatsappMessage::dispatch($message->id, $number->id)->afterCommit();
        MessageStored::dispatch($message, true);

        return $message;
    }

    /**
     * Start (or continue) a thread with a contact from a given number — typically a template.
     *
     * @param  array{type: string, body?: ?string, media_id?: ?string, template?: ?array<string, mixed>, reply_to?: ?string, content?: ?array<string, mixed>}  $data
     */
    public function toContact(PhoneNumber $number, Contact $contact, array $data, MessageOrigin $origin, ?TenantMembership $sender = null, ?string $idempotencyKey = null): Message
    {
        return $this->toConversation($this->conversations->forContact($number, $contact), $data, $origin, $sender, $idempotencyKey);
    }

    /**
     * The category of the template being sent (null when it is not synced yet).
     *
     * @param  array<string, mixed>  $template
     */
    private function templateCategory(PhoneNumber $number, array $template): ?string
    {
        $category = MessageTemplate::query()->where('waba_account_id', $number->waba_account_id)
            ->where('name', (string) ($template['name'] ?? ''))->where('language', (string) ($template['language'] ?? ''))->value('category');

        return is_string($category) ? strtoupper($category) : null;
    }
}
