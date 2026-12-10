<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Application\WhatsApp\AccessRevocation;
use App\Domain\WhatsApp\Events\MetaAccessRejected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The single place the platform talks to Meta's Graph API. Every method maps 1:1 to an endpoint
 * in Meta's documentation (Graph v27.0; the version is one config value, META_GRAPH_VERSION) — nothing invented. Business-token calls carry
 * appsecret_proof. Tokens are never logged.
 */
final class GraphClient
{
    public function __construct(
        private readonly string $appId,
        private readonly string $appSecret,
        private readonly string $version,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    /** Used only when META_GRAPH_VERSION is empty or malformed: a call must never go out unversioned. */
    public const DEFAULT_VERSION = 'v27.0';

    public static function fromConfig(): self
    {
        return new self(
            (string) config('engage.meta.app_id'),
            (string) config('engage.meta.app_secret'),
            self::versionFrom(config('engage.meta.graph_version')),
            (string) config('engage.meta.graph_url', 'https://graph.facebook.com'),
            (int) config('engage.meta.timeout', 20),
        );
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * The Graph API version every call uses. A call without a version in its path would run on
     * whatever default version is set for the app in the App Dashboard, so an empty or malformed
     * value is never passed through: it falls back to DEFAULT_VERSION, with a warning.
     */
    public static function versionFrom(mixed $configured): string
    {
        $value = is_string($configured) ? trim($configured) : '';
        if (preg_match('/^v\d{2}\.\d$/', $value) === 1) {
            return $value;
        }
        Log::warning('META_GRAPH_VERSION is empty or not like v27.0; using the default.', ['configured' => $value, 'using' => self::DEFAULT_VERSION]);

        return self::DEFAULT_VERSION;
    }

    public function appId(): string
    {
        return $this->appId;
    }

    // ── Embedded Signup onboarding (Tech Provider) ─────────────────────────────────────────

    /** GET /oauth/access_token — exchange the Embedded Signup code (30s TTL) for a business token. */
    public function exchangeCode(string $code): string
    {
        $this->assertConfigured();

        $body = $this->send('GET', 'oauth/access_token', null, [
            'client_id' => $this->appId,
            'client_secret' => $this->appSecret,
            'code' => $code,
        ]);

        $token = $body['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new MetaApiException('Meta did not return a business token.', 200);
        }

        return $token;
    }

    /**
     * GET /debug_token — validate a token with the app access token.
     *
     * @return array<string, mixed>
     */
    public function debugToken(string $token): array
    {
        $this->assertConfigured();

        $body = $this->send('GET', 'debug_token', null, [
            'input_token' => $token,
            'access_token' => $this->appId.'|'.$this->appSecret,
        ]);

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    // ── Conversions to Meta (whatsapp_business_manage_events) ─────────────────────────────

    /**
     * POST /<WABA_ID>/dataset — the dataset this account reports conversion events to. Meta creates
     * it the first time and returns the existing one after that.
     */
    public function createDataset(string $wabaId, string $token): string
    {
        // An empty JSON object: Meta refuses an empty array ("[]") as the request body (code 100).
        $body = $this->send('POST', "{$wabaId}/dataset", $token, emptyObject: true);
        $id = $body['id'] ?? null;
        if (! is_scalar($id) || (string) $id === '') {
            throw new MetaApiException('Meta did not return a dataset ID.', 200);
        }

        return (string) $id;
    }

    /**
     * POST /<DATASET_ID>/events — up to 1,000 conversion events in one request. Returns Meta's answer
     * (events_received, messages, fbtrace_id).
     *
     * @param  list<array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function sendConversionEvents(string $datasetId, array $events, string $token, string $partnerAgent = 'engageX'): array
    {
        return $this->send('POST', "{$datasetId}/events", $token, ['data' => $events, 'partner_agent' => $partnerAgent]);
    }

    /** POST /<WABA_ID>/subscribed_apps */
    public function subscribeApp(string $wabaId, string $token): bool
    {
        return (bool) ($this->send('POST', "{$wabaId}/subscribed_apps", $token)['success'] ?? false);
    }

    /**
     * GET /<WABA_ID>/subscribed_apps — every app currently subscribed to this WABA's webhooks.
     *
     * @return list<array{id: string, name: ?string, link: ?string}>
     */
    public function listSubscribedApps(string $wabaId, string $token): array
    {
        $body = $this->send('GET', "{$wabaId}/subscribed_apps", $token);

        $apps = [];
        foreach ((array) ($body['data'] ?? []) as $row) {
            $app = is_array($row) ? ($row['whatsapp_business_api_data'] ?? null) : null;
            if (! is_array($app) || ! isset($app['id'])) {
                continue;
            }
            $apps[] = [
                'id' => (string) $app['id'],
                'name' => isset($app['name']) && $app['name'] !== '' ? (string) $app['name'] : null,
                'link' => isset($app['link']) && $app['link'] !== '' ? (string) $app['link'] : null,
            ];
        }

        return $apps;
    }

    /** DELETE /<WABA_ID>/subscribed_apps */
    public function unsubscribeApp(string $wabaId, string $token): bool
    {
        return (bool) ($this->send('DELETE', "{$wabaId}/subscribed_apps", $token)['success'] ?? false);
    }

    /** POST /<PHONE_NUMBER_ID>/register — sets the two-step verification PIN. */
    public function registerPhoneNumber(string $phoneNumberId, string $pin, string $token): bool
    {
        return (bool) ($this->send('POST', "{$phoneNumberId}/register", $token, [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ])['success'] ?? false);
    }

    /** POST /<PHONE_NUMBER_ID>/deregister (not allowed for coexistence numbers). */
    public function deregisterPhoneNumber(string $phoneNumberId, string $token): bool
    {
        return (bool) ($this->send('POST', "{$phoneNumberId}/deregister", $token)['success'] ?? false);
    }

    /**
     * POST /<PHONE_NUMBER_ID>/smb_app_data — coexistence contacts / history sync (each once).
     *
     * @param  'smb_app_state_sync'|'history'  $syncType
     */
    public function requestSmbAppData(string $phoneNumberId, string $syncType, string $token): string
    {
        $body = $this->send('POST', "{$phoneNumberId}/smb_app_data", $token, [
            'messaging_product' => 'whatsapp',
            'sync_type' => $syncType,
        ]);

        return (string) ($body['request_id'] ?? '');
    }

    // ── Messaging (Cloud API) ──────────────────────────────────────────────────────────────

    /**
     * POST /<PHONE_NUMBER_ID>/messages — any message type. $message is the type-specific part
     * (to|recipient, type, <type>, context); messaging_product / recipient_type are added here.
     *
     * @param  array<string, mixed>  $message
     * @return array{wamid: string, wa_id: ?string, user_id: ?string, message_status: ?string}
     */
    public function sendMessage(string $phoneNumberId, array $message, string $token): array
    {
        $body = $this->send('POST', "{$phoneNumberId}/messages", $token, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
        ] + $message);

        $wamid = $body['messages'][0]['id'] ?? null;
        if (! is_string($wamid) || $wamid === '') {
            throw new MetaApiException('Cloud API accepted the request but returned no message ID.', 200);
        }

        return [
            'wamid' => $wamid,
            'wa_id' => $body['contacts'][0]['wa_id'] ?? null,
            'user_id' => $body['contacts'][0]['user_id'] ?? null,
            'message_status' => $body['messages'][0]['message_status'] ?? null,
        ];
    }

    /**
     * POST /<PHONE_NUMBER_ID>/marketing_messages — Marketing Messages API (marketing templates only).
     * Same body as /messages. product_policy CLOUD_API_FALLBACK lets Meta deliver through the Cloud
     * API when onboarding is not complete, so the message always goes out.
     *
     * @param  array<string, mixed>  $message
     * @return array{wamid: string, wa_id: ?string, user_id: ?string, message_status: ?string}
     */
    public function sendMarketingMessage(string $phoneNumberId, array $message, string $token, bool $shareActivity = true): array
    {
        $body = $this->send('POST', "{$phoneNumberId}/marketing_messages", $token, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
        ] + $message + [
            'product_policy' => 'CLOUD_API_FALLBACK',
            'message_activity_sharing' => $shareActivity,
        ]);

        $wamid = $body['messages'][0]['id'] ?? null;
        if (! is_string($wamid) || $wamid === '') {
            throw new MetaApiException('The Marketing Messages API accepted the request but returned no message ID.', 200);
        }

        return [
            'wamid' => $wamid,
            'wa_id' => $body['contacts'][0]['wa_id'] ?? null,
            'user_id' => $body['contacts'][0]['user_id'] ?? null,
            'message_status' => $body['messages'][0]['message_status'] ?? null,
        ];
    }

    /**
     * DELETE /<PHONE_NUMBER_ID>/contact_book?messaging_product=whatsapp&bsuid= : Meta stops attaching the
     * customer's phone to their BSUID in this portfolio's contact book (contact erasure). Paths and
     * field names: config/meta_identity.php.
     */
    public function deleteContactBookEntry(string $phoneNumberId, string $bsuid, string $token): bool
    {
        $body = $this->send('DELETE', MetaShape::path('contact_book.path', $phoneNumberId), $token,
            query: (array) MetaShape::config('contact_book.query') + [(string) MetaShape::config('contact_book.bsuid_param') => $bsuid]);

        return (bool) (MetaShape::first($body, 'contact_book.ok_keys') ?? false);
    }

    /**
     * GET /<PHONE_NUMBER_ID>/username: the business's @username on this number and its state
     * (approved | reserved; Meta's "deleted" means none). Shapes: config/meta_identity.php.
     *
     * @return array{username: ?string, status: ?string}
     */
    public function getBusinessUsername(string $phoneNumberId, string $token): array
    {
        $body = $this->send('GET', MetaShape::path('username.path', $phoneNumberId), $token);
        $row = isset($body['data'][0]) && is_array($body['data'][0]) ? $body['data'][0] : $body;
        $status = MetaShape::string($row, 'username.status_keys');

        return ['username' => MetaShape::string($row, 'username.username_keys'), 'status' => $status !== null ? strtolower($status) : null];
    }

    /**
     * GET /<PHONE_NUMBER_ID>/username_suggestions: names Meta reserved for this business
     * (Kapso's example: {"data":[{"username_suggestions":[...]}]}).
     *
     * @return list<string>
     */
    public function getBusinessUsernameSuggestions(string $phoneNumberId, string $token): array
    {
        $body = $this->send('GET', MetaShape::path('username.suggestions_path', $phoneNumberId), $token);
        $rows = MetaShape::first($body, 'username.suggestion_list_keys');
        $rows = is_array($rows) ? $rows : [];
        // A list of objects that each hold a list (data: [{username_suggestions: [...]}]) is flattened.
        $flat = [];
        foreach ($rows as $r) {
            if (is_array($r) && isset($r['username_suggestions']) && is_array($r['username_suggestions'])) {
                array_push($flat, ...$r['username_suggestions']);
            } else {
                $flat[] = $r;
            }
        }

        return array_values(array_unique(array_filter(array_map(fn ($r) => is_array($r) ? (string) ($r['username'] ?? '') : (is_string($r) ? $r : ''), $flat), fn ($u) => $u !== '')));
    }

    /**
     * POST /<PHONE_NUMBER_ID>/username {username, transfer_action: none | force_transfer}: claims or
     * requests a username; force_transfer moves it from another number of the same portfolio.
     *
     * @return ?string the new status: approved | reserved
     */
    public function setBusinessUsername(string $phoneNumberId, string $username, bool $forceTransfer, string $token): ?string
    {
        $body = $this->send('POST', MetaShape::path('username.path', $phoneNumberId), $token,
            ['username' => $username, (string) MetaShape::config('username.transfer_field') => $forceTransfer ? 'force_transfer' : 'none']);
        $status = MetaShape::string($body, 'username.status_keys');

        return $status !== null ? strtolower($status) : null;
    }

    /** DELETE /<PHONE_NUMBER_ID>/username: releases the number's username (response shape unconfirmed). */
    public function deleteBusinessUsername(string $phoneNumberId, string $token): bool
    {
        return (bool) (MetaShape::first($this->send('DELETE', MetaShape::path('username.path', $phoneNumberId), $token), 'username.delete_ok_keys') ?? true);
    }

    /** POST /<PHONE_NUMBER_ID>/messages {status: read} — blue ticks for an inbound message. */
    public function markRead(string $phoneNumberId, string $wamid, string $token): bool
    {
        return (bool) ($this->send('POST', "{$phoneNumberId}/messages", $token, [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $wamid,
        ])['success'] ?? false);
    }

    /**
     * POST /<PHONE_NUMBER_ID>/media (multipart) — returns the media ID used in send requests.
     */
    public function uploadMedia(string $phoneNumberId, string $contents, string $filename, string $mime, string $token): string
    {
        $this->assertConfigured();

        try {
            $response = Http::baseUrl($this->baseUrl)
                ->acceptJson()
                ->timeout(max($this->timeout, 60))
                ->withToken($token)
                ->withQueryParameters(['appsecret_proof' => hash_hmac('sha256', $token, $this->appSecret)])
                ->attach('file', $contents, $filename, ['Content-Type' => $mime])
                ->post("{$this->version}/{$phoneNumberId}/media", ['messaging_product' => 'whatsapp', 'type' => $mime]);
        } catch (ConnectionException|RequestException $e) {
            throw self::transportError('Could not reach Meta: ', $e);
        }

        $body = $response->json();
        if ($response->failed() || ! isset($body['id'])) {
            throw MetaApiException::fromResponse($response->status(), is_array($body) ? $body : null);
        }

        return (string) $body['id'];
    }

    // ── WhatsApp Flows (forms) ─────────────────────────────────────────────────────────────

    /**
     * POST /<WABA_ID>/flows with its Flow JSON: a new draft flow.
     *
     * @param  list<string>  $categories  e.g. APPOINTMENT_BOOKING, LEAD_GENERATION, OTHER
     * @return array{id: string, validation_errors: list<array<string, mixed>>}
     */
    public function createFlow(string $wabaId, string $name, array $categories, string $flowJson, string $token): array
    {
        $body = $this->send('POST', "{$wabaId}/flows", $token, ['name' => $name, 'categories' => $categories, 'flow_json' => $flowJson]);
        if (! isset($body['id'])) {
            throw new MetaApiException('Meta did not return the new form’s id.', 200);
        }

        return ['id' => (string) $body['id'], 'validation_errors' => array_values((array) ($body['validation_errors'] ?? []))];
    }

    /**
     * POST /<FLOW_ID>/assets (multipart flow.json): replaces a draft flow's Flow JSON.
     *
     * @return list<array<string, mixed>> Meta's validation errors (empty when the JSON is valid)
     */
    public function updateFlowJson(string $flowId, string $flowJson, string $token): array
    {
        $this->assertConfigured();
        try {
            $response = Http::baseUrl($this->baseUrl)->acceptJson()->timeout(max($this->timeout, 30))->withToken($token)
                ->withQueryParameters(['appsecret_proof' => hash_hmac('sha256', $token, $this->appSecret)])
                ->attach('file', $flowJson, 'flow.json', ['Content-Type' => 'application/json'])
                ->post("{$this->version}/{$flowId}/assets", ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON']);
        } catch (ConnectionException|RequestException $e) {
            throw self::transportError('Could not reach Meta: ', $e);
        }
        $body = $response->json();
        if ($response->failed() || isset($body['error'])) {
            throw MetaApiException::fromResponse($response->status(), is_array($body) ? $body : null);
        }

        return array_values((array) ($body['validation_errors'] ?? []));
    }

    /** POST /<FLOW_ID>/publish — a published flow can no longer change. */
    public function publishFlow(string $flowId, string $token): bool
    {
        return (bool) ($this->send('POST', "{$flowId}/publish", $token)['success'] ?? false);
    }

    /** POST /<FLOW_ID>/deprecate — a published flow is retired (it can no longer be sent). */
    public function deprecateFlow(string $flowId, string $token): bool
    {
        return (bool) ($this->send('POST', "{$flowId}/deprecate", $token)['success'] ?? false);
    }

    /**
     * GET /<FLOW_ID>?fields=id,name,status,validation_errors
     *
     * @return array{status: string, validation_errors: list<array<string, mixed>>}
     */
    public function getFlow(string $flowId, string $token): array
    {
        $body = $this->send('GET', $flowId, $token, ['fields' => 'id,name,status,validation_errors']);

        return ['status' => strtoupper((string) ($body['status'] ?? 'DRAFT')), 'validation_errors' => array_values((array) ($body['validation_errors'] ?? []))];
    }

    /**
     * GET /<MEDIA_ID> — short-lived download URL plus metadata for an inbound media object.
     *
     * @return array{url: string, mime_type: ?string, sha256: ?string, file_size: ?int}
     */
    public function getMedia(string $mediaId, string $token, ?string $phoneNumberId = null): array
    {
        $body = $this->send('GET', $mediaId, $token, array_filter(['phone_number_id' => $phoneNumberId]));

        if (! isset($body['url'])) {
            throw new MetaApiException('Meta returned no download URL for this media.', 200);
        }

        return [
            'url' => (string) $body['url'],
            'mime_type' => $body['mime_type'] ?? null,
            'sha256' => $body['sha256'] ?? null,
            'file_size' => isset($body['file_size']) ? (int) $body['file_size'] : null,
        ];
    }

    /** Downloads bytes from a media URL returned by getMedia (requires the business token). */
    public function downloadMedia(string $url, string $token): string
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new MetaApiException('Refusing to download media over a non-HTTPS URL.', 400);
        }

        try {
            $response = Http::timeout(120)->withToken($token)->withUserAgent('10X-Engage/1.0')->get($url);
        } catch (ConnectionException|RequestException $e) {
            throw self::transportError('Could not download media: ', $e);
        }

        if ($response->failed()) {
            throw MetaApiException::fromResponse($response->status(), $response->json());
        }

        return $response->body();
    }

