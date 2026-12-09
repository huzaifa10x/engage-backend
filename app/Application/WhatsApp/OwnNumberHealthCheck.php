<?php

declare(strict_types=1);

namespace App\Application\WhatsApp;

use App\Domain\Identity\Enums\AdminAbility;
use App\Domain\Identity\Models\AdminAlert;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Enums\WabaStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Infrastructure\Meta\GraphClient;
use App\Infrastructure\Meta\MetaApiException;
use App\Notifications\InternalAlertNotification;
use Illuminate\Support\Facades\Notification;

/**
 * The daily check of own numbers (Connect own number, Super Admin):
 *   • debug_token on each portfolio token (still valid, both WhatsApp permissions);
 *   • GET subscribed_apps on each own WhatsApp account (engageX still subscribed);
 *   • GET each own number (name, name status, quality, verification, blue tick), cached for the card.
 * The staff accounts that connect numbers are alerted by email and in-app (the Super Admin bell)
 * when a check fails or a number's quality is Medium or Low (yellow or red).
 */
final class OwnNumberHealthCheck
{
    public function __construct(
        private readonly GraphClient $graph,
        private readonly WhatsappCredentials $credentials,
        private readonly TenantContext $context,
        private readonly PhoneNumberSync $sync,
    ) {}

    /** @return list<string> the problems found (also emailed when there are any) */
    public function run(bool $notify = true): array
    {
        $problems = [];

        $tokens = $this->context->bypass(fn () => PlatformMetaToken::query()->orderBy('created_at')->get());
        $failing = [];
        foreach ($tokens as $token) {
            $error = $this->checkToken($token);
            if ($error !== null) {
                $failing[$token->id] = true;
                $problems[] = "Token “{$token->label}” ({$token->masked}): {$error}";
            }
        }

        $wabas = $this->context->bypass(fn () => WabaAccount::query()->where('connection_type', 'own')->where('status', WabaStatus::Connected)->get());
        foreach ($wabas as $waba) {
            $tenant = $this->context->bypass(fn () => Tenant::query()->find($waba->tenant_id));
            if (! $tenant instanceof Tenant) {
                continue;
            }
            $this->context->run($tenant, function () use ($waba, $failing, &$problems) {
                $numbers = PhoneNumber::query()->where('waba_account_id', $waba->id)->where('status', '!=', PhoneNumberStatus::Disconnected)->get();
                if (isset($failing[$waba->platform_token_id])) {
                    foreach ($numbers as $number) {
                        $number->forceFill(['health_problems' => ['The portfolio token failed its check.'], 'health_checked_at' => now()])->save();
                        $problems[] = "{$number->display_phone_number}: the portfolio token failed its check.";
                    }

                    return;
                }

                $wabaProblem = null;
                try {
                    $token = $this->credentials->tokenFor($waba);
                    $listed = in_array($this->graph->appId(), array_column($this->graph->listSubscribedApps($waba->waba_id, $token), 'id'), true);
                    $waba->forceFill(['is_subscribed_to_webhooks' => $listed, 'subscription_checked_at' => now()])->save();
                    if (! $listed) {
                        $wabaProblem = 'engageX is no longer subscribed to the account\'s webhooks.';
                    }
                } catch (MetaApiException $e) {
                    $token = null;
                    $wabaProblem = 'Subscribed apps could not be read: '.OwnNumberError::fromMeta($e)->getMessage();
                }

                foreach ($numbers as $number) {
                    $found = $wabaProblem !== null ? [$wabaProblem] : [];
                    if ($token !== null) {
                        try {
                            $node = $this->graph->getNumberHealth($number->phone_number_id, $token);
                            $this->sync->applyPhoneNumber($number, $node);
                            $oba = is_array($node['official_business_account'] ?? null) ? ($node['official_business_account']['oba_status'] ?? null) : null;
                            $oba ??= ($node['is_official_business_account'] ?? null) === true ? 'APPROVED' : null;
                            $number->forceFill(array_filter(['oba_status' => $oba]))->save();
                            if (($node['platform_type'] ?? 'CLOUD_API') !== 'CLOUD_API') {
                                $found[] = 'Not registered on the Cloud API.';
                            }
                        } catch (MetaApiException $e) {
                            $found[] = 'Meta could not be read: '.OwnNumberError::fromMeta($e)->getMessage();
                        }
                    }
                    $quality = strtoupper((string) $number->quality_rating);
                    if (in_array($quality, ['YELLOW', 'RED'], true)) {
                        $found[] = 'Quality is '.($quality === 'RED' ? 'Low (red)' : 'Medium (yellow)').'.';
                    }
                    $number->forceFill(['health_problems' => $found ?: null, 'health_checked_at' => now()])->save();
                    foreach ($found as $problem) {
                        $problems[] = "{$number->display_phone_number}: {$problem}";
                    }
                }
            });
        }

        if ($notify && $problems !== []) {
            $this->alert($problems);
        }

        return $problems;
    }

    /** How many own numbers and tokens need attention (the Super Admin's sidebar badge). */
    public function attentionCount(): int
    {
        return $this->context->bypass(fn () => PlatformMetaToken::query()->where('status', 'failing')->count()
            + PhoneNumber::query()->whereNotNull('health_problems')->where('status', '!=', PhoneNumberStatus::Disconnected)
                ->whereIn('waba_account_id', WabaAccount::query()->where('connection_type', 'own')->select('id'))->count());
    }

    private function checkToken(PlatformMetaToken $token): ?string
    {
        $error = null;
        try {
            $data = $this->graph->debugToken($this->credentials->ownToken($token));
            $scopes = array_map('strval', (array) ($data['scopes'] ?? []));
            $missing = array_diff(['whatsapp_business_management', 'whatsapp_business_messaging'], $scopes);
            $error = match (true) {
                ($data['is_valid'] ?? false) !== true => 'This token no longer works. Generate a new one for the system user.',
                $missing !== [] => 'The token is missing the '.implode(' and ', $missing).' permission.',
                default => null,
            };
        } catch (MetaApiException $e) {
            $error = OwnNumberError::fromMeta($e)->getMessage();
        }

        $this->context->bypass(fn () => $token->forceFill([
            'status' => $error === null ? 'ok' : 'failing',
            'last_error' => $error === null ? null : ['message' => $error, 'code' => null, 'at' => now()->toIso8601String()],
            'last_checked_at' => now(),
        ])->save());

        return $error;
    }

    /**
     * Email and an in-app alert (the Super Admin bell) for each staff account that connects numbers.
     *
     * @param  list<string>  $problems
     */
    private function alert(array $problems): void
    {
        $staff = $this->context->bypass(fn () => PlatformAdmin::query()->get())
            ->filter(fn (PlatformAdmin $a) => $a->can(AdminAbility::NumbersConnect))->values();
        if ($staff->isEmpty()) {
            return;
        }
        $title = 'Own numbers need attention';
        $body = implode("\n", $problems);

        $this->context->bypass(fn () => $staff->each(fn (PlatformAdmin $a) => AdminAlert::query()->create([
            'platform_admin_id' => $a->id, 'kind' => 'own_numbers.health', 'title' => $title, 'body' => $body, 'path' => '/admin/settings/numbers',
        ])));

        $to = $staff->pluck('email')->filter()->unique()->values()->all();
        if ($to !== []) {
            Notification::route('mail', $to)->notify(new InternalAlertNotification($title, $body, ['problems' => count($problems)], '/admin/settings/numbers'));
        }
    }
}
