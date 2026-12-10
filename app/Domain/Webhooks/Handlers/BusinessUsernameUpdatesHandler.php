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
use App\Infrastructure\Meta\MetaShape;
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
        $number = $change->numberByDisplay(MetaShape::string($v, 'username_webhook.phone_keys'));
        if ($number === null) {
            return ProcessResult::Ignored;
        }
        // Meta: status is approved | reserved | deleted; a revocation is context "revoked" (then status
        // "deleted" = removed, otherwise Meta replaced it with a generated name). Legacy status "revoked" too.
        $metaStatus = strtolower((string) MetaShape::string($v, 'username_webhook.status_keys'));
        $context = strtolower((string) MetaShape::string($v, 'username_webhook.context_keys'));
        $revoked = in_array($context, (array) config('meta_identity.username_webhook.revoked_contexts'), true) || $metaStatus === 'revoked';
        $old = $number->getAttribute('business_username');
        $username = ltrim((string) MetaShape::string($v, 'username_webhook.username_keys'), '@') ?: null;
        $previous = $number->getAttribute('business_username_status');

        if ($revoked && ($metaStatus === 'deleted' || $metaStatus === 'revoked' || $username === null)) {
            // Removed: the card keeps the old name, marked Revoked.
            $this->usernames->store($number, $old ?? $username, 'revoked');
        } else {
            $this->usernames->store($number, $metaStatus === 'deleted' ? null : ($username ?? $old), $metaStatus === '' ? null : $metaStatus);
        }
        $status = $revoked ? 'revoked' : $metaStatus;
        $replacement = $revoked && $metaStatus !== 'deleted' && $metaStatus !== 'revoked' && $username !== null && $username !== $old ? $username : null;
        $username = $old ?? $username;

        if ($status === 'revoked' && $previous !== 'revoked') {
            $tenant = app(TenantContext::class)->tenant();
            $title = 'WhatsApp removed the username @'.$username;
            $body = "Meta revoked the WhatsApp username of {$number->display_phone_number}. Customers can no longer find it by @{$username}."
                .($replacement !== null ? " WhatsApp gave the number the name @{$replacement} instead." : '').' Open Settings › WhatsApp numbers to choose another.';
            app(WorkspaceMailer::class)->toOwners($tenant, new NumberQualityNotification($tenant->name, $title, $body));
            TenantMembership::query()->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('key', SystemRole::Owner->value)->where('is_system', true))->get()
                ->each(fn (TenantMembership $m) => app(PushNotifier::class)->toMember($m, 'username_revoked', $title, $body, '/channels'));
        }

        return ProcessResult::Processed;
    }
}