    // ── Message templates ──────────────────────────────────────────────────────────────────

    public const TEMPLATE_FIELDS = ['id', 'name', 'language', 'status', 'category', 'components', 'quality_score', 'rejected_reason', 'parameter_format'];

    /**
     * GET /<WABA_ID>/message_templates — every template of the WABA (all pages).
     *
     * @return list<array<string, mixed>>
     */
    public function listTemplates(string $wabaId, string $token): array
    {
        $templates = [];
        $query = ['fields' => implode(',', self::TEMPLATE_FIELDS), 'limit' => 100];
        $minimal = false;

        // Bounded: 100 pages × 100 = far above Meta's per-WABA template limit.
        for ($page = 0; $page < 100; $page++) {
            try {
                $body = $this->send('GET', "{$wabaId}/message_templates", $token, $query);
            } catch (MetaApiException $e) {
                if (! $e->isUnknownField() || $minimal) {
                    throw $e;
                }
                // An older Graph version without quality_score / parameter_format: ask for less.
                $minimal = true;
                $query['fields'] = 'id,name,language,status,category,components';

                continue;
            }

            foreach ((array) ($body['data'] ?? []) as $row) {
                if (is_array($row) && isset($row['name'])) {
                    $templates[] = $row;
                }
            }

            $after = $body['paging']['cursors']['after'] ?? null;
            if (! isset($body['paging']['next']) || ! is_string($after) || $after === '') {
                break;
            }
            $query['after'] = $after;
        }

        return $templates;
    }

