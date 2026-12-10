<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Application\WhatsApp\WhatsappCredentials;
use App\Domain\Crm\Services\SettingsLog;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Infrastructure\Meta\GraphClient;
use App\Infrastructure\Meta\MetaApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The workspace's own WhatsApp @username, one per connected number (Usernames and BSUID brief, V).
 *
 * States: none, reserved (approved, visible once WhatsApp rolls usernames out), approved (live,
 * found by exact search) and revoked (Meta removed or replaced it). A name is checked here before
 * Meta is called; Meta allows 2 changes per 14 days (10 when the name is one it reserved).
 */
final class BusinessUsernames
{
    public const LIMIT = 2;

    public const LIMIT_RESERVED = 10;

    public const WINDOW_DAYS = 14;

    /** Country-code and common domain endings a username can't end with. */
    private const DOMAINS = ['com', 'net', 'org', 'info', 'biz', 'io', 'co', 'app', 'ae', 'sa', 'qa', 'kw', 'bh', 'om', 'eg', 'uk', 'us', 'in', 'pk', 'gov', 'edu'];

    public function __construct(
        private readonly GraphClient $graph,
        private readonly WhatsappCredentials $credentials,
        private readonly TenantContext $context,
    ) {}

    /** Why a requested name is not valid (null: it is). Upper and lower case are the same name. */
    public static function invalid(string $username): ?string
    {
        $u = strtolower(ltrim(trim($username), '@'));

        return match (true) {
            mb_strlen($u) < 3 || mb_strlen($u) > 35 => 'Use 3 to 35 characters.',
            preg_match('/^[a-z0-9._]+$/', $u) !== 1 => 'Use only a–z, 0–9, full stops (.) and underscores (_).',
            preg_match('/[a-z]/', $u) !== 1 => 'Include at least one letter.',
            str_starts_with($u, '.') || str_ends_with($u, '.') => 'A username can’t start or end with a full stop.',
            str_contains($u, '..') => 'A username can’t have two full stops in a row.',
            str_starts_with($u, 'www.') => 'A username can’t start with www.',
            preg_match('/\.('.implode('|', self::DOMAINS).')$/', $u) === 1 => 'A username can’t end with a domain such as .com or .ae.',
            default => null,
        };
    }

    /**
     * The card: the state at Meta (refreshed), the changes left, and the order customers see the business in.
     *
     * @return array<string, mixed>
     */
    public function card(PhoneNumber $number, bool $refresh = true): array
    {
        $error = null;
        if ($refresh) {
            try {
                $state = $this->graph->getBusinessUsername($number->phone_number_id, $this->token($number));
                $this->store($number, $state['username'], $state['username'] !== null ? ($state['status'] ?? 'approved') : null);
            } catch (MetaApiException $e) {
                $error = self::explain($e);
            }
        }
        $number->refresh();

        return [
            'phone_number_id' => $number->id,
            'username' => $number->getAttribute('business_username'),
            'status' => $number->getAttribute('business_username_status') ?? 'none',
            'checked_at' => $number->getAttribute('business_username_checked_at')?->toIso8601String(),
            'changes_left' => $this->changesLeft($number, false),
            'changes_left_reserved' => $this->changesLeft($number, true),
            'coexistence' => (bool) $number->getAttribute('is_on_biz_app'),
            // The latest change from engageX (also in the settings log), shown as "Last changed by … ".
            'last_change' => ($row = DB::table('business_username_changes as c')->leftJoin('tenant_memberships as m', 'm.id', '=', 'c.membership_id')
                ->leftJoin('users as u', 'u.id', '=', 'm.user_id')->where('c.phone_number_id', $number->id)->orderByDesc('c.created_at')
                ->first(['c.username', 'c.created_at', 'u.name'])) !== null
                ? ['username' => $row->username, 'by' => $row->name, 'at' => Carbon::parse($row->created_at)->toIso8601String()] : null,
            'error' => $error,
            // What customers see, in this order: their saved name → verified / OBA name → @username → phone.
            'customer_view' => [
                'The name the customer saved',
                $number->verified_name !== null ? $number->verified_name.' (verified name)' : 'Your verified name',
                $number->getAttribute('business_username') !== null ? '@'.$number->getAttribute('business_username') : '@username',
                (string) $number->display_phone_number,
            ],
        ];
    }

    /** @return list<string> the names Meta reserved for this business ("Claim") */
    public function suggestions(PhoneNumber $number): array
    {
        return $this->graph->getBusinessUsernameSuggestions($number->phone_number_id, $this->token($number));
    }

