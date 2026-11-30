<?php

declare(strict_types=1);

namespace App\Domain\Chatbots\Engine;

use App\Application\Messaging\ManageContacts;
use App\Application\Messaging\SendMessage;
use App\Domain\Chatbots\Models\ChatbotEvent;
use App\Domain\Chatbots\Models\ChatbotFlow;
use App\Domain\Chatbots\Models\ChatbotFlowVersion;
use App\Domain\Chatbots\Models\ChatbotSecret;
use App\Domain\Chatbots\Models\ChatbotSession;
use App\Domain\Chatbots\Services\ChatbotWorkspace;
use App\Domain\Chatbots\Services\OrderLookup;
use App\Domain\Conversions\Services\ConversionTriggers;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Models\Segment;
use App\Domain\Crm\Services\EnquiryStages;
use App\Domain\Crm\Services\SegmentQuery;
use App\Domain\Forms\Form;
use App\Domain\Forms\FormVersion;
use App\Domain\Growth\Services\Acquisition;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Enums\MessageOrigin;
use App\Domain\Messaging\Exceptions\MessagingException;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ConversationNote;
use App\Domain\Messaging\Models\InboxTeam;
use App\Domain\Messaging\Services\BusinessHours;
use App\Domain\Messaging\Services\ConsentService;
use App\Domain\Messaging\Services\InboxTools;
use App\Domain\Messaging\Services\ReplyState;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Timeline\Timeline;
use App\Infrastructure\Secrets\SecretStore;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A real conversation. The rule that matters most lives in send(): immediately before every
 * bot message the conversation row is locked and the handler re-read. If an agent replied (or
 * took over, or the WhatsApp Business app sent something) while the bot was working, the
 * handler is no longer "bot" and the stale bot reply is discarded, never sent.
 */
final class LiveRuntime extends BotRuntime
{
    private Contact $contactModel;

    /** @var array<string, ?FlowGraph> subflow graphs, by flow id */
    private array $graphs = [];

    private ?string $botName = null;

    public function __construct(
        private readonly ChatbotSession $session,
        private readonly Conversation $conversation,
        Contact $contact,
    ) {
        $this->contactModel = $contact;
        $this->state = [
            'current_node' => $session->current_node,
            'awaiting_input' => $session->awaiting_input,
            'retry_count' => $session->retry_count,
            'vars' => (array) ($session->vars ?? []),
            'status' => $session->status,
            'steps' => $session->steps,
            'resume_at' => $session->resume_at?->toIso8601String(),
            'timeout_at' => $session->timeout_at?->toIso8601String(),
            'ended_reason' => null,
            'ended_node' => null,
        ];
        $this->contact = self::snapshot($contact);
    }

    /** @return array{id: ?string, name: ?string, first_name: ?string, email: ?string, phone: ?string, fields: array<string, mixed>, tags: list<string>, consent: string} */
    public static function snapshot(Contact $contact): array
    {
        $name = $contact->name ?? $contact->profile_name;

        return [
            'id' => $contact->id,
            'name' => $name,
            'first_name' => $name !== null ? (explode(' ', trim($name))[0] ?: null) : null,
            'email' => $contact->email,
            'phone' => $contact->wa_id !== null ? '+'.$contact->wa_id : null,
            'fields' => (array) ($contact->custom_fields ?? []),
            'tags' => (array) ($contact->tags ?? []),
            'consent' => $contact->consent_state->value,
        ] + self::leadSource($contact);
    }