    /**
     * Resumable Upload API: uploads the sample file for a template's media header and returns the
     * file handle Meta expects in `example.header_handle`.
     *   1. POST /<APP_ID>/uploads?file_name&file_length&file_type  → upload session id
     *   2. POST /<SESSION_ID> (Authorization: OAuth <token>, file_offset: 0, raw bytes) → handle
     */
    public function uploadTemplateSample(string $contents, string $filename, string $mime, string $token): string
    {
        try {
            return $this->resumableUpload($contents, $filename, $mime, $token);
        } catch (MetaApiException $e) {
            if ($e->isTransient()) {
                throw $e;
            }
            // Upload sessions belong to the app, not to the client's account: when Meta refuses
            // the client's token here, the app's own token is the documented alternative.
            Log::warning('Template sample upload failed with the business token; retrying with the app token.', $e->context());

            return $this->resumableUpload($contents, $filename, $mime, "{$this->appId}|{$this->appSecret}");
        }
    }

    private function resumableUpload(string $contents, string $filename, string $mime, string $token): string
    {
        $session = $this->send('POST', "{$this->appId}/uploads", $token, [], [
            'file_name' => $filename,
            'file_length' => strlen($contents),
            'file_type' => $mime,
        ]);
        $sessionId = $session['id'] ?? null;
        if (! is_string($sessionId) || $sessionId === '') {
            throw new MetaApiException('Meta did not start the file upload for the template header.', 400);
        }

        // The session id carries its own signature ("upload:<id>?sig=<signature>"). It must reach
        // Meta exactly as issued, so nothing may replace its query string — extra parameters are
        // appended to it instead of being passed as request options.
        $url = "{$this->version}/{$sessionId}".(str_contains($sessionId, '?') ? '&' : '?')
            .'appsecret_proof='.hash_hmac('sha256', $token, $this->appSecret);

        try {
            $response = Http::baseUrl($this->baseUrl)
                ->acceptJson()
                ->timeout(max($this->timeout, 120))
                ->withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])
                ->withBody($contents, 'application/octet-stream')
                ->post($url);
        } catch (ConnectionException|RequestException $e) {
            throw self::transportError('Could not reach Meta: ', $e);
        }

        $body = $response->json();
        if ($response->failed() || ! is_array($body) || empty($body['h'])) {
            // This endpoint reports problems as {"debug_info": {"type", "message"}}, not {"error": …}.
            $debug = is_array($body) && is_array($body['debug_info'] ?? null) ? $body['debug_info'] : null;
            Log::warning('Template sample upload was rejected by Meta.', ['http_status' => $response->status(), 'body' => mb_substr($response->body(), 0, 500)]);

            throw $debug !== null
                ? new MetaApiException(trim(($debug['type'] ?? 'Upload error').': '.($debug['message'] ?? 'the file was rejected'), ': '), $response->status())
                : MetaApiException::fromResponse($response->status(), is_array($body) ? $body : null);
        }

        return (string) $body['h'];
    }

    /**
     * POST /<WABA_ID>/message_templates — create and submit a template for review.
     *
     * @param  array<string, mixed>  $template  name, language, category, components
     * @return array{id: string, status: ?string, category: ?string}
     */
    public function createTemplate(string $wabaId, array $template, string $token): array
    {
        $body = $this->send('POST', "{$wabaId}/message_templates", $token, $template);

        if (! isset($body['id'])) {
            throw new MetaApiException('Meta accepted the template but returned no template ID.', 200);
        }

        return [
            'id' => (string) $body['id'],
            'status' => isset($body['status']) ? (string) $body['status'] : null,
            'category' => isset($body['category']) ? (string) $body['category'] : null,
        ];
    }

    /**
     * POST /<TEMPLATE_ID> — edit a template (components and/or category); it goes back to review.
     *
     * @param  array<string, mixed>  $changes
     */
    public function updateTemplate(string $templateId, array $changes, string $token): bool
    {
        return (bool) ($this->send('POST', $templateId, $token, $changes)['success'] ?? false);
    }

    /** DELETE /<WABA_ID>/message_templates?name=…[&hsm_id=…] — hsm_id limits it to one language. */
    public function deleteTemplate(string $wabaId, string $name, ?string $templateId, string $token): bool
    {
        $query = array_filter(['name' => $name, 'hsm_id' => $templateId]);

        return (bool) ($this->send('DELETE', "{$wabaId}/message_templates", $token, [], $query)['success'] ?? false);
    }

    // ── Reads ──────────────────────────────────────────────────────────────────────────────

    public const WABA_FIELDS = ['id', 'name', 'currency', 'timezone_id', 'message_template_namespace', 'account_review_status', 'owner_business_info', 'health_status'];

    public const PHONE_FIELDS = [
        'id', 'display_phone_number', 'verified_name', 'name_status', 'quality_rating', 'code_verification_status',
        'is_official_business_account', 'platform_type', 'throughput', 'messaging_limit_tier', 'is_on_biz_app',
        // Meta's daily messaging limit, per business portfolio (replaces the deprecated messaging_limit_tier).
        'whatsapp_business_manager_messaging_limit',
    ];

    /** The same without fields a Graph version may not know yet (tried before falling back to the minimum). */
    private const PHONE_FIELDS_COMPAT = [
        'id', 'display_phone_number', 'verified_name', 'name_status', 'quality_rating', 'code_verification_status',
        'is_official_business_account', 'platform_type', 'throughput', 'messaging_limit_tier', 'is_on_biz_app',
    ];

    /**
     * The WhatsApp accounts a system-user token can reach when debug_token lists none (Meta leaves
     * granular_scopes' target_ids out for tokens that cover every asset assigned to the system user):
     * the businesses it belongs to, then each business's owned and client WhatsApp accounts.
     * Best effort: an edge Meta refuses is skipped.
     *
     * @return list<string>
     */
    public function discoverWabaIds(string $token): array
    {
        $ids = [];
        try {
            $businesses = (array) ($this->send('GET', 'me/businesses', $token, ['fields' => 'id', 'limit' => 50])['data'] ?? []);
        } catch (MetaApiException) {
            return [];
        }
        foreach ($businesses as $business) {
            $businessId = (string) ($business['id'] ?? '');
            if ($businessId === '') {
                continue;
            }
            foreach (['owned_whatsapp_business_accounts', 'client_whatsapp_business_accounts'] as $edge) {
                try {
                    foreach ((array) ($this->send('GET', "{$businessId}/{$edge}", $token, ['fields' => 'id', 'limit' => 100])['data'] ?? []) as $waba) {
                        if (isset($waba['id'])) {
                            $ids[] = (string) $waba['id'];
                        }
                    }
                } catch (MetaApiException) {
                    // Not allowed for this token: the other edge may still answer.
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<string, mixed> GET /<WABA_ID> */
    public function getWaba(string $wabaId, string $token): array
    {
        return $this->getWithFieldFallback($wabaId, self::WABA_FIELDS, ['id', 'name', 'currency', 'timezone_id', 'message_template_namespace'], $token);
    }

    /**
     * GET /<WABA_ID>?fields=marketing_messages_onboarding_status,owner_business_info{…} — the WABA's
     * Marketing Messages state (ELIGIBLE / ONBOARDED / …) and its business's Terms of Service status
     * (NOT_STARTED / REQUEST_SENT / TERM_OF_SERVICE_SIGNED). Older API versions only know the
     * deprecated marketing_messages_lite_api_status, used as a fallback.
     *
     * @return array<string, mixed>
     */
    public function getMarketingMessagesStatus(string $wabaId, string $token): array
    {
        $attempts = [
            'id,marketing_messages_onboarding_status,owner_business_info{id,name,marketing_messages_onboarding_status}',
            'id,marketing_messages_onboarding_status',
            'id,marketing_messages_lite_api_status',
        ];
        foreach ($attempts as $i => $fields) {
            try {
                return $this->send('GET', $wabaId, $token, ['fields' => $fields]);
            } catch (MetaApiException $e) {
                if (! $e->isUnknownField() || $i === count($attempts) - 1) {
                    throw $e;
                }
            }
        }

        return [];
    }

    /**
     * POST /<END_BUSINESS_ID>/onboard_partners_to_mm_lite — Meta's Intent API: emails the business's
     * portfolio admins asking them to accept the Marketing Messages Terms of Service (a Tech Provider
     * cannot accept for them). Returns Meta's request ID.
     */
    public function requestMarketingMessagesOnboarding(string $businessId, string $token): ?string
    {
        $body = $this->send('POST', "{$businessId}/onboard_partners_to_mm_lite", $token);

        return isset($body['request_id']) ? (string) $body['request_id'] : null;
    }

    /** @return array<string, mixed> GET /<PHONE_NUMBER_ID> */
    public function getPhoneNumber(string $phoneNumberId, string $token): array
    {
        try {
            return $this->send('GET', $phoneNumberId, $token, ['fields' => implode(',', self::PHONE_FIELDS)]);
        } catch (MetaApiException $e) {
            if (! $e->isUnknownField()) {
                throw $e;
            }
        }

        return $this->getWithFieldFallback($phoneNumberId, self::PHONE_FIELDS_COMPAT, ['id', 'display_phone_number', 'verified_name', 'quality_rating', 'code_verification_status'], $token);
    }

    /**
     * GET /<PHONE_NUMBER_ID>/whatsapp_business_profile — the profile customers see: photo, about,
     * description, address, email, websites and category.
     *
     * @return array<string, mixed>
     */
    public function getBusinessProfile(string $phoneNumberId, string $token): array
    {
        $body = $this->send('GET', "{$phoneNumberId}/whatsapp_business_profile", $token,
            ['fields' => 'about,address,description,email,profile_picture_url,websites,vertical']);
        $first = $body['data'][0] ?? null;

        return is_array($first) ? $first : [];
    }

    /**
     * POST /<PHONE_NUMBER_ID>/conversational_automation: the welcome message on or off and the ice
     * breakers (Meta: up to 4, 80 characters each, no emoji).
     *
     * @param  list<string>  $prompts
     */
    public function setConversationalAutomation(string $phoneNumberId, bool $welcome, array $prompts, string $token): bool
    {
        return (bool) ($this->send('POST', "{$phoneNumberId}/conversational_automation", $token,
            ['enable_welcome_message' => $welcome, 'prompts' => $prompts])['success'] ?? false);
    }

    /**
     * GET /<PHONE_NUMBER_ID>?fields=conversational_automation
     *
     * @return array{enable_welcome_message: ?bool, prompts: list<string>}
     */
    public function getConversationalAutomation(string $phoneNumberId, string $token): array
    {
        $c = (array) ($this->send('GET', $phoneNumberId, $token, ['fields' => 'conversational_automation'])['conversational_automation'] ?? []);

        return [
            'enable_welcome_message' => isset($c['enable_welcome_message']) ? (bool) $c['enable_welcome_message'] : null,
            'prompts' => array_values(array_map('strval', (array) ($c['prompts'] ?? []))),
        ];
    }

    /** GET /<WABA_ID>?fields=business_verification_status — VERIFIED, UNVERIFIED, PENDING or REJECTED (null when Meta does not say). */
    public function getBusinessVerification(string $wabaId, string $token): ?string
    {
        try {
            $body = $this->send('GET', $wabaId, $token, ['fields' => 'id,business_verification_status']);
        } catch (MetaApiException $e) {
            if ($e->isUnknownField()) {
                return null;
            }
            throw $e;
        }

        return isset($body['business_verification_status']) ? strtoupper((string) $body['business_verification_status']) : null;
    }

    /**
     * GET /<PHONE_NUMBER_ID>?fields=…official_business_account — what the own-number health card
     * shows (Super Admin): name, name status, quality, verification and the blue-tick status.
     *
     * @return array<string, mixed>
     */
    public function getNumberHealth(string $phoneNumberId, string $token): array
    {
        return $this->getWithFieldFallback($phoneNumberId,
            ['id', 'display_phone_number', 'verified_name', 'name_status', 'quality_rating', 'code_verification_status', 'platform_type', 'official_business_account'],
            ['id', 'display_phone_number', 'verified_name', 'name_status', 'quality_rating', 'code_verification_status', 'platform_type', 'is_official_business_account'],
            $token);
    }

    /** @return list<array<string, mixed>> GET /<WABA_ID>/phone_numbers */
    public function listPhoneNumbers(string $wabaId, string $token): array
    {
        try {
            $body = $this->send('GET', "{$wabaId}/phone_numbers", $token, ['fields' => implode(',', self::PHONE_FIELDS)]);
        } catch (MetaApiException $e) {
            if (! $e->isUnknownField()) {
                throw $e;
            }
            try {
                $body = $this->send('GET', "{$wabaId}/phone_numbers", $token, ['fields' => implode(',', self::PHONE_FIELDS_COMPAT)]);
            } catch (MetaApiException $e) {
                if (! $e->isUnknownField()) {
                    throw $e;
                }
                $body = $this->send('GET', "{$wabaId}/phone_numbers", $token);
            }
        }

        return array_values(array_filter((array) ($body['data'] ?? []), 'is_array'));
    }

    // ── Transport ──────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $minimal
     * @return array<string, mixed>
     */
    private function getWithFieldFallback(string $node, array $fields, array $minimal, string $token): array
    {
        try {
            return $this->send('GET', $node, $token, ['fields' => implode(',', $fields)]);
        } catch (MetaApiException $e) {
            if (! $e->isUnknownField()) {
                throw $e;
            }
            Log::warning('Graph field set rejected; retrying with minimal fields.', ['node' => $node] + $e->context());

            return $this->send('GET', $node, $token, ['fields' => implode(',', $minimal)]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $query  extra query-string parameters (DELETE filters)
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, ?string $token, array $data = [], array $query = [], bool $emptyObject = false): array
    {
        $request = $this->request($token);
        if ($emptyObject && $data === []) {
            $request = $request->withBody('{}', 'application/json');
        }
        if ($query !== []) {
            $request = $request->withQueryParameters($query);
        }
        $url = "{$this->version}/{$path}";

        try {
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'POST' => $request->post($url, $data),
                'DELETE' => $request->delete($url, $data),
                default => throw new RuntimeException("Unsupported method {$method}"),
            };
        } catch (ConnectionException|RequestException $e) {
            throw self::transportError('Could not reach Meta: ', $e);
        }

        $body = $response->json();
        // Our call budget at Meta (X-App-Usage / X-Business-Use-Case-Usage), read on every call.
        MetaUsage::record($response);
        $object = explode('/', ltrim($path, '/'))[0];

        if ($response->failed() || isset($body['error'])) {
            $exception = MetaApiException::fromResponse($response->status(), is_array($body) ? $body : null);
            Log::warning('Graph API error', ['method' => $method, 'path' => $this->redactPath($path)] + $exception->context());
            MetaUsage::limited(ctype_digit($object) ? $object : null, $exception);

            // An authorisation error on a call made with a customer's token may mean they removed our
            // access at Meta. Announce it here, for every call, so no caller has to remember to check.
            if ($token !== null && ctype_digit($object) && AccessRevocation::looksRevoked($exception)) {
                event(new MetaAccessRejected($object, $exception->metaCode, $exception->metaSubcode));
            }

            throw $exception;
        }

        return is_array($body) ? $body : [];
    }

    private function request(?string $token): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->connectTimeout(5)
            ->withUserAgent('10X-Engage/1.0');

        if ($token !== null) {
            $this->assertConfigured();
            $request = $request->withToken($token)->withQueryParameters([
                'appsecret_proof' => hash_hmac('sha256', $token, $this->appSecret),
            ]);
        }

        return $request;
    }

    /**
     * A failure below Meta's API (DNS, TLS, a proxy refusing the connection) becomes a MetaApiException
     * like any other (503, transient), so callers retry it instead of meeting an unexpected exception.
     * Meta's own error replies never get here: they arrive as a response and are read normally.
     */
    private static function transportError(string $prefix, ConnectionException|RequestException $e): MetaApiException
    {
        return new MetaApiException($prefix.$e->getMessage(), 503);
    }

    private function redactPath(string $path): string
    {
        return preg_replace('/\d{6,}/', '{id}', $path) ?? $path;
    }

    private function assertConfigured(): void
    {
        if ($this->appId === '' || $this->appSecret === '') {
            throw new RuntimeException('META_APP_ID / META_APP_SECRET are not configured.');
        }
    }
}
