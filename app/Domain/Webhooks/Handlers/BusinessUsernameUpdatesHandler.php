<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Handlers;

use App\Application\Notifications\WorkspaceMailer;
use App\Domain\Access\SystemRole;
use App\Domain\Notifications\Services\PushNotifier;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\ProcessResult;
use App\Domain\Webhooks\WebhookChange;
use App\Domain\WhatsApp\Services\BusinessUsernames;
use App\Notifications\NumberQualityNotification;

/**
 * field `business_username_updates`: Meta approved, reserved or revoked a number's @username. The
 * Settings › Numbers card follows it; when it is revoked, the workspace's Owners are told (email
 * and phone notification).
 */
final class BusinessUsernameUpdatesHandler implements WebhookHandler
{
    public function __construct(private readonly BusinessUsernames $usernames) {}

    public function fields(): array
    {
        return ['business_username_updates'];
    }

    public function handle(WebhookChange $change): ProcessResult
    {
        $v = $change->value;
        $number = $change->numberByDisplay(isset($v['display_phone_number']) ? (string) $v['display_phone_number'] : null);
        if ($number === null) {
            return ProcessResult::Ignored;
        }
        $status = strtolower((string) ($v['status'] ?? $v['context'] ?? $v['event'] ?? ''));
        $username = isset($v['username']) && is_string($v['username']) && $v['username'] !== '' ? ltrim($v['username'], '@') : $number->getAttribute('business_username');
        $previous = $number->getAttribute('business_username_status');

        $this->usernames->store($number, $status === 'deleted' ? null : $username, $status === 'deleted' ? null : $status);

        if ($status === 'revoked' && $previous !== 'revoked') {
            $tenant = app(TenantContext::class)->tenant();
            $title = 'WhatsApp removed the username @'.$username;
            $body = "Meta revoked the WhatsApp username of {$number->display_phone_number}. Customers can no longer find it by @{$username}. Open Settings › Numbers to choose another.";
            app(WorkspaceMailer::class)->toOwners($tenant, new NumberQualityNotification($tenant->name, $title, $body));
            TenantMembership::query()->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('key', SystemRole::Owner->value)->where('is_system', true))->get()
                ->each(fn (TenantMembership $m) => app(PushNotifier::class)->toMember($m, 'username_revoked', $title, $body, '/channels'));
        }

        return ProcessResult::Processed;
    }
}
