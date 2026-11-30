<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Application\WhatsApp\NumberAccess;
use App\Domain\Access\Permission;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Available / Away (Inbox and CRM handoff II.3). Available means all of:
 *  - the agent's status is Available (top bar on desktop, More on the phone);
 *  - real use of engageX in the last 10 minutes on any device (clicking, typing, scrolling, opening
 *    chats). An open tab or an installed app with push on is not enough, or a PC left on overnight
 *    would get chats;
 *  - they can reply on that WhatsApp number.
 * After 30 minutes with no activity the status turns to Away by itself, and the agent is told why.
 * Choosing Away or signing out also makes an agent unavailable. Chats they already own stay theirs.
 */
final class Presence
{
    public const ACTIVE_MINUTES = 10;

    public const IDLE_AWAY_MINUTES = 30;

    public function __construct(private readonly NumberAccess $access) {}

    public static function isAvailable(TenantMembership $member, ?Carbon $now = null): bool
    {
        $now ??= now();

        return $member->isActive() && ($member->getAttribute('availability') ?? 'available') === 'available'
            && $member->last_active_at !== null && $member->last_active_at->gte($now->copy()->subMinutes(self::ACTIVE_MINUTES));
    }

    /** @return Collection<int, TenantMembership> available agents who can reply on this number */
    public function availableFor(PhoneNumber $number): Collection
    {
        return TenantMembership::query()->active()->with('role')
            ->where('availability', 'available')->where('last_active_at', '>=', now()->subMinutes(self::ACTIVE_MINUTES))
            ->get()->filter(fn (TenantMembership $m) => $this->canReplyOn($m, $number))->values();
    }

    public function canReplyOn(TenantMembership $member, PhoneNumber $number): bool
    {
        if ($member->role === null || ! $member->role->grants(Permission::InboxReply)) {
            return false;
        }
        try {
            $this->access->ensureCanAccess($member, $number);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Real activity from desktop or the phone. Returns true when this made the agent available again
     * (they were Available but idle), so chats waiting in Unassigned can go to them.
     */
    public static function touch(TenantMembership $member): bool
    {
        $wasAvailable = self::isAvailable($member);
        $member->forceFill(['last_active_at' => now()])->saveQuietly();

        return ! $wasAvailable && self::isAvailable($member);
    }

    /**
     * Sets Available or Away. Returns true when the agent became available.
     *
     * @param  'available'|'away'  $status
     * @param  'manual'|'idle'|'signed_out'  $reason
     */
    public static function set(TenantMembership $member, string $status, string $reason = 'manual'): bool
    {
        $was = self::isAvailable($member);
        $fill = ['availability' => $status, 'away_reason' => $status === 'away' ? $reason : null, 'availability_changed_at' => now()];
        if ($status === 'available' && $reason === 'manual') {
            $fill['last_active_at'] = now();   // choosing Available is itself activity
        }
        $member->forceFill($fill)->saveQuietly();

        return ! $was && self::isAvailable($member);
    }

    /** @return array{status: string, available: bool, away_reason: ?string, last_active_at: ?string} */
    public static function summary(TenantMembership $member): array
    {
        return [
            'status' => (string) ($member->getAttribute('availability') ?? 'available'),
            'available' => self::isAvailable($member),
            'away_reason' => $member->getAttribute('away_reason'),
            'last_active_at' => $member->last_active_at?->toIso8601String(),
        ];
    }
}
