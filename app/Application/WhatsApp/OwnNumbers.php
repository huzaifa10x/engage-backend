<?php

declare(strict_types=1);

namespace App\Application\WhatsApp;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Enums\OnboardingType;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Enums\WabaStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Infrastructure\Meta\GraphClient;
use App\Infrastructure\Meta\MetaApiException;
use App\Infrastructure\Secrets\SecretStore;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect own number (Super Admin, 10X Digital staff only). Numbers in the engageX app's own
 * business portfolio are refused by Meta's signup popup (error 3441128), so they are connected
 * with a permanent system-user token from that portfolio:
 *
 *   1. add the token (checked with debug_token: both WhatsApp permissions, never expires, our app);
 *   2. pick a number the token can reach, and the workspace it goes to;
 *   3. register it with a 6-digit PIN (kept encrypted), unless it is already on the Cloud API;
 *   4. subscribe our app to the account's webhooks and confirm it is listed; send a test text,
 *      and the number counts as connected once Meta reports it delivered.
 *
 * Every action is written to the audit log. Tokens never leave SecretStore except through
 * WhatsappCredentials, and are never logged, returned or exported.
 */
final class OwnNumbers
{
    /** After Meta's "too many register attempts", the Register button stays locked this long. */
    public const REGISTER_LOCK_MINUTES = 60;

    /** Blue tick: Meta lets a number ask for it 30 days after registration. */
    public const BLUE_TICK_DAYS = 30;

    private const SCOPES = ['whatsapp_business_management', 'whatsapp_business_messaging'];

    public function __construct(
        private readonly GraphClient $graph,
        private readonly SecretStore $secrets,
        private readonly WhatsappCredentials $credentials,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly PhoneNumberSync $sync,
    ) {}

    // ── 1. The portfolio token ────────────────────────────────────────────────────────────

    /** @param list<string> $wabaIds WhatsApp account IDs typed in, for tokens whose debug_token lists none */
    public function addToken(string $label, string $token, PlatformAdmin $admin, array $wabaIds = []): PlatformMetaToken
    {
        $token = trim($token);
        $info = $this->checkToken($token, $wabaIds);

        return $this->context->bypass(function () use ($label, $token, $info, $admin) {
            $row = PlatformMetaToken::query()->create([
                'label' => $label,
                'secret_id' => $this->secrets->put('meta.portfolio_token', $token),
                'masked' => PlatformMetaToken::mask($token),
                'meta_app_id' => $info['app_id'],
                'system_user_id' => $info['user_id'],
                'scopes' => $info['scopes'],
                'waba_ids' => $info['waba_ids'],
                'status' => 'ok',
                'last_checked_at' => now(),
                'created_by' => $admin->getKey(),
            ]);
            $this->audit->record('own_number.token_added', $row, meta: ['label' => $label, 'token' => $row->masked, 'whatsapp_accounts' => $info['waba_ids'], 'admin' => $admin->name, 'at' => now()->toIso8601String()]);

            return $row;
        });
    }

