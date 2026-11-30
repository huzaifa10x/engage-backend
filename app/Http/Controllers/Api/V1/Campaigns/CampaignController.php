<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Application\Campaigns\ManageCampaigns;
use App\Application\WhatsApp\MarketingMessages;
use App\Domain\Access\PhoneVisibility;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Services\Personalizer;
use App\Domain\Compliance\ComplianceSettings;
use App\Domain\Crm\Models\Segment;
use App\Domain\Crm\Services\SegmentQuery;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Services\MessagingLimits;
use App\Domain\Messaging\Services\SendThroughput;
use App\Domain\Plans\Entitlements\EntitlementService;
use App\Domain\Plans\FeatureKey;
use App\Domain\Pricing\CostEstimator;
use App\Domain\Templates\Models\MessageTemplate;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TemplateResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Campaigns (broadcasts): an approved template sent to a segment, with delivery numbers. */
final class CampaignController extends Controller
{
    public function __construct(private readonly ManageCampaigns $campaigns) {}

    public function index(Request $request): JsonResponse
    {
        // The number chosen in the top bar (CN-02).
        $number = $request->validate(['phone_number_id' => ['nullable', 'uuid']])['phone_number_id'] ?? null;
        $list = Campaign::query()->with('phoneNumber.wabaAccount')->when($number, fn ($q, string $id) => $q->where('phone_number_id', $id))
            ->orderByDesc('created_at')->limit(200)->get();

        return response()->json(['data' => $list->map(fn (Campaign $c) => $this->present($c))]);
    }