    /**
     * The paid source the Growth Hub proved for this contact (latest paid touch, else the original):
     * meta_ad, google_ads or paid_other, with its campaign (UTM campaign or the Meta ad headline).
     * Organic and unproven sources give null, so flows never route on a guess.
     *
     * @return array{lead_source: ?string, campaign: ?string}
     */
    public static function leadSource(Contact $contact): array
    {
        foreach (['acquisition_latest', 'acquisition_original'] as $column) {
            $touch = $contact->getAttribute($column);
            if (is_array($touch) && Acquisition::paid($touch)) {
                $campaign = ($touch['campaign'] ?? null) ?: ($touch['headline'] ?? null);

                return ['lead_source' => (string) $touch['source'], 'campaign' => is_string($campaign) && $campaign !== '' ? $campaign : null];
            }
        }

        return ['lead_source' => null, 'campaign' => null];
    }

    public function send(array $data): string
    {
        $key = "bot:{$this->session->id}:".(++$this->state['steps']);

        try {
            DB::transaction(function () use ($data, $key): void {
                /** @var ?Conversation $conversation */
                $conversation = Conversation::query()->whereKey($this->conversation->id)->lockForUpdate()->first();
                if ($conversation === null || $conversation->getAttribute('handler') !== 'bot' || $conversation->getAttribute('bot_session_id') !== $this->session->id) {
                    throw new BotPreempted;
                }
                if (! in_array(ChatbotSession::query()->whereKey($this->session->id)->value('status'), ChatbotSession::RUNNING, true)) {
                    throw new BotPreempted;
                }
                app(SendMessage::class)->toConversation($conversation, $data, MessageOrigin::Automation, null, $key);
            });
            $this->event((string) ($this->state['current_node'] ?? 'start'), 'sent', $key);
        } catch (MessagingException $e) {
            $reason = match ($e->errorCode()) {
                ErrorCode::WindowClosed => 'window_closed',
                ErrorCode::ContactOptedOut => 'opted_out',
                ErrorCode::NumberUnavailable => 'number_unavailable',
                ErrorCode::TemplateUnavailable => 'template_unavailable',
                default => 'send_failed',
            };
            throw new BotSendFailed($e->getMessage(), $reason);
        }

        return $key;
    }

    public function updateContact(array $changes): void
    {
        $data = array_intersect_key($changes, ['name' => true, 'email' => true, 'tags' => true]);
        if (isset($changes['fields'])) {
            $data['attributes'] = array_merge((array) ($this->contactModel->custom_fields ?? []), $changes['fields']);
        }
        $this->contactModel = app(ManageContacts::class)->update($this->contactModel, $data, partial: true);
        $this->contact = self::snapshot($this->contactModel);
    }