    /**
     * Replacing a token: every number that uses the old one is checked with the new one first, and
     * the switch happens only when all of them still answer.
     */
    /** @param list<string> $wabaIds WhatsApp account IDs typed in, for tokens whose debug_token lists none */
    public function replaceToken(PlatformMetaToken $row, string $token, PlatformAdmin $admin, array $wabaIds = []): PlatformMetaToken
    {
        $token = trim($token);
        $wabas = $this->context->bypass(fn () => WabaAccount::query()->where('platform_token_id', $row->id)
            ->where('status', WabaStatus::Connected)->with('phoneNumbers')->get());
        // The accounts the old token served are checked with the new one too (and kept on it).
        $info = $this->checkToken($token, [...$wabaIds, ...array_map('strval', (array) $row->waba_ids), ...$wabas->pluck('waba_id')->map(fn ($id) => (string) $id)->all()]);
        foreach ($wabas as $waba) {
            if (! in_array($waba->waba_id, $info['waba_ids'], true)) {
                throw new OwnNumberError("The new token can't reach WhatsApp account {$waba->waba_id}, which a connected number uses. Assign the WhatsApp account to the system user first.");
            }
            foreach ($waba->phoneNumbers->where('status', '!=', PhoneNumberStatus::Disconnected) as $number) {
                try {
                    $this->graph->getPhoneNumber($number->phone_number_id, $token);
                } catch (MetaApiException $e) {
                    $error = OwnNumberError::fromMeta($e);
                    throw new OwnNumberError("The new token can't read {$number->display_phone_number}: ".$error->getMessage(), $error->details);
                }
            }
        }

        return $this->context->bypass(function () use ($row, $token, $info, $admin) {
            $old = $row->masked;
            $this->secrets->replace($row->secret_id, $token);
            $row->forceFill([
                'masked' => PlatformMetaToken::mask($token), 'meta_app_id' => $info['app_id'], 'system_user_id' => $info['user_id'],
                'scopes' => $info['scopes'], 'waba_ids' => $info['waba_ids'], 'status' => 'ok', 'last_error' => null, 'last_checked_at' => now(),
            ])->save();
            $this->audit->record('own_number.token_replaced', $row, before: ['token' => $old], after: ['token' => $row->masked], meta: ['label' => $row->label, 'admin' => $admin->name, 'at' => now()->toIso8601String()]);

            return $row;
        });
    }