    public function show(Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($campaign->load('phoneNumber')) + ['failure_reasons' => $this->campaigns->failureReasons($campaign)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $campaign = $this->campaigns->save(null, $this->input($request));

        return response()->json(['data' => $this->present($campaign->load('phoneNumber'))], 201);
    }

    public function update(Request $request, Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($this->campaigns->save($campaign, $this->input($request))->load('phoneNumber'))]);
    }

    public function destroy(Campaign $campaign): JsonResponse
    {
        $this->campaigns->delete($campaign);

        return response()->json(null, 204);
    }

    /**
     * Audience size before saving — "182 match · 176 eligible" — with every limit that could
     * hold the send back: the plan's monthly reach, Meta's daily messaging limit for the business,
     * the number's quality rating, the frequency cap and quiet hours.
     */
    public function audience(Request $request, EntitlementService $entitlements, TenantContext $context): JsonResponse
    {
        $data = $request->validate([
            'segment_id' => ['nullable', 'uuid'],
            'audience_tag' => ['nullable', 'string', 'max:40'],
            'filter' => ['nullable'],
            'template_id' => ['nullable', 'uuid'],
            'phone_number_id' => ['nullable', 'uuid'],
            'opted_in_only' => ['nullable', 'boolean'],
        ]);
        // Soft consent (Batch 7): the counts show everyone not opted out; unknown contacts need the tick at launch.
        $optedInOnly = false;
        $filter = app(SegmentQuery::class)->filter($data['filter'] ?? null);
        $segment = isset($data['segment_id']) ? Segment::query()->findOrFail($data['segment_id']) : null;
        $template = isset($data['template_id']) ? MessageTemplate::query()->find($data['template_id']) : null;
        $category = $template?->category;
        $number = isset($data['phone_number_id']) ? PhoneNumber::query()->find($data['phone_number_id']) : null;
        $tenant = $context->tenant();
        $settings = ComplianceSettings::for($tenant);
        $marketing = strtoupper((string) $category) === 'MARKETING';
        $daily = $number !== null ? app(MessagingLimits::class)->summary($number) : null;

        $counts = $this->campaigns->counts(['match' => $segment->match ?? 'all', 'rules' => $segment->rules ?? [], 'tag' => $data['audience_tag'] ?? null, 'filter' => $filter], $category, $optedInOnly, $number?->id !== null ? (string) $number->id : null);
        $reach = $entitlements->for($tenant)->get(FeatureKey::CampaignReachMonthly);

        return response()->json(['data' => $counts + [
            'category' => $category,
            'reach_limit' => $reach->limit,
            'reach_used' => $entitlements->usage($tenant, FeatureKey::CampaignReachMonthly) ?? 0,
            // Meta's daily messaging limit for the business (all its numbers), enforced by the platform:
            // people it may start a conversation with per moving 24 hours, how many are used, and when room frees up.
            'messaging_limit' => $daily['limit'] ?? null,
            'messaging_limit_tier' => $number?->messaging_limit_tier,
            'messaging_used' => $daily['used'] ?? 0,
            'messaging_remaining' => $daily['remaining'] ?? null,
            'messaging_available_at' => $daily['available_at'] ?? null,
            'quality_rating' => $number?->quality_rating,
            'max_mps' => $number !== null ? app(SendThroughput::class)->limitFor($number) : null,
            // Sending speed for this workspace's plan; not selectable by the sender.
            'send_rate_per_hour' => $this->campaigns->sendRatePerHour(),
            'frequency_cap' => $marketing ? $settings->marketingFrequencyCap : 0,
            'quiet_until' => $marketing ? $settings->quietUntil(now(), $tenant->timezone ?: 'UTC')?->toIso8601String() : null,
            'quiet_hours' => $settings->quietHoursEnabled ? ['start' => $settings->quietHoursStart, 'end' => $settings->quietHoursEnd, 'timezone' => $tenant->timezone ?: 'UTC'] : null,
            // What Meta will charge (USD, paid by the client to Meta), for the contacts that would receive it.
            'cost_estimate' => $template !== null
                ? app(CostEstimator::class)->estimate($this->campaigns->eligibleQuery(['match' => $segment->match ?? 'all', 'rules' => $segment->rules ?? [], 'tag' => $data['audience_tag'] ?? null, 'filter' => $filter], $category, $optedInOnly, $number?->id !== null ? (string) $number->id : null), $category, $number?->id)
                : null,
            // Meta re-categorised the template recently: the price changed with it.
            'category_change' => TemplateResource::categoryChange($template),
        ]]);
    }

    /** The message as real recipients will see it: the first eligible contacts, variables filled in. */
    public function preview(Request $request, Personalizer $personalizer): JsonResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'uuid'],
            'segment_id' => ['nullable', 'uuid'],
            'audience_tag' => ['nullable', 'string', 'max:40'],
            'filter' => ['nullable'],
            'variables' => ['nullable', 'array'],
            'variables.header' => ['nullable', 'array', 'max:1'],
            'variables.header.*' => ['nullable', 'string', 'max:60'],
            'variables.body' => ['nullable', 'array', 'max:50'],
            'variables.body.*' => ['nullable', 'string', 'max:1024'],
        ]);
        $template = MessageTemplate::query()->findOrFail($data['template_id']);
        $segment = isset($data['segment_id']) ? Segment::query()->findOrFail($data['segment_id']) : null;
        $definition = $template->variables();
        $fill = function (string $text, array $names, array $values): string {
            foreach ($names as $i => $name) {
                $text = (string) preg_replace('/\{\{\s*'.preg_quote((string) $name, '/').'\s*\}\}/', addcslashes((string) ($values[$i] ?? ''), '\\$'), $text);
            }

            return $text;
        };

        $contacts = $this->campaigns->eligibleQuery(['match' => $segment->match ?? 'all', 'rules' => $segment->rules ?? [], 'tag' => $data['audience_tag'] ?? null,
            'filter' => app(SegmentQuery::class)->filter($data['filter'] ?? null)], $template->category)
            ->orderBy('id')->limit(3)->get();

        return response()->json(['data' => $contacts->map(function (Contact $contact) use ($template, $definition, $data, $personalizer, $fill) {
            $header = array_map(fn ($v) => $personalizer->resolve((string) $v, $contact), array_values((array) ($data['variables']['header'] ?? [])));
            $body = array_map(fn ($v) => $personalizer->resolve((string) $v, $contact), array_values((array) ($data['variables']['body'] ?? [])));

            return [
                'contact' => ['id' => $contact->id, 'display_name' => $contact->displayName(), 'phone' => app(PhoneVisibility::class)->show($contact->wa_id)],
                'header' => $template->headerFormat() === 'TEXT' ? $fill((string) ($template->component('HEADER')['text'] ?? ''), $definition['header'], $header) : null,
                'body' => $fill((string) ($template->component('BODY')['text'] ?? ''), $definition['body'], $body),
                'footer' => $template->component('FOOTER')['text'] ?? null,
                // An empty personalised value means this contact would be skipped, never sent "{{1}}".
                'skipped' => in_array('', array_merge($header, $body), true),
            ];
        })]);
    }

    public function pause(Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($this->campaigns->pause($campaign)->load('phoneNumber'))]);
    }

    public function resume(Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($this->campaigns->resume($campaign)->load('phoneNumber'))]);
    }

    public function duplicate(Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($this->campaigns->duplicate($campaign)->load('phoneNumber'))], 201);
    }

    /** Per-recipient report as CSV: who got it, who did not, and why. */
    public function export(Campaign $campaign, TenantContext $context): StreamedResponse
    {
        $tenant = $context->tenant();
        $membership = $context->membership();
        $query = CampaignRecipient::query()->with(['contact' => fn ($q) => $q->withTrashed(), 'message'])->where('campaign_id', $campaign->id)->orderBy('id');

        return response()->streamDownload(fn () => $context->run($tenant, function () use ($query): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['phone', 'name', 'status', 'reason', 'error_code', 'sent_at'], ',', '"', '');
            $query->chunk(1000, function ($rows) use ($out): void {
                /** @var CampaignRecipient $r */
                foreach ($rows as $r) {
                    $name = (string) ($r->contact->name ?? $r->contact->profile_name ?? '');
                    fputcsv($out, [
                        (string) app(PhoneVisibility::class)->show($r->contact?->wa_id),
                        preg_match('/^[=+\-@]/', $name) === 1 ? "'".$name : $name,
                        $r->message !== null ? ($r->message->status->value === 'accepted' ? 'sent' : $r->message->status->value) : $r->status,
                        (string) ($r->message->error_title ?? $r->reason ?? ''),
                        (string) ($r->message->error_code ?? ''),
                        $r->message?->created_at?->utc()->format('Y-m-d H:i:s') ?? '',
                    ], ',', '"', '');
                }
            });
            fclose($out);
        }, $membership), 'campaign-'.preg_replace('/[^a-z0-9]+/i', '-', $campaign->name).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function launch(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate(['scheduled_at' => ['nullable', 'date', 'after:now', 'before:+6 months'], 'consent_confirmed' => ['nullable', 'boolean']]);

        $campaign = $this->campaigns->launch($campaign, isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null, (bool) ($data['consent_confirmed'] ?? false));

        return response()->json(['data' => $this->present($campaign->load('phoneNumber'))]);
    }

    public function cancel(Campaign $campaign): JsonResponse
    {
        return response()->json(['data' => $this->present($this->campaigns->cancel($campaign)->load('phoneNumber'))]);
    }

    /** Who got it, who was skipped and why. */
    public function recipients(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'queued', 'skipped', 'failed'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = CampaignRecipient::query()->with(['contact', 'message'])->where('campaign_id', $campaign->id)
            ->when($data['status'] ?? null, fn ($q, string $s) => $q->where('status', $s))
            ->orderBy('id')->cursorPaginate((int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => collect($page->items())->map(fn (CampaignRecipient $r) => [
                'id' => $r->id,
                'contact' => $r->contact !== null ? ['id' => $r->contact->id, 'display_name' => $r->contact->displayName(), 'phone' => app(PhoneVisibility::class)->show($r->contact->wa_id)] : null,
                // One word for the whole journey: before WhatsApp (recipient) or after (message).
                'status' => $r->message !== null ? $r->message->status->value : $r->status,
                'reason' => $r->message->error_title ?? $r->reason,
            ]),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone_number_id' => ['required', 'uuid'],
            'template_id' => ['required', 'uuid'],
            'segment_id' => ['nullable', 'uuid'],
            'audience_tag' => ['nullable', 'string', 'max:40'],
            'filter' => ['nullable'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'objective' => ['nullable', Rule::in(['promo', 'announcement', 're_engagement', 'reminder', 'update', 'other'])],
            'opted_in_only' => ['nullable', 'boolean'],
            'media_id' => ['nullable', 'uuid'],
            'variables' => ['nullable', 'array'],
            'variables.header' => ['nullable', 'array', 'max:1'],
            'variables.header.*' => ['nullable', 'string', 'max:60'],
            'variables.body' => ['nullable', 'array', 'max:50'],
            'variables.body.*' => ['nullable', 'string', 'max:1024'],
            'variables.buttons' => ['nullable', 'array', 'max:10'],
            'variables.buttons.*' => ['nullable', 'string', 'max:2000'],
            // A/B test (validated in full by ManageCampaigns).
            'ab_test' => ['nullable', 'array'],
            'ab_test.enabled' => ['nullable', 'boolean'],
            'ab_test.kind' => ['nullable', 'string', 'max:20'],
            'ab_test.goal' => ['nullable', 'string', 'max:20'],
            'ab_test.min_sample' => ['nullable', 'integer', 'min:10', 'max:100000'],
            'ab_test.test_percent' => ['nullable', 'integer'],
            'ab_test.auto_send_winner' => ['nullable', 'boolean'],
            'ab_test.b_delay_hours' => ['nullable', 'integer'],
            'ab_test.template_id' => ['nullable', 'uuid'],
            'ab_test.media_id' => ['nullable', 'uuid'],
            'ab_test.variables' => ['nullable', 'array'],
            'ab_test.variables.header' => ['nullable', 'array', 'max:1'],
            'ab_test.variables.header.*' => ['nullable', 'string', 'max:60'],
            'ab_test.variables.body' => ['nullable', 'array', 'max:50'],
            'ab_test.variables.body.*' => ['nullable', 'string', 'max:1024'],
            'ab_test.variables.buttons' => ['nullable', 'array', 'max:10'],
            'ab_test.variables.buttons.*' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** A/B test on 20%: send the winner (or the owner's choice) to the rest of the list. */
    public function sendRest(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate(['variant' => ['required', Rule::in(['A', 'B'])]]);

        return response()->json(['data' => $this->present($this->campaigns->sendRest($campaign, $data['variant'])->load('phoneNumber'))]);
    }

    private function routeOf(Campaign $c): string
    {
        $waba = $c->phoneNumber?->wabaAccount;

        return MarketingMessages::enabled() && strtoupper((string) $c->template_category) === 'MARKETING' && $waba?->usesMarketingMessagesApi()
            ? MarketingMessages::ROUTE_MM : MarketingMessages::ROUTE_CLOUD;
    }

    /** @return array<string, mixed> */
    private function present(Campaign $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'status' => $c->status->value,
            'phone_number' => $c->phoneNumber !== null ? [
                'id' => $c->phoneNumber->id,
                'display' => $c->phoneNumber->verified_name ?? $c->phoneNumber->display_phone_number,
            ] : null,
            'template' => ['id' => $c->message_template_id, 'name' => $c->template_name, 'language' => $c->template_language, 'category' => $c->template_category],
            // How its marketing messages go out right now: mm_api (Marketing Messages API, optimised
            // delivery) when the number's account is onboarded, otherwise cloud_api. Never blocks sending.
            'send_route' => $this->routeOf($c),
            'variables' => $c->variables ?? ['header' => [], 'body' => [], 'buttons' => (object) []],
            'media_id' => $c->media_id,
            'segment_id' => $c->segment_id,
            'audience_tag' => $c->audience_tag,
            'audience_filter' => $c->getAttribute('audience_filter'),
            'audience_name' => $c->audience['name'] ?? null,
            'notes' => $c->notes,
            'objective' => $c->objective,
            'batch_per_hour' => $c->batch_per_hour,
            'next_batch_at' => $c->next_batch_at?->toIso8601String(),
            'wait_reason' => $c->getAttribute('wait_reason'),
            'paused_at' => $c->paused_at?->toIso8601String(),
            'pause_reason' => $c->pause_reason,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(),
            'started_at' => $c->started_at?->toIso8601String(),
            'completed_at' => $c->completed_at?->toIso8601String(),
            'failure_reason' => $c->failure_reason,
            'stats' => $this->campaigns->stats($c),
            'cost_estimate' => $c->cost_estimate,
            'opted_in_only' => $c->opted_in_only,
            'consent_confirmation' => $c->consent_confirmation,
            'ab_test' => $c->ab_test,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
