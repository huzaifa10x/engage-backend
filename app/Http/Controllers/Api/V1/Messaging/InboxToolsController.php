<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Application\WhatsApp\NumberAccess;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\Scheduler;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Services\SettingsLog;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Models\CannedResponse;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ConversationNote;
use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\AfterHours;
use App\Domain\Messaging\Services\BusinessHours;
use App\Domain\Messaging\Services\InboxCounts;
use App\Domain\Messaging\Services\InboxTools;
use App\Domain\Messaging\Services\ReplyState;
use App\Domain\Plans\Entitlements\EntitlementService;
use App\Domain\Plans\FeatureKey;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Timeline\Enquiry;
use App\Domain\Timeline\Timeline;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ConversationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Canned responses, internal notes, snooze, business hours / routing, notifications, dashboard numbers. */
final class InboxToolsController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly EntitlementService $entitlements,
        private readonly NumberAccess $access,
        private readonly InboxTools $tools,
        private readonly AuditLogger $audit,
    ) {}

    // ── Canned responses ───────────────────────────────────────────────────────────────────

    public function cannedResponses(): JsonResponse
    {
        $rows = CannedResponse::query()->where('shortcut', '!=', 'hours')->orderBy('shortcut')->get(['id', 'shortcut', 'body'])->toArray();
        // /hours is generated from Business hours while they are on, so it always matches them.
        $tenant = $this->context->tenant();
        if (BusinessHours::enabled($tenant)) {
            array_unshift($rows, ['id' => 'hours', 'shortcut' => 'hours', 'body' => BusinessHours::savedReply($tenant), 'generated' => true]);
        }

        return response()->json(['data' => $rows]);
    }

    public function saveCannedResponse(Request $request, ?CannedResponse $cannedResponse = null): JsonResponse
    {
        $tenant = $this->context->tenant();
        $data = $request->validate([
            'shortcut' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9_-]*$/', Rule::notIn(['hours']), Rule::unique('canned_responses', 'shortcut')->where('tenant_id', $tenant->id)->ignore($cannedResponse?->id)],
            'body' => ['required', 'string', 'max:4096'],
        ], ['shortcut.regex' => 'Use lowercase letters, numbers, dashes or underscores (no spaces).', 'shortcut.unique' => 'This shortcut is already used.', 'shortcut.not_in' => '/hours is made from your business hours.']);

        if ($cannedResponse === null) {
            $this->entitlements->ensureWithinLimit($tenant, FeatureKey::CannedResponses);
            $cannedResponse = CannedResponse::query()->create($data + ['created_by_membership_id' => $this->context->membership()?->id]);
        } else {
            $cannedResponse->fill($data)->save();
        }

        return response()->json(['data' => $cannedResponse->only(['id', 'shortcut', 'body'])], $cannedResponse->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteCannedResponse(CannedResponse $cannedResponse): JsonResponse
    {
        $cannedResponse->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ── Internal notes ─────────────────────────────────────────────────────────────────────

    public function notes(Conversation $conversation): JsonResponse
    {
        $this->authorizeThread($conversation);
        $notes = ConversationNote::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('id')->limit(200)->get();
        $names = $this->memberNames($notes->pluck('membership_id')->merge($notes->pluck('mentions')->flatten())->filter()->unique()->all());

        return response()->json(['data' => $notes->map(fn (ConversationNote $n) => [
            'id' => $n->id,
            'body' => $n->body,
            'author' => $n->membership_id !== null ? ($names[$n->membership_id] ?? 'Former member') : ($n->author_name ?? 'System'),
            'by_bot' => $n->membership_id === null && $n->author_name !== null,
            'mine' => $n->membership_id === $this->context->membership()?->id,
            'mentions' => array_values(array_filter(array_map(fn (string $id) => $names[$id] ?? null, $n->mentions ?? []))),
            'created_at' => $n->created_at?->toIso8601String(),
        ])]);
    }

    public function addNote(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeThread($conversation);
        $this->entitlements->ensureEnabled($this->context->tenant(), FeatureKey::InternalNotes);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'mentions' => ['nullable', 'array', 'max:20'],
            'mentions.*' => ['uuid'],
        ]);
        $author = $this->context->membership();
        $mentioned = TenantMembership::query()->active()->whereIn('id', $data['mentions'] ?? [])->get();

        $note = ConversationNote::query()->create([
            'conversation_id' => $conversation->id, 'membership_id' => $author?->id, 'body' => $data['body'], 'mentions' => $mentioned->pluck('id')->all(),
        ]);

        $name = $author?->user()->value('name') ?? 'A teammate';
        foreach ($mentioned as $member) {
            if ($member->id !== $author?->id) {
                $this->tools->notify($member, 'mention', "{$name} mentioned you in a note", $data['body'], "/inbox?c={$conversation->id}", email: true);
            }
        }

        return response()->json(['data' => ['id' => $note->id]], 201);
    }

    // ── Snooze ─────────────────────────────────────────────────────────────────────────────

    /** Hide the conversation until a time; it comes back by itself then, or as soon as the customer writes. */
    public function snooze(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorizeThread($conversation);
        $this->entitlements->ensureEnabled($this->context->tenant(), FeatureKey::Snooze);
        $data = $request->validate(['until' => ['required', 'date', 'after:now', 'before:+90 days']]);

        $conversation->forceFill(['snoozed_until' => $data['until']])->save();
        $until = Carbon::parse($data['until']);
        // The scheduler brings it back as Needs reply at that time (any earlier snooze return is replaced).
        $scheduler = app(Scheduler::class);
        $scheduler->cancelForConversation($conversation->id, 'resnoozed', 'snooze_return');
        $scheduler->schedule('snooze_return', $until, "snooze:{$conversation->id}:{$until->getTimestamp()}", $conversation, payload: ['until' => $until->toIso8601String(), 'cancel_on_reply' => true]);
        $this->audit->record('conversation.snoozed', $conversation, after: ['until' => $data['until']]);
        Timeline::record((string) $conversation->contact_id, 'conversation.snoozed', null, 'conversation', $conversation->id, ['until' => $until->toIso8601String()]);

        return ConversationResource::make($conversation->load(['contact.stage', 'phoneNumber']));
    }

    public function unsnooze(Conversation $conversation): ConversationResource
    {
        $this->authorizeThread($conversation);
        $conversation->forceFill(['snoozed_until' => null])->save();
        app(Scheduler::class)->cancelForConversation($conversation->id, 'unsnoozed', 'snooze_return');
        Timeline::record((string) $conversation->contact_id, 'conversation.unsnoozed', null, 'conversation', $conversation->id);

        return ConversationResource::make($conversation->load(['contact.stage', 'phoneNumber']));
    }

    // ── Business hours and routing ─────────────────────────────────────────────────────────

    public function inboxSettings(): JsonResponse
    {
        $tenant = $this->context->tenant();
        $set = $this->entitlements->for($tenant);

        return response()->json(['data' => InboxTools::settings($tenant) + [
            'last_changed' => SettingsLog::last('hours'),
            'open_now' => InboxTools::isOpen($tenant),
            // "We're back tomorrow at 9:00": what the after-hours reply says right now ({{business.next_open}}).
            'next_open' => BusinessHours::enabled($tenant) ? BusinessHours::nextOpenLabel($tenant) : null,
            'can' => ['business_hours' => $set->allows(FeatureKey::BusinessHours), 'auto_routing' => $set->allows(FeatureKey::AutoRouting)],
        ]]);
    }

    public function updateInboxSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_hours' => ['sometimes', 'array'],
            'business_hours.enabled' => ['required_with:business_hours', 'boolean'],
            'business_hours.days' => ['required_with:business_hours', 'array:'.implode(',', InboxTools::DAYS)],
            'business_hours.days.*.open' => ['required', 'boolean'],
            'business_hours.days.*.from' => ['required', 'date_format:H:i'],
            'business_hours.days.*.to' => ['required', 'date_format:H:i'],
            // An optional second range per day: a break, for split shifts.
            'business_hours.days.*.from2' => ['nullable', 'date_format:H:i'],
            'business_hours.days.*.to2' => ['nullable', 'date_format:H:i'],
            'routing' => ['sometimes', 'in:manual,round_robin'],
            // Different hours for some numbers (phone number id → week); holidays; reply targets.
            'number_hours' => ['sometimes', 'array', 'max:50'],
            'number_hours.*' => ['array:'.implode(',', InboxTools::DAYS)],
            'number_hours.*.*.open' => ['required', 'boolean'],
            'number_hours.*.*.from' => ['required', 'date_format:H:i'],
            'number_hours.*.*.to' => ['required', 'date_format:H:i'],
            'number_hours.*.*.from2' => ['nullable', 'date_format:H:i'],
            'number_hours.*.*.to2' => ['nullable', 'date_format:H:i'],
            // Holidays and special hours: from and to dates, closed or one time range (handoff II.5).
            'holidays' => ['sometimes', 'array', 'max:100'],
            'holidays.*.date' => ['required_without:holidays.*.from', 'nullable', 'date_format:Y-m-d'],
            'holidays.*.from' => ['required_without:holidays.*.date', 'nullable', 'date_format:Y-m-d'],
            'holidays.*.to' => ['nullable', 'date_format:Y-m-d'],
            'holidays.*.name' => ['nullable', 'string', 'max:60'],
            'holidays.*.closed' => ['sometimes', 'boolean'],
            'holidays.*.open_from' => ['nullable', 'date_format:H:i'],
            'holidays.*.open_to' => ['nullable', 'date_format:H:i'],
            'away' => ['sometimes', 'array'],
            'away.enabled' => ['required_with:away', 'boolean'],
            'away.text' => ['nullable', 'string', 'max:1000'],
            'outside_hours' => ['sometimes', 'in:hold,available'],
            'alert_membership_id' => ['sometimes', 'nullable', 'uuid'],
            'reply_target_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'reply_warn_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'window_warning_minutes' => ['sometimes', 'integer', 'min:15', 'max:720'],
        ]);
        foreach ((array) ($data['number_hours'] ?? []) as $numberId => $week) {
            if (! is_string($numberId) || ! PhoneNumber::query()->whereKey($numberId)->exists()) { // RLS: this workspace's numbers
                throw ValidationException::withMessages(['number_hours' => 'Choose WhatsApp numbers connected to this workspace.']);
            }
            foreach ($week as $day => $hours) {
                if ($hours['open'] && $hours['from'] >= $hours['to']) {
                    throw ValidationException::withMessages(["number_hours.{$numberId}.{$day}.to" => 'Closing time must be after opening time.']);
                }
            }
        }
        $this->checkRanges($data);
        if (isset($data['alert_membership_id']) && ! TenantMembership::query()->active()->whereKey($data['alert_membership_id'])->exists()) {
            throw ValidationException::withMessages(['alert_membership_id' => 'Choose a teammate in this workspace.']);
        }
        if (isset($data['number_hours']) || isset($data['holidays'])) {
            $this->entitlements->ensureEnabled($this->context->tenant(), FeatureKey::BusinessHours);
        }
        $tenant = $this->context->tenant();
        if (($data['business_hours']['enabled'] ?? false) === true) {
            $this->entitlements->ensureEnabled($tenant, FeatureKey::BusinessHours);
            foreach ($data['business_hours']['days'] as $day => $hours) {
                if ($hours['open'] && $hours['from'] >= $hours['to']) {
                    throw ValidationException::withMessages(["business_hours.days.{$day}.to" => 'Closing time must be after opening time.']);
                }
            }
        }
        if (($data['routing'] ?? null) === 'round_robin') {
            $this->entitlements->ensureEnabled($tenant, FeatureKey::AutoRouting);
        }

        $settings = $tenant->settings ?? [];
        $before = (array) ($settings['inbox'] ?? []);
        // Lists are replaced as a whole (a removed holiday or number override disappears).
        $settings['inbox'] = array_merge($before, $data);
        $tenant->forceFill(['settings' => $settings])->save();
        $this->audit->record('tenant.inbox_settings_updated', $tenant, before: $before, after: $data);
        if (array_intersect(array_keys($data), ['business_hours', 'number_hours', 'holidays', 'away', 'outside_hours', 'alert_membership_id']) !== []) {
            app(SettingsLog::class)->record('hours', 'Changed business hours');
        }

        return $this->inboxSettings();
    }

    /**
     * Closing after opening; a break comes after the first range and closes after it opens; special
     * hours end on or after they start. Past midnight isn't supported.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkRanges(array $data): void
    {
        $weeks = [];
        if (isset($data['business_hours']['days'])) {
            $weeks['business_hours.days'] = $data['business_hours']['days'];
        }
        foreach ((array) ($data['number_hours'] ?? []) as $id => $week) {
            $weeks["number_hours.{$id}"] = $week;
        }
        foreach ($weeks as $path => $week) {
            foreach ((array) $week as $day => $h) {
                $from2 = $h['from2'] ?? null;
                $to2 = $h['to2'] ?? null;
                if (($from2 === null) !== ($to2 === null)) {
                    throw ValidationException::withMessages(["{$path}.{$day}.to2" => 'Give both times of the second range, or neither.']);
                }
                if ($h['open'] && $from2 !== null && ($from2 < $h['to'] || $from2 >= $to2)) {
                    throw ValidationException::withMessages(["{$path}.{$day}.from2" => 'The second range starts after the first one ends and closes after it opens.']);
                }
            }
        }
        foreach ((array) ($data['holidays'] ?? []) as $i => $h) {
            $from = $h['from'] ?? $h['date'] ?? null;
            if (isset($h['to']) && $from !== null && $h['to'] < $from) {
                throw ValidationException::withMessages(["holidays.{$i}.to" => 'The last day is on or after the first day.']);
            }
            if (! ($h['closed'] ?? true) && (($h['open_from'] ?? null) === null || ($h['open_to'] ?? null) === null || $h['open_from'] >= $h['open_to'])) {
                throw ValidationException::withMessages(["holidays.{$i}.open_to" => 'Give the opening and closing time, closing after opening.']);
            }
        }
    }

    /**
     * The line above the Inbox while closed (handoff II.5): "Closed · UAE National Day · opens on
     * Friday 4 Dec at 09:00 · away message on · 2 waiting · 1 window closes before you open". Open:
     * nothing is shown.
     */
    public function hoursStatus(Request $request): JsonResponse
    {
        $tenant = $this->context->tenant();
        $number = $request->query('phone_number_id');
        $number = is_string($number) && $number !== '' ? $number : null;
        $settings = InboxTools::settings($tenant);
        $open = ! BusinessHours::enabled($tenant) || BusinessHours::isOpen($tenant, $number);
        if ($open) {
            return response()->json(['data' => ['open' => true]]);
        }
        $membership = $this->context->membership() ?? abort(403);
        $held = $this->access->scopeChats(Conversation::query(), $membership)->where('status', ConversationStatus::Open->value)
            ->whereNotNull('held_until')->where('reply_state', ReplyState::NEEDS_REPLY)->when($number, fn ($q, $id) => $q->where('phone_number_id', $id));
        $local = now()->setTimezone(BusinessHours::timezone($tenant));
        $special = BusinessHours::special($tenant, $local->toDateString());

        return response()->json(['data' => [
            'open' => false,
            'special' => $special !== null && $special['name'] !== '' ? $special['name'] : null,
            'opens_at' => BusinessHours::nextOpen($tenant, $number)?->toIso8601String(),
            'opens_label' => BusinessHours::nextOpenLabel($tenant, $number),
            'away_on' => $settings['away']['enabled'],
            'waiting' => (clone $held)->count(),
            'closes_before_open' => (clone $held)->whereColumn('window_expires_at', '<', 'held_until')->count(),
        ]]);
    }

    /** Settings › Business hours › Check a time: open or closed, the exact away message, when the chat would be assigned, and whether its window survives. */
    public function checkTime(Request $request): JsonResponse
    {
        $data = $request->validate(['at' => ['required', 'date'], 'phone_number_id' => ['nullable', 'uuid']]);
        $tenant = $this->context->tenant();
        $at = Carbon::parse($data['at'])->utc();
        $number = $data['phone_number_id'] ?? null;
        $settings = InboxTools::settings($tenant);
        $open = ! BusinessHours::enabled($tenant) || BusinessHours::isOpen($tenant, $number, $at);
        $next = $open ? $at : BusinessHours::nextOpen($tenant, $number, $at);

        return response()->json(['data' => [
            'open' => $open,
            'away_message' => ! $open && $settings['away']['enabled'] ? AfterHours::render($settings['away']['text'], $tenant, $number, null, $at) : null,
            'assigned_at' => $settings['outside_hours'] === 'available' ? $at->toIso8601String() : $next?->toIso8601String(),
            'opens_label' => $open ? null : BusinessHours::nextOpenLabel($tenant, $number, $at),
            // A customer writing then keeps their window for 24 hours: does it last until opening?
            'window_survives' => $next !== null && $at->copy()->addHours(24)->gte($next),
        ]]);
    }

    // ── Notifications (the bell) ───────────────────────────────────────────────────────────

    /**
     * Everything the header bell and the desktop notifier need in one small, cheap call:
     * the member's own notifications (assignments, mentions, returning snoozes) and the
     * conversations with unread customer messages that are theirs to answer.
     */
    public function notifications(): JsonResponse
    {
        $membership = $this->context->membership()?->loadMissing('role') ?? abort(403);
        $me = $membership->id;
        // The last 30 days (the phone's Notifications screen); the header bell shows the newest of them.
        $items = MemberNotification::query()->where('membership_id', $me)->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        // Unread conversations that are theirs to answer: assigned to them, or (Owner/Admin) not assigned
        // to anyone. Agents never see other people's chats here either.
        $unread = fn () => $this->access->scopeChats(Conversation::query(), $membership)
            ->where('status', ConversationStatus::Open->value)->where('unread_count', '>', 0)->whereNotNull('last_inbound_at')
            ->where(fn ($q) => $q->whereNull('assigned_membership_id')->orWhere('assigned_membership_id', $me))
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
        $conversations = $unread()->with('contact')->orderByDesc('last_inbound_at')->limit(10)->get();

        return response()->json(['data' => [
            'unread' => MemberNotification::query()->where('membership_id', $me)->whereNull('read_at')->count(),
            'items' => $items->map(fn (MemberNotification $n) => [
                'id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'url' => $n->url,
                'read' => $n->read_at !== null, 'created_at' => $n->created_at?->toIso8601String(),
            ]),
            'unread_conversations' => $unread()->count(),
            'messages' => $conversations->map(fn (Conversation $c) => [
                'conversation_id' => $c->id,
                'contact' => $c->contact?->displayName() ?? 'WhatsApp user',
                'preview' => $c->last_message_direction === Message::INBOUND ? (string) $c->last_message_preview : 'New message',
                'unread_count' => $c->unread_count,
                'at' => $c->last_inbound_at?->toIso8601String(),
                'url' => "/inbox?c={$c->id}",
            ]),
        ]]);
    }

    public function readNotifications(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['nullable', 'uuid']]);
        MemberNotification::query()->where('membership_id', $this->context->membership()?->id)->whereNull('read_at')
            ->when($data['id'] ?? null, fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return $this->notifications();
    }

    // ── Dashboard numbers ──────────────────────────────────────────────────────────────────

    /**
     * Dashboard › Today's work: the same counts as the Inbox tabs (InboxCounts), so "Needs reply"
     * on the Dashboard is always the number on the Inbox tab. Message figures are kept apart:
     * today's conversation traffic, and campaign messages this month.
     */
    public function dashboard(Request $request, InboxCounts $counts): JsonResponse
    {
        $membership = $this->context->membership()?->loadMissing('role') ?? abort(403);
        // The number chosen in the top bar (CN-02): every figure is for that number only.
        $number = $request->validate(['phone_number_id' => ['nullable', 'uuid']])['phone_number_id'] ?? null;
        $tenant = $this->context->tenant();
        $today = now()->setTimezone($tenant->timezone ?: 'UTC')->startOfDay()->utc();
        $month = now()->setTimezone($tenant->timezone ?: 'UTC')->startOfMonth()->utc();

        $c = $counts->counts($membership, $number);
        // Messages follow chat visibility: agents count only the chats assigned to them.
        $messages = fn () => ($this->access->seesAllChats($membership)
            ? $this->access->scope(Message::query(), $membership, 'phone_number_id')
            : Message::query()->whereIn('conversation_id', $this->access->scopeChats(Conversation::query(), $membership)->select('id')))
            ->when($number, fn ($q, string $id) => $q->where('phone_number_id', $id));
        $conversations = fn () => $this->access->scopeChats(Conversation::query()->whereNotNull('last_message_at'), $membership)
            ->when($number, fn ($q, string $id) => $q->where('phone_number_id', $id));

        return response()->json(['data' => [
            // Today's work (the Inbox's own counts).
            'needs_reply' => $c['needs_reply'],
            'needs_reply_unassigned' => $c['needs_reply_unassigned'],
            'needs_reply_mine' => $c['needs_reply_mine'],
            'after_hours' => $c['after_hours'],
            'older_no_reply' => $c['older_no_reply'],
            // Earlier names, kept with the same meaning as above for older clients.
            'waiting_for_reply' => $c['needs_reply'],
            'unassigned' => $c['needs_reply_unassigned'],
            'mine' => $c['needs_reply_mine'],
            'open' => $conversations()->where('status', ConversationStatus::Open->value)->count(),
            // Traffic today, and campaigns separately.
            'conversations_today' => $conversations()->where('last_inbound_at', '>=', $today)->count(),
            'messages_sent_today' => $messages()->where('direction', Message::OUTBOUND)->whereNull('campaign_id')->where('created_at', '>=', $today)->count(),
            'messages_received_today' => $messages()->where('direction', Message::INBOUND)->where('created_at', '>=', $today)->count(),
            'campaign_messages_today' => $messages()->whereNotNull('campaign_id')->where('created_at', '>=', $today)->count(),
            'campaign_messages_this_month' => $messages()->whereNotNull('campaign_id')->where('created_at', '>=', $month)->count(),
            // The phone's Home (mobile brief): the last 7 days, oldest first, today last.
            'week' => $this->week($membership, $number),
            // The phone's Action Centre (mobile brief v5): counts that each open a filtered list.
            'action' => $this->actionCentre($membership, $number),
        ]]);
    }

    /**
     * New enquiries and the median first reply per day for the last 7 days, the share answered within
     * the reply target, and deals marked won this week. Limited to what this member can see.
     *
     * @return array<string, mixed>
     */
    private function week(TenantMembership $membership, ?string $number): array
    {
        $tenant = $this->context->tenant();
        $tz = $tenant->timezone ?: 'UTC';
        $days = collect(range(6, 0))->map(fn (int $i) => now($tz)->startOfDay()->subDays($i)->format('Y-m-d'));
        $from = now($tz)->startOfDay()->subDays(6)->utc();
        $target = InboxTools::settings($tenant)['reply_target_minutes'] * 60;

        $numbers = $this->access->scope(PhoneNumber::query(), $membership)->when($number, fn ($q, string $id) => $q->whereKey($id))->pluck('id');
        $everything = $number === null && $this->access->seesAllChats($membership) && $this->access->grantedIds($membership) === null;
        $enquiries = fn () => Enquiry::query()->when(! $everything, fn ($q) => $q->whereIn('conversation_id',
            $this->access->scopeChats(Conversation::query(), $membership)->when($number, fn ($c, string $id) => $c->where('phone_number_id', $id))->select('id')));

        $new = $enquiries()->where('started_at', '>=', $from)
            ->selectRaw("to_char(started_at AT TIME ZONE ?, 'YYYY-MM-DD') AS d, count(*) AS n", [$tz])->groupBy('d')->pluck('n', 'd');
        $replies = DB::table('inbox_response_times')->where('tenant_id', $tenant->id)->where('kind', 'first_response')
            ->where('ended_at', '>=', $from)->whereIn('phone_number_id', $numbers);
        $median = (clone $replies)->selectRaw("to_char(ended_at AT TIME ZONE ?, 'YYYY-MM-DD') AS d, percentile_cont(0.5) WITHIN GROUP (ORDER BY business_seconds) AS m", [$tz])
            ->groupBy('d')->pluck('m', 'd');
        $all = (clone $replies)->selectRaw("count(*) AS total, count(*) FILTER (WHERE business_seconds <= {$target}) AS on_time,
            percentile_cont(0.5) WITHIN GROUP (ORDER BY business_seconds) AS median")->first();
        $won = CrmStage::query()->where('group', CrmStage::WON)->pluck('id');

        return [
            'days' => $days->values()->all(),
            'new_enquiries' => $days->map(fn (string $d) => (int) ($new[$d] ?? 0))->values()->all(),
            'first_reply_median_seconds' => $days->map(fn (string $d) => isset($median[$d]) ? (int) round((float) $median[$d]) : null)->values()->all(),
            'replies' => (int) ($all->total ?? 0),
            'median_seconds' => isset($all->median) ? (int) round((float) $all->median) : null,
            'on_time_pct' => ($all->total ?? 0) > 0 ? (int) round(100 * (int) $all->on_time / (int) $all->total) : null,
            'target_seconds' => $target,
            'won' => $enquiries()->whereIn('stage_id', $won)->where('stage_changed_at', '>=', $from)->count(),
        ];
    }

    /**
     * Action Centre counts. Agents count their own chats and follow-ups; people who see every chat count
     * the team's. Windows "closing" end within 2 hours and still need a reply.
     *
     * @return array<string, int>
     */
    private function actionCentre(TenantMembership $membership, ?string $number): array
    {
        $team = $this->access->seesAllChats($membership);
        $closing = $this->access->scopeChats(Conversation::query(), $membership)
            ->when($number, fn ($q, string $id) => $q->where('phone_number_id', $id))
            ->where('status', ConversationStatus::Open->value)->where('reply_state', 'needs_reply')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->when(! $team, fn ($q) => $q->where('assigned_membership_id', $membership->id))
            ->where('window_expires_at', '>', now())->where('window_expires_at', '<=', now()->addHours(2))->count();
        $tz = $this->context->tenant()->timezone ?: 'UTC';
        $steps = fn () => DB::table('next_steps')->where('tenant_id', $membership->tenant_id)->whereNull('done_at')->whereNull('cancelled_at')
            ->when(! $team, fn ($q) => $q->where('assigned_membership_id', $membership->id));
        $openStages = CrmStage::query()->where('group', CrmStage::OPEN)->pluck('id');

        return [
            'closing_soon' => $closing,
            'followups_today' => $steps()->where('due_at', '>=', now())->where('due_at', '<=', now($tz)->endOfDay()->utc())->count(),
            'followups_overdue' => $steps()->where('due_at', '<', now())->count(),
            'mentions_unread' => MemberNotification::query()->where('membership_id', $membership->id)->where('type', 'mention')->whereNull('read_at')->count(),
            'open_deals' => Enquiry::query()->where(fn ($q) => $q->whereIn('stage_id', $openStages)->orWhereNull('stage_id'))->count(),
        ];
    }

    private function authorizeThread(Conversation $conversation): void
    {
        $membership = $this->context->membership()?->loadMissing('role') ?? abort(403);
        $this->access->ensureCanSeeChat($membership, $conversation);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<string, string> membership id → member name
     */
    private function memberNames(array $ids): array
    {
        return TenantMembership::query()->whereIn('id', $ids)->with('user:id,name')->get()->mapWithKeys(fn (TenantMembership $m) => [$m->id => (string) ($m->user->name ?? 'Member')])->all();
    }
}