    public function assign(string $mode, ?string $memberId, string $reason, ?string $teamId = null): ?string
    {
        try {
            $conversation = Conversation::query()->with('contact')->findOrFail($this->conversation->id);
            $tools = app(InboxTools::class);
            $member = null;

            if ($mode === 'team') {
                $team = $teamId !== null ? InboxTeam::query()->find($teamId) : null;
                if ($team === null) {
                    return $this->assign('route', null, $reason); // the team was deleted: the normal routing rule
                }
                // Already with someone in that team: they keep it. Otherwise the team's least busy member
                // who can reply on this number; nobody available leaves it with the team, unassigned.
                $current = $conversation->assigned_membership_id;
                $member = $current !== null && in_array($current, $team->memberIds(), true)
                    ? TenantMembership::query()->find($current)
                    : $tools->pickAgent($conversation, $team->id);
                $conversation->forceFill(['assigned_team_id' => $team->id, 'assigned_membership_id' => $member !== null ? $member->id : $conversation->assigned_membership_id])->save();
                if ($member === null) {
                    return "the {$team->name} team";
                }
                $tools->notify($member, 'assigned', $reason, $conversation->contact?->displayName(), "/inbox?c={$conversation->id}", email: true);

                return ($member->user()->value('name') ?? 'a teammate')." ({$team->name})";
            }

            if ($mode === 'route') {
                // Handoff without a choice: the workspace's own routing rule (round robin, or nobody).
                if ($conversation->assigned_membership_id === null) {
                    $tools->route($conversation);
                    $conversation->refresh();
                }
                $member = $conversation->assigned_membership_id !== null ? TenantMembership::query()->find($conversation->assigned_membership_id) : null;
                if ($member !== null) {
                    $tools->notify($member, 'assigned', $reason, $conversation->contact?->displayName(), "/inbox?c={$conversation->id}");
                }

                return $member?->user()->value('name');
            }

            if ($mode === 'member' && $memberId !== null) {
                $member = TenantMembership::query()->active()->find($memberId);
            } elseif ($mode === 'auto') {
                $member = $conversation->assigned_membership_id !== null
                    ? TenantMembership::query()->find($conversation->assigned_membership_id)
                    : $tools->pickAgent($conversation);
            }
            if ($member === null) {
                return null;
            }
            $conversation->forceFill(['assigned_membership_id' => $member->id])->save();
            $tools->notify($member, 'assigned', $reason, $conversation->contact?->displayName(), "/inbox?c={$conversation->id}", email: true);

            return $member->user()->value('name') ?? 'a teammate';
        } catch (Throwable $e) {
            Log::warning('Chatbot assignment failed', ['conversation' => $this->conversation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function closeConversation(): void
    {
        // A flow end step that resolves the chat (self-service done): Closed, with its resolution time.
        $current = Conversation::query()->find($this->conversation->id) ?? $this->conversation;
        Conversation::query()->whereKey($this->conversation->id)->update([
            'status' => ConversationStatus::Closed->value, 'closed_at' => now(), 'handler' => null, 'handler_changed_at' => now(),
        ] + ReplyState::closed($current));
    }

    public function inSegment(string $segment): bool
    {
        $found = Segment::query()->where(fn ($q) => $q->where('name', 'ilike', $segment)
            ->when(preg_match('/^[0-9a-f-]{36}$/i', $segment) === 1, fn ($w) => $w->orWhere('id', $segment)))->first();
        if ($found === null) {
            return false;
        }

        return app(SegmentQuery::class)->apply(Contact::query()->whereKey($this->contactModel->id), $found->match, (array) $found->rules)->exists();
    }

    public function businessOpen(): bool
    {
        return InboxTools::isOpen(app(TenantContext::class)->tenantOrNull(), null, $this->conversation->phone_number_id);
    }

    public function openDays(): array
    {
        return ChatbotWorkspace::openDays(app(TenantContext::class)->tenantOrNull());
    }

    public function timezone(): string
    {
        return app(TenantContext::class)->tenantOrNull()->timezone ?? 'UTC';
    }

    public function graph(string $flowId): ?FlowGraph
    {
        if (! array_key_exists($flowId, $this->graphs)) {
            $flow = ChatbotFlow::query()->whereKey($flowId)->where('kind', 'subflow')->first();
            $row = $flow?->published_version !== null
                ? ChatbotFlowVersion::query()->where('flow_id', $flowId)->where('version', $flow->published_version)->first() : null;
            $this->graphs[$flowId] = $row !== null ? FlowGraph::from($row->graph) : null;
        }

        return $this->graphs[$flowId];
    }

    public function setStage(string $stageId): string
    {
        $stage = CrmStage::query()->active()->find($stageId);
        if ($stage === null) {
            return 'The stage set in this step no longer exists: the lead stays where it is.';
        }
        try {
            app(EnquiryStages::class)->move($this->contactModel, $stage->id, 'flow');
        } catch (ValidationException $e) {
            return 'The lead stays where it is: '.collect($e->errors())->flatten()->first();
        }
        $this->contact = self::snapshot($this->contactModel);

        return "The lead moved to {$stage->name}.";
    }

    public function optIn(): bool
    {
        $consent = app(ConsentService::class);
        $wasMarketingOut = (bool) $this->contactModel->marketing_opted_out;
        $changed = $consent->optIn($this->contactModel, 'chatbot', $this->botName(), numberId: (string) $this->conversation->phone_number_id);
        $consent->setMarketingPreference($this->contactModel, false, $this->botName(), 'chatbot');
        $this->contactModel->refresh();
        $this->contact = self::snapshot($this->contactModel);

        return $changed || $wasMarketingOut;
    }

    public function optOut(string $scope): void
    {
        $consent = app(ConsentService::class);
        $scope === 'all'
            ? $consent->optOut($this->contactModel, 'chatbot', $this->botName(), numberId: (string) $this->conversation->phone_number_id)
            : $consent->setMarketingPreference($this->contactModel, true, $this->botName(), 'chatbot');
        $this->contactModel->refresh();
        $this->contact = self::snapshot($this->contactModel);
    }

    public function consentAnswer(bool $yes, string $wording): void
    {
        $consent = app(ConsentService::class);
        $detail = $this->botName();
        if ($yes) {
            $consent->optIn($this->contactModel, ConsentService::SOURCE_FLOW_STEP, $detail, wording: $wording, numberId: (string) $this->conversation->phone_number_id);
            $consent->setMarketingPreference($this->contactModel, false, $detail, ConsentService::SOURCE_FLOW_STEP, $wording);
        } else {
            $consent->setMarketingPreference($this->contactModel, true, $detail, ConsentService::SOURCE_FLOW_STEP, $wording);
        }
        $this->contactModel->refresh();
        $this->contact = self::snapshot($this->contactModel);
    }

    public function formConsent(string $wording, FormVersion $version): void
    {
        $form = Form::query()->find($version->form_id);
        $consent = app(ConsentService::class);
        if ($this->contactModel->isOptedOut((string) $this->conversation->phone_number_id) || $this->contactModel->marketing_opted_out) {
            // Ticking the box is a fresh, explicit agreement: it counts, and is recorded with the form's words.
            $consent->setMarketingPreference($this->contactModel, false, $form->name ?? 'WhatsApp form', ConsentService::SOURCE_WHATSAPP_FORM, $wording);
        }
        $consent->optIn($this->contactModel, ConsentService::SOURCE_WHATSAPP_FORM, ($form->name ?? 'WhatsApp form').' (version '.$version->version.')', wording: $wording, numberId: (string) $this->conversation->phone_number_id);
        $this->contactModel->refresh();
        $this->contact = self::snapshot($this->contactModel);
    }

    public function formSubmitted(FormVersion $version, array $answers, array $saved, ?bool $consent, ?string $messageId): void
    {
        if ($messageId === null) {
            return;
        }
        DB::table('form_submissions')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->contactModel->tenant_id, 'form_id' => $version->form_id,
            'form_version_id' => $version->id, 'contact_id' => $this->contactModel->id, 'conversation_id' => $this->conversation->id,
            'message_id' => $messageId, 'session_id' => $this->session->id,
            'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE), 'saved' => json_encode($saved, JSON_UNESCAPED_UNICODE),
            'consent' => $consent, 'created_at' => now(),
        ]);
        // On the timeline as what the customer said (their answers, as they read them).
        Timeline::record($this->contactModel->id, 'form.submitted', Timeline::CUSTOMER, 'form_version', $version->id, [
            'form' => Form::query()->whereKey($version->form_id)->value('name'), 'version' => $version->version,
            'answers' => array_map(fn (array $a) => ['label' => $a['label'], 'value' => $a['value']], $saved), 'consent' => $consent,
        ]);
    }

    public function order(string $number): ?array
    {
        return app(OrderLookup::class)->find($number, $this->contact['phone'], $this->contactModel->id);
    }

    public function internalNote(string $text): void
    {
        if (trim($text) === '') {
            return;
        }
        $note = ConversationNote::query()->create([
            'conversation_id' => $this->conversation->id, 'membership_id' => null, 'author_name' => mb_substr($this->botName(), 0, 120),
            'body' => mb_substr($text, 0, 4000), 'mentions' => [],
        ]);
        $this->event((string) ($this->state['current_node'] ?? 'start'), 'note', (string) $note->getKey());
    }

    public function botName(): string
    {
        return $this->botName ??= (string) (ChatbotFlow::query()->whereKey($this->session->flow_id)->value('name') ?? 'Chatbot');
    }

    public function business(): array
    {
        $tenant = app(TenantContext::class)->tenantOrNull();

        // {{business.next_open}}: when the team is back ("tomorrow at 9:00"), from the hours and holidays.
        return ChatbotWorkspace::variables($tenant) + ['next_open' => BusinessHours::nextOpenLabel($tenant, $this->conversation->phone_number_id)];
    }

    public function secret(string $name): ?string
    {
        $row = ChatbotSecret::query()->where('name', $name)->first();
        try {
            return $row !== null ? app(SecretStore::class)->get($row->secret_id) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function event(string $nodeId, string $kind, ?string $detail = null): void
    {
        ChatbotEvent::query()->create([
            'flow_id' => $this->session->flow_id, 'flow_version' => $this->session->flow_version, 'session_id' => $this->session->id,
            'node_id' => mb_substr($nodeId, 0, 64), 'kind' => $kind, 'detail' => $detail !== null ? mb_substr($detail, 0, 120) : null,
        ]);
        // Conversions to Meta: a step that counts as a lead (real runs only; never fails the flow).
        if ($kind === 'enter') {
            ConversionTriggers::flowStepReached($this->conversation->id, $this->conversation->contact_id, $this->session->flow_id, $nodeId);
        }
    }

    /**
     * Saves the session and the conversation's bot state. A session a person took over in the
     * meantime keeps the status the takeover gave it: only the step counter is saved then.
     */
    public function persist(?Carbon $inboundAt = null): void
    {
        DB::transaction(function () use ($inboundAt): void {
            /** @var ?Conversation $conversation */
            $conversation = Conversation::query()->whereKey($this->conversation->id)->lockForUpdate()->first();
            /** @var ChatbotSession $session */
            $session = ChatbotSession::query()->whereKey($this->session->id)->lockForUpdate()->firstOrFail();

            if (! $session->isRunning() || ($this->state['preempted'] ?? false)) {
                $session->forceFill(['steps' => max($session->steps, $this->state['steps'])])->save();

                return;
            }

            $ended = ! in_array($this->state['status'], ChatbotSession::RUNNING, true);
            $session->forceFill([
                'status' => $this->state['status'],
                'current_node' => $this->state['current_node'],
                'awaiting_input' => $this->state['awaiting_input'],
                'retry_count' => $this->state['retry_count'],
                'vars' => $this->state['vars'] ?: null,
                'steps' => $this->state['steps'],
                'resume_at' => $this->state['resume_at'],
                'timeout_at' => $this->state['timeout_at'] ?? null,
                'last_activity_at' => now(),
                'reminder_sent_at' => $inboundAt !== null ? null : $session->reminder_sent_at,
                'last_inbound_at' => $inboundAt !== null && ($session->last_inbound_at === null || $inboundAt->gt($session->last_inbound_at)) ? $inboundAt : $session->last_inbound_at,
                'ended_reason' => $ended ? $this->state['ended_reason'] : null,
                'ended_node' => $ended ? $this->state['ended_node'] : null,
                'ended_at' => $ended ? now() : null,
            ])->save();

            if ($conversation !== null && $conversation->getAttribute('bot_session_id') === $session->id) {
                $updates = ['bot_state' => $ended ? $this->state['status'] : 'running'];
                if ($ended && $conversation->getAttribute('handler') === 'bot') {
                    // Handoff: a person answers from now on. End / stop: nobody until the customer writes.
                    $updates += ['handler' => $this->state['status'] === 'handed_off' ? 'human' : null, 'handler_changed_at' => now()];
                }
                $conversation->forceFill($updates)->save();
            }
        });
    }
}