    /**
     * Claims a reserved name or requests a custom one. Checked first (format, changes left), then Meta.
     *
     * @return array{status: ?string, secured: bool}
     *
     * @throws MetaApiException
     */
    public function request(PhoneNumber $number, string $username, bool $reserved, bool $forceTransfer = false): array
    {
        $username = strtolower(ltrim(trim($username), '@'));
        if (($why = self::invalid($username)) !== null) {
            throw new UsernameRefused($why, 'invalid');
        }
        if ($this->changesLeft($number, $reserved) <= 0) {
            throw new UsernameRefused('This number has used its username changes for now. Meta allows '.($reserved ? self::LIMIT_RESERVED : self::LIMIT).' changes in 14 days.', 'limit');
        }

        $status = $this->graph->setBusinessUsername($number->phone_number_id, $username, $forceTransfer, $this->token($number)) ?? 'reserved';
        $this->store($number, $username, $status);
        DB::table('business_username_changes')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $number->tenant_id, 'phone_number_id' => $number->id, 'username' => $username,
            'reserved' => $reserved, 'status' => $status, 'membership_id' => $this->context->membership()?->id, 'created_at' => now(),
        ]);
        app(SettingsLog::class)->record('numbers', ($forceTransfer ? 'Moved' : ($reserved ? 'Claimed' : 'Requested')).' the WhatsApp username @'.$username.' for '.$number->display_phone_number.' ('.$status.')');

        return ['status' => $status, 'secured' => in_array($status, ['approved', 'reserved'], true)];
    }

    /** Releases the number's username (147007: "Release it" before requesting another). */
    public function release(PhoneNumber $number): void
    {
        $old = $number->getAttribute('business_username');
        $this->graph->deleteBusinessUsername($number->phone_number_id, $this->token($number));
        $this->store($number, null, null);
        app(SettingsLog::class)->record('numbers', 'Released the WhatsApp username'.($old !== null ? ' @'.$old : '').' of '.$number->display_phone_number);
    }

    public function changesLeft(PhoneNumber $number, bool $reserved): int
    {
        $used = DB::table('business_username_changes')->where('phone_number_id', $number->id)
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))->count();

        return max(0, ($reserved ? self::LIMIT_RESERVED : self::LIMIT) - $used);
    }

    /**
     * Meta's status (approved | reserved | deleted) as a card state (config meta_identity.username.status_map);
     * an unknown status with a username counts as approved, "deleted" as none.
     */
    public static function cardStatus(?string $username, ?string $status): ?string
    {
        $map = (array) config('meta_identity.username.status_map');
        $status = $status !== null ? strtolower($status) : null;
        if ($status !== null && array_key_exists($status, $map)) {
            return $map[$status] === null ? null : (string) $map[$status];
        }

        return $username !== null ? 'approved' : null;
    }

    /** business_username_updates webhook, and every read from Meta. */
    public function store(PhoneNumber $number, ?string $username, ?string $status): void
    {
        $number->forceFill([
            'business_username' => $username,
            'business_username_status' => self::cardStatus($username, $status),
            'business_username_checked_at' => now(),
        ])->save();
    }

    /**
     * What a Meta error means on the card, and what the user can do next.
     *
     * @return array{code: ?int, message: string, action: ?string}
     */
    public static function explain(MetaApiException $e): array
    {
        [$message, $action] = match ($e->metaCode) {
            147001 => ['This username isn’t available. Try one of the reserved names, or another name.', 'suggestions'],
            147002 => ['Your business portfolio needs a higher messaging limit before it can have a username.', 'messaging_limit'],
            147003, 147004 => ['This username belongs to your Facebook Page or Instagram account. Link this number to that Page or Instagram account in Business Suite first, then try again.', 'link_account'],
            147005 => ['Another number in your business portfolio has this username. You can move it to this number; the other number loses it.', 'force_transfer'],
            147006 => ['This number is also on the WhatsApp Business app. Manage this username in the WhatsApp Business app.', 'locked'],
            147007 => ['This number already has a different reserved username. Use it, or release it before requesting a new one.', 'release_reserved'],
            133010 => ['This number isn’t registered for the WhatsApp API yet. Finish connecting it first.', 'not_registered'],
            130429 => ['Too many username changes. Try again when the limit resets.', 'retry_later'],
            10, 33 => ['engageX can’t manage this number’s username: a permission or token problem. Check the connection health card.', 'connection'],
            default => [$e->getMessage() !== '' ? $e->getMessage() : 'Meta couldn’t update the username. Try again.', null],
        };

        return ['code' => $e->metaCode, 'message' => $message, 'action' => $action];
    }

    private function token(PhoneNumber $number): string
    {
        $waba = $number->wabaAccount ?? throw new UsernameRefused('This number is no longer connected.', 'not_registered');

        return $this->credentials->tokenFor($waba);
    }
}