    /**
     * GET /debug_token: rejected unless it has both WhatsApp permissions, never expires and was
     * made for the engageX app. Returns the WhatsApp accounts it can reach: the ones debug_token
     * names; when it names none (a token covering everything assigned to the system user), the ones
     * found through the token's businesses, plus any $wabaIds typed in, each read with the token.
     *
     * @param  list<string>  $wabaIds
     * @return array{app_id: string, user_id: ?string, scopes: list<string>, waba_ids: list<string>}
     */
    public function checkToken(string $token, array $wabaIds = []): array
    {
        if ($token === '') {
            throw new OwnNumberError('Paste the system user\'s token.');
        }
        try {
            $data = $this->graph->debugToken($token);
        } catch (MetaApiException $e) {
            throw OwnNumberError::fromMeta($e);
        }

        if (($data['is_valid'] ?? false) !== true) {
            throw new OwnNumberError('This token no longer works. Generate a new one for the system user.', isset($data['error']['message']) ? 'Meta: '.$data['error']['message'] : null);
        }
        $scopes = array_values(array_map('strval', (array) ($data['scopes'] ?? [])));
        $missing = array_values(array_diff(self::SCOPES, $scopes));
        if ($missing !== []) {
            throw new OwnNumberError('The token is missing the '.implode(' and ', $missing).' permission'.(count($missing) > 1 ? 's' : '').'. Generate it again with both WhatsApp permissions.');
        }
        if ((int) ($data['expires_at'] ?? -1) !== 0) {
            throw new OwnNumberError('This token expires. Generate a system-user token with the expiry set to "Never".');
        }
        $appId = (string) ($data['app_id'] ?? '');
        if ($appId !== $this->graph->appId()) {
            throw new OwnNumberError('This token was made for another app. Generate it for the engageX app.', "Token app {$appId}, engageX app {$this->graph->appId()}");
        }

        $named = [];
        $listsTargets = false;
        foreach ((array) ($data['granular_scopes'] ?? []) as $grant) {
            if (is_array($grant) && in_array($grant['scope'] ?? null, self::SCOPES, true) && array_key_exists('target_ids', $grant)) {
                $listsTargets = true;
                foreach ((array) $grant['target_ids'] as $id) {
                    $named[] = (string) $id;
                }
            }
        }

        $typed = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), $wabaIds), fn (string $id) => $id !== '')));
        foreach ($typed as $id) {
            if ($listsTargets && ! in_array($id, $named, true)) {
                throw new OwnNumberError("The token can't reach WhatsApp account {$id}. Assign it to the system user with Full control, then generate the token again.");
            }
            if (! $listsTargets) {
                try {
                    $this->graph->getWaba($id, $token);
                } catch (MetaApiException $e) {
                    $error = OwnNumberError::fromMeta($e);
                    throw new OwnNumberError("The token can't read WhatsApp account {$id}. Assign it to the system user with Full control. ".$error->getMessage(), $error->details);
                }
            }
        }

        // No target_ids at all: Meta leaves them out for a token that covers every asset assigned to
        // the system user. Find the accounts through its businesses instead.
        $found = $listsTargets ? $named : $this->graph->discoverWabaIds($token);
        $reach = array_values(array_unique([...$found, ...$typed]));
        if ($reach === []) {
            throw new OwnNumberError($listsTargets
                ? 'The token can\'t reach any WhatsApp account. Assign the WhatsApp account to the system user.'
                : 'Meta doesn\'t say which WhatsApp accounts this token covers. Enter the WhatsApp account ID (WhatsApp Manager › Account overview) with the token.');
        }

        return ['app_id' => $appId, 'user_id' => isset($data['user_id']) ? (string) $data['user_id'] : null, 'scopes' => $scopes, 'waba_ids' => $reach];
    }

    // ── 2. Pick the number ────────────────────────────────────────────────────────────────

    /**
     * The numbers the token can reach, per WhatsApp account, with the workspace each is already in
     * (greyed out). Each number is assigned to its own workspace (step 5).
     *
     * @return list<array{waba_id: string, name: ?string, blocked: ?string, numbers: list<array<string, mixed>>, error: ?string}>
     */
    public function available(PlatformMetaToken $row): array
    {
        $token = $this->credentials->ownToken($row);
        $accounts = [];
        foreach ((array) $row->waba_ids as $wabaId) {
            $popup = $this->popupAccount((string) $wabaId);
            $account = [
                'waba_id' => (string) $wabaId, 'name' => null, 'error' => null,
                'blocked' => $popup !== null ? 'Connected by '.($this->workspace($popup->tenant_id)['name'] ?? 'a workspace').' through the signup popup.' : null,
                'numbers' => [],
            ];
            try {
                $account['name'] = (string) ($this->graph->getWaba((string) $wabaId, $token)['name'] ?? '') ?: null;
                foreach ($this->graph->listPhoneNumbers((string) $wabaId, $token) as $node) {
                    $id = (string) ($node['id'] ?? '');
                    $known = $id !== '' ? $this->context->bypass(fn () => PhoneNumber::query()->where('phone_number_id', $id)->where('status', '!=', PhoneNumberStatus::Disconnected)->first()) : null;
                    $account['numbers'][] = [
                        'id' => $id,
                        'display_phone_number' => $node['display_phone_number'] ?? null,
                        'verified_name' => $node['verified_name'] ?? null,
                        'name_status' => $node['name_status'] ?? null,
                        'quality_rating' => $node['quality_rating'] ?? null,
                        'platform_type' => $node['platform_type'] ?? null,
                        'connected_to' => $known !== null ? $this->workspace($known->tenant_id) : null,
                        'number_id' => $known?->id,
                    ];
                }
            } catch (MetaApiException $e) {
                $account['error'] = OwnNumberError::fromMeta($e)->getMessage();
            }
            $accounts[] = $account;
        }

        return $accounts;
    }

    // ── 3 + 4. Connect: register, subscribe, verify ───────────────────────────────────────

    public function connect(PlatformMetaToken $row, string $wabaId, string $phoneNumberId, Tenant $tenant, string $pin, PlatformAdmin $admin): PhoneNumber
    {
        if (! in_array($wabaId, (array) $row->waba_ids, true)) {
            throw new OwnNumberError('The token can\'t reach this account. Assign the WhatsApp account to the system user.');
        }
        $this->assertPin($pin);

        // Blocked in engageX before Meta is called.
        $known = $this->context->bypass(fn () => PhoneNumber::query()->where('phone_number_id', $phoneNumberId)->first());
        if ($known !== null && $known->status !== PhoneNumberStatus::Disconnected) {
            throw new OwnNumberError('This number is already connected to '.($this->workspace($known->tenant_id)['name'] ?? 'a workspace').'.');
        }
        if ($known !== null && $known->tenant_id !== $tenant->id) {
            throw new OwnNumberError('This number was connected to '.($this->workspace($known->tenant_id)['name'] ?? 'another workspace').' before, and its chats are there. Connect it to that workspace again.');
        }
        if ($this->popupAccount($wabaId) !== null) {
            throw new OwnNumberError('This WhatsApp account is connected through the signup popup. Disconnect it in Channels first.');
        }
        // This workspace's row for the account (each workspace with one of its numbers has its own).
        $waba = $this->context->bypass(fn () => WabaAccount::query()->where('waba_id', $wabaId)->where('tenant_id', $tenant->id)->first());
        $this->assertNotLocked($known);

        $token = $this->credentials->ownToken($row);
        try {
            $wabaNode = $this->graph->getWaba($wabaId, $token);
            $node = $this->graph->getPhoneNumber($phoneNumberId, $token);
        } catch (MetaApiException $e) {
            throw OwnNumberError::fromMeta($e);
        }

        $number = $this->context->run($tenant, function () use ($row, $wabaId, $phoneNumberId, $tenant, $waba, $known, $wabaNode, $node) {
            $waba ??= new WabaAccount(['tenant_id' => $tenant->id, 'waba_id' => $wabaId]);
            $waba->forceFill([
                'connection_type' => 'own', 'platform_token_id' => $row->id, 'access_token_id' => null,
                'status' => WabaStatus::Connected, 'connected_at' => $waba->connected_at ?? now(), 'disconnected_at' => null, 'disconnect_reason' => null,
            ])->save();
            $this->sync->applyWaba($waba, $wabaNode);

            $number = $known ?? new PhoneNumber(['tenant_id' => $tenant->id, 'phone_number_id' => $phoneNumberId, 'onboarding_type' => OnboardingType::NewNumber]);
            $number->forceFill([
                'waba_account_id' => $waba->id, 'status' => PhoneNumberStatus::Pending, 'disconnect_reason' => null, 'disconnected_at' => null,
                'test_wamid' => null, 'test_sent_at' => null, 'test_delivered_at' => null,
            ])->save();
            $this->sync->applyPhoneNumber($number, $node);

            return $number;
        });

        $this->storePin($number, $pin);
        $alreadyRegistered = ($node['platform_type'] ?? null) === 'CLOUD_API';
        if ($alreadyRegistered) {
            // Already on the Cloud API with this PIN: recorded, not registered again.
            $this->context->run($tenant, fn () => $number->forceFill(['registered_at' => $number->registered_at ?? now()])->save());
        } else {
            $this->register($number, $token);
        }
        $this->subscribe($number, $token);

        $this->record($known !== null ? 'own_number.reconnected' : 'own_number.connected', $number, [
            'workspace' => $tenant->name, 'whatsapp_account' => $wabaId, 'registered' => $alreadyRegistered ? 'already registered' : 'registered now',
        ]);

        return $number->refresh();
    }

    /** "Register again with the PIN" on the health card; a new PIN replaces the stored one. */
    public function registerAgain(PhoneNumber $number, ?string $pin): PhoneNumber
    {
        $this->assertNotLocked($number);
        if ($pin !== null && $pin !== '') {
            $this->assertPin($pin);
            $this->storePin($number, $pin);
        }
        if ($number->pin_secret_id === null) {
            throw new OwnNumberError('Enter the number\'s 6-digit two-step verification PIN.');
        }
        $this->register($number, $this->tokenFor($number));
        $this->record('own_number.registered', $number);

        return $number->refresh();
    }

    /** "Subscribe again" on the health card. */
    public function subscribeAgain(PhoneNumber $number): PhoneNumber
    {
        $this->subscribe($number, $this->tokenFor($number));
        $this->record('own_number.subscribed', $number);

        return $number->refresh();
    }

    /**
     * A test text to the admin's own WhatsApp. The number counts as connected once Meta reports the
     * message delivered (testStatus); until then it shows "Waiting for webhook".
     */
    public function sendTest(PhoneNumber $number, string $to): PhoneNumber
    {
        $digits = (string) preg_replace('/\D+/', '', $to);
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            throw new OwnNumberError('Enter your WhatsApp number with the country code, for example +971 50 123 4567.');
        }
        $token = $this->tokenFor($number);
        $text = "engageX test: {$number->display_phone_number} is connected. You can ignore this message.";
        try {
            $sent = $this->graph->sendMessage($number->phone_number_id, ['to' => $digits, 'type' => 'text', 'text' => ['body' => $text]], $token);
        } catch (MetaApiException $e) {
            if ($e->metaCode !== 131047) {
                throw OwnNumberError::fromMeta($e);
            }
            // Outside the 24-hour window a business may only start a chat with a template: Meta's
            // sample hello_world, which every new WhatsApp account has.
            try {
                $sent = $this->graph->sendMessage($number->phone_number_id, ['to' => $digits, 'type' => 'template', 'template' => ['name' => 'hello_world', 'language' => ['code' => 'en_US']]], $token);
            } catch (MetaApiException $e2) {
                $error = OwnNumberError::fromMeta($e2);
                throw new OwnNumberError("Send any message from your WhatsApp to {$number->display_phone_number} first, then try again: Meta only lets a business start a chat with a template.", $error->details);
            }
        }

        $this->context->run($this->tenantOf($number), fn () => $number->forceFill(['test_wamid' => $sent['wamid'], 'test_sent_at' => now(), 'test_delivered_at' => null])->save());
        $this->record('own_number.test_sent', $number);

        return $number->refresh();
    }

    /**
     * A status webhook for a test message (called by StatusApplier before it looks for a chat
     * message). Delivered or read: the number is connected. Returns whether the wamid was a test.
     *
     * @param  array<string, mixed>  $status
     */
    public function testStatus(string $wamid, array $status): bool
    {
        $number = $this->context->bypass(fn () => PhoneNumber::query()->where('test_wamid', $wamid)->first());
        if ($number === null) {
            return false;
        }
        if (! in_array($status['status'] ?? null, ['delivered', 'read'], true) || $number->test_delivered_at !== null) {
            return true;
        }
        $this->context->run($this->tenantOf($number), function () use ($number) {
            $number->forceFill(['test_delivered_at' => now(), 'last_webhook_at' => now()]
                + ($number->status === PhoneNumberStatus::Pending ? ['status' => PhoneNumberStatus::Connected] : []))->save();
        });
        $sender = $this->context->bypass(fn () => AuditLog::query()->where('action', 'own_number.test_sent')->where('entity_id', $number->id)->latest('created_at')->first());
        $this->record('own_number.verified', $number, ['admin' => ((array) $sender?->getAttribute('meta'))['admin'] ?? 'System', 'by' => 'Meta delivered status']);

        return true;
    }

    public function confirmBilling(PhoneNumber $number, bool $confirmed, PlatformAdmin $admin): PhoneNumber
    {
        $this->context->run($this->tenantOf($number), fn () => $number->forceFill([
            'billing_confirmed_by' => $confirmed ? $admin->getKey() : null, 'billing_confirmed_at' => $confirmed ? now() : null,
        ])->save());
        $this->record($confirmed ? 'own_number.billing_confirmed' : 'own_number.billing_unconfirmed', $number);

        return $number->refresh();
    }

    /**
     * Disconnect: the admin types the number. The number stops reaching engageX; its chats stay.
     * The account's webhooks are unsubscribed once none of its numbers is connected any more.
     */
    public function disconnect(PhoneNumber $number, string $typed): void
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $number->display_phone_number);
        if ($digits === '' || (string) preg_replace('/\D+/', '', $typed) !== $digits) {
            throw new OwnNumberError('Type the full number to confirm, for example '.$number->display_phone_number.'.');
        }
        $tenant = $this->tenantOf($number);
        $waba = $this->context->bypass(fn () => WabaAccount::query()->findOrFail($number->waba_account_id));

        $this->context->run($tenant, fn () => $number->forceFill(['status' => PhoneNumberStatus::Disconnected, 'disconnect_reason' => 'manual', 'disconnected_at' => now()])->save());

        $rows = $this->context->bypass(fn () => WabaAccount::query()->where('waba_id', $waba->waba_id)->where('connection_type', 'own')->pluck('id')->all());
        $live = fn (array $ids) => $this->context->bypass(fn () => PhoneNumber::query()->whereIn('waba_account_id', $ids)->where('status', '!=', PhoneNumberStatus::Disconnected)->exists());
        $others = $live($rows);
        if (! $others) {
            try {
                $this->graph->unsubscribeApp($waba->waba_id, $this->credentials->tokenFor($waba));
            } catch (Throwable $e) {
                Log::warning('Unsubscribe while disconnecting an own number failed; continuing.', ['waba_id' => $waba->waba_id, 'error' => $e->getMessage()]);
            }
            $this->context->bypass(fn () => WabaAccount::query()->whereIn('id', $rows)->update(['is_subscribed_to_webhooks' => false]));
        }
        if (! $live([$waba->id])) {
            $this->context->run($tenant, fn () => $waba->forceFill(['status' => WabaStatus::Disconnected, 'disconnected_at' => now(), 'disconnect_reason' => 'manual', 'is_subscribed_to_webhooks' => $others])->save());
        }
        $this->record('own_number.disconnected', $number, ['webhooks' => $others ? 'kept (other numbers in the account are connected)' : 'unsubscribed']);
    }

    // ── The health card ───────────────────────────────────────────────────────────────────

    /**
     * The health card's rows: green when, otherwise the action.
     *
     * @return list<array{key: string, label: string, ok: bool, detail: string, action: ?string}>
     */
    public function health(PhoneNumber $number): array
    {
        $waba = $this->context->bypass(fn () => WabaAccount::query()->find($number->waba_account_id));
        $registered = $number->registered_at !== null && in_array($number->platform_type, [null, 'CLOUD_API'], true);
        $recentEvent = $number->last_webhook_at !== null && $number->last_webhook_at->gt(now()->subDay());
        $subscribed = (bool) $waba?->is_subscribed_to_webhooks;
        $quality = strtoupper((string) $number->quality_rating);
        $oba = strtoupper((string) $number->oba_status);
        $eligibleIn = $number->registered_at !== null ? max(0, (int) ceil(now()->diffInDays($number->registered_at->copy()->addDays(self::BLUE_TICK_DAYS), false))) : null;

        return [
            ['key' => 'registered', 'label' => 'Registered', 'ok' => $registered,
                'detail' => $registered ? 'Registered '.$number->registered_at->toFormattedDateString().'.' : 'Not registered on the Cloud API.', 'action' => $registered ? null : 'register'],
            ['key' => 'webhooks', 'label' => 'Webhooks', 'ok' => $subscribed && $recentEvent,
                'detail' => ! $subscribed ? 'engageX is not in the account\'s subscribed apps.'
                    : ($recentEvent ? 'Last event '.$number->last_webhook_at->diffForHumans().'.' : ($number->last_webhook_at ? 'No event for over 24 hours (last '.$number->last_webhook_at->diffForHumans().').' : 'No event received yet.')),
                'action' => $subscribed && $recentEvent ? null : 'subscribe'],
            ['key' => 'name', 'label' => 'Display name', 'ok' => strtoupper((string) $number->name_status) === 'APPROVED',
                'detail' => ($number->verified_name ?? 'No name').' · '.$this->humanize($number->name_status ?? 'unknown'), 'action' => strtoupper((string) $number->name_status) === 'APPROVED' ? null : 'manager'],
            ['key' => 'two_step', 'label' => 'Two-step verification', 'ok' => $number->pin_secret_id !== null && $number->registered_at !== null,
                'detail' => $number->pin_secret_id !== null ? 'PIN stored (encrypted).' : 'No PIN stored.', 'action' => $number->pin_secret_id !== null && $number->registered_at !== null ? null : 'manager'],
            ['key' => 'billing', 'label' => 'Billing', 'ok' => $number->billing_confirmed_at !== null,
                'detail' => $number->billing_confirmed_at !== null ? 'Confirmed '.$number->billing_confirmed_at->toFormattedDateString().'.' : 'Not confirmed. Add a card in WhatsApp Manager, then tick it here.', 'action' => $number->billing_confirmed_at !== null ? null : 'billing'],
            ['key' => 'quality', 'label' => 'Quality', 'ok' => $quality === 'GREEN',
                'detail' => match ($quality) {
                    'GREEN' => 'High', 'YELLOW' => 'Medium', 'RED' => 'Low', default => 'Not rated yet'
                }, 'action' => null],
            ['key' => 'blue_tick', 'label' => 'Blue tick', 'ok' => $oba === 'APPROVED',
                'detail' => match (true) {
                    $oba === 'APPROVED' => 'Approved.',
                    $oba === 'PENDING' => 'Requested; Meta is reviewing it.',
                    $oba === 'REJECTED' => 'Rejected by Meta. It can be requested again in WhatsApp Manager.',
                    $eligibleIn === null => 'Eligible 30 days after registration.',
                    $eligibleIn > 0 => "Eligible in {$eligibleIn} day".($eligibleIn === 1 ? '' : 's').'.',
                    default => 'Eligible now.',
                },
                'action' => $oba === 'APPROVED' || $oba === 'PENDING' || ($eligibleIn ?? 1) > 0 ? null : 'blue_tick'],
        ];
    }

    /** What the number shows while it is not yet verified by a delivered test message. */
    public static function verification(PhoneNumber $number): string
    {
        return match (true) {
            $number->status === PhoneNumberStatus::Disconnected => 'disconnected',
            $number->test_delivered_at !== null || $number->status === PhoneNumberStatus::Connected => 'connected',
            $number->test_sent_at === null => 'needs_test',
            $number->test_sent_at->lt(now()->subMinutes(2)) => 'no_webhook',
            default => 'waiting',
        };
    }

    // ── Internals ─────────────────────────────────────────────────────────────────────────

    private function register(PhoneNumber $number, string $token): void
    {
        try {
            $this->graph->registerPhoneNumber($number->phone_number_id, $this->secrets->get((string) $number->pin_secret_id), $token);
        } catch (MetaApiException $e) {
            $error = OwnNumberError::fromMeta($e);
            if ($error->rateLimited) {
                $this->context->run($this->tenantOf($number), fn () => $number->forceFill(['register_locked_until' => now()->addMinutes(self::REGISTER_LOCK_MINUTES)])->save());
            }
            $this->record('own_number.register_failed', $number, ['reason' => $error->getMessage(), 'meta' => $error->details]);
            throw $error;
        }
        // registered_at starts the 30-day blue-tick count; registering again keeps the first date.
        $this->context->run($this->tenantOf($number), fn () => $number->forceFill(['registered_at' => $number->registered_at ?? now(), 'register_locked_until' => null, 'platform_type' => 'CLOUD_API'])->save());
    }

    /** POST subscribed_apps, then GET subscribed_apps: engageX must be in the list. */
    private function subscribe(PhoneNumber $number, string $token): void
    {
        $waba = $this->context->bypass(fn () => WabaAccount::query()->findOrFail($number->waba_account_id));
        try {
            $this->graph->subscribeApp($waba->waba_id, $token);
            $listed = in_array($this->graph->appId(), array_column($this->graph->listSubscribedApps($waba->waba_id, $token), 'id'), true);
        } catch (MetaApiException $e) {
            throw OwnNumberError::fromMeta($e);
        }
        $this->context->bypass(fn () => WabaAccount::query()->where('waba_id', $waba->waba_id)->where('connection_type', 'own')
            ->update(['is_subscribed_to_webhooks' => $listed, 'subscription_checked_at' => now()]));
        if (! $listed) {
            throw new OwnNumberError('Meta accepted the subscription but engageX is not in the account\'s subscribed apps yet. Try "Subscribe again" in a minute.');
        }
    }

    private function storePin(PhoneNumber $number, string $pin): void
    {
        $this->context->run($this->tenantOf($number), function () use ($number, $pin) {
            if ($number->pin_secret_id !== null) {
                $this->secrets->replace($number->pin_secret_id, $pin);
            } else {
                $number->forceFill(['pin_secret_id' => $this->secrets->put('whatsapp.registration_pin', $pin, $number->tenant_id)])->save();
            }
        });
    }

    private function assertPin(string $pin): void
    {
        if (preg_match('/^\d{6}$/', $pin) !== 1) {
            throw new OwnNumberError('The two-step verification PIN is 6 digits.');
        }
    }

    private function assertNotLocked(?PhoneNumber $number): void
    {
        $until = $number?->register_locked_until;
        if ($until !== null && $until->isFuture()) {
            throw new OwnNumberError('Meta has paused registration for this number. Try again after '.$until->timezone('Asia/Dubai')->format('H:i').' (UAE time).');
        }
    }

    private function tokenFor(PhoneNumber $number): string
    {
        $waba = $this->context->bypass(fn () => WabaAccount::query()->findOrFail($number->waba_account_id));

        return $this->credentials->tokenFor($waba);
    }

    private function tenantOf(PhoneNumber $number): Tenant
    {
        return $this->context->bypass(fn () => Tenant::query()->findOrFail($number->tenant_id));
    }

    /** @return ?array{id: string, name: string} */
    private function workspace(string $tenantId): ?array
    {
        $tenant = $this->context->bypass(fn () => Tenant::query()->find($tenantId));

        return $tenant !== null ? ['id' => (string) $tenant->id, 'name' => (string) $tenant->name] : null;
    }

    /**
     * Every own-number action: the admin's name, the time and the number, as the brief asks (the
     * entry's actor and created_at say the same; these copies stay readable in exports).
     *
     * @param  array<string, mixed>  $meta
     */
    private function record(string $action, PhoneNumber $number, array $meta = []): void
    {
        $admin = auth('admin')->user();
        $this->audit->record($action, $number, meta: $meta + [
            'admin' => $admin instanceof PlatformAdmin ? $admin->name : 'System',
            'at' => now()->toIso8601String(),
            'number' => $number->display_phone_number,
            'phone_number_id' => $number->phone_number_id,
        ], tenantId: $number->tenant_id);
    }

    /** A popup (signup) row that holds the account: own numbers can't be connected from it. */
    private function popupAccount(string $wabaId): ?WabaAccount
    {
        return $this->context->bypass(fn () => WabaAccount::query()->where('waba_id', $wabaId)->where('connection_type', 'signup')
            ->where('status', WabaStatus::Connected)->first());
    }

    private function humanize(string $value): string
    {
        return ucfirst(strtolower(str_replace('_', ' ', $value)));
    }
}
