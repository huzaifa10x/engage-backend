<?php

declare(strict_types=1);

namespace App\Application\Identity;

use App\Domain\Identity\Models\User;
use App\Notifications\LoginCodeNotification;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Sign-in by password + emailed one-time code, with a 24-hour trust window per browser.
 *
 *  • the code: 6 digits, hashed at rest, valid 10 minutes, single use, dead after 5 wrong guesses;
 *  • sending: at most one a minute and five an hour per account;
 *  • trust: a browser that entered a code holds a random token (httpOnly cookie) for 24 hours;
 *    only its hash is stored. Within the window that browser signs in with the password alone.
 *    Any other browser, and this one after the window, is asked for a code again.
 *  • remember this device (and the installed phone app): the browser stays signed in until the
 *    person signs out; there is no end date. Its cookies are renewed while it is used, since
 *    browsers keep a cookie for 400 days at most. A password reset, "Sign out everywhere"
 *    (support) and "Forget remembered devices" end it.
 */
final class LoginVerification
{
    public const COOKIE = 'engage_trusted';

    public const SESSION_STAMP = 'auth.login_verified_at';

    /** Until when this session's sign-in stays valid (a remembered device or the app: FOREVER). */
    public const SESSION_UNTIL = 'auth.login_verified_until';

    /** Session key: the installed-app device this session belongs to. */
    public const SESSION_DEVICE = 'auth.app_device';

    /** Sent by the installed phone app on every request: its own random device key. */
    public const DEVICE_HEADER = 'X-Engage-Device';

    public const CODE_MINUTES = 10;

    /** "Until signed out": a remembered browser and the installed app have no end date. */
    public const FOREVER = 4102444800; // 2100-01-01

    /** The longest a browser keeps a cookie (Chrome caps every cookie at 400 days). */
    public const COOKIE_MINUTES = 400 * 1440;

    /** Session key: when this session last renewed its stay-signed-in cookies. */
    public const SESSION_RENEWED = 'auth.cookies_renewed_at';

    /**
     * Signs this browser (or installed app) out and leaves every other one signed in. Laravel's
     * plain logout() also resets the user's "keep me signed in" token, which signs the installed
     * app out on the phone the next time its session idles.
     */
    public static function signOutThisDevice(): void
    {
        $guard = Auth::guard('web');
        $guard instanceof SessionGuard ? $guard->logoutCurrentDevice() : $guard->logout();
    }

    public static function enabled(): bool
    {
        return (bool) config('engage.login_otp.enabled', true);
    }

    public static function windowHours(): int
    {
        return max(1, (int) config('engage.login_otp.window_hours', 24));
    }

    /**
     * The installed app's device key, when this request comes from the installed app. Browsers (and
     * the app in a normal tab) send none.
     */
    public static function appDevice(Request $request): ?string
    {
        $key = $request->header(self::DEVICE_HEADER);

        return is_string($key) && preg_match('/^[A-Za-z0-9-]{16,64}$/', $key) === 1 ? $key : null;
    }

    /**
     * When this browser last entered a code for this user and until when that counts, if it still does.
     *
     * @return ?array{at: int, until: int, remembered: bool, device: ?string}
     */
    public function trusted(Request $request, User $user): ?array
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || $token === '') {
            return null;
        }
        $stored = Cache::get($this->trustKey($user, $token));
        // Before "remember this device", the entry was the time alone (24-hour window). Some cache
        // stores hand numbers back as strings.
        if (is_numeric($stored)) {
            $stored = ['at' => (int) $stored, 'until' => (int) $stored + self::windowHours() * 3600, 'remembered' => false];
        }
        if (! is_array($stored) || ! is_numeric($stored['at'] ?? null) || ! is_numeric($stored['until'] ?? null)) {
            return null;
        }
        $at = (int) $stored['at'];
        $remembered = (bool) ($stored['remembered'] ?? false);
        // Remembered browsers and the app have no end date (also those remembered when they had one).
        $until = $remembered ? self::FOREVER : (int) $stored['until'];
        if ($until <= now()->timestamp) {
            return null;
        }
        // The installed app's sign-in holds only in that app, and only while it is the person's app
        // phone (a sign-in to the app on another phone ends it).
        $device = $stored['device'] ?? null;
        if (is_string($device) && ($device !== self::appDevice($request) || $device !== $user->getAttribute('app_device_id'))) {
            return null;
        }
        // Remembered devices end with a password reset, "Sign out everywhere" or "Forget remembered devices".
        foreach (['login_trust_reset_at', 'sessions_revoked_at'] as $column) {
            $reset = $user->getAttribute($column);
            if ($reset instanceof \DateTimeInterface && $at <= $reset->getTimestamp()) {
                return null;
            }
        }

        return ['at' => $at, 'until' => $until, 'remembered' => $remembered, 'device' => is_string($device) ? $device : null];
    }

    /**
     * Marks this browser as verified now and returns the cookie that proves it: for the 24-hour
     * window, or until signed out when the person ticked "Remember this device" (and in the app).
     */
    public function trust(User $user, bool $remember = false, ?string $device = null): Cookie
    {
        $token = Str::random(64);
        $remember = $remember || $device !== null;
        $entry = ['at' => now()->timestamp, 'until' => $remember ? self::FOREVER : now()->addHours(self::windowHours())->timestamp, 'remembered' => $remember, 'device' => $device];
        $remember ? Cache::forever($this->trustKey($user, $token), $entry) : Cache::put($this->trustKey($user, $token), $entry, now()->addHours(self::windowHours()));
        if ($device !== null && $device !== $user->getAttribute('app_device_id')) {
            // This phone is now the person's app phone: the app on any other phone is signed out.
            $user->forceFill(['app_device_id' => $device, 'app_device_at' => now()])->saveQuietly();
        }

        return self::trustCookie($token, $remember ? self::COOKIE_MINUTES : self::windowHours() * 60);
    }

    private static function trustCookie(string $token, int $minutes): Cookie
    {
        return cookie(self::COOKIE, $token, $minutes, '/', null, (bool) config('session.secure'), true, false, 'lax');
    }

    /** Until when a sign-in verified now stays valid: until signed out in the app and on a remembered browser. */
    public static function validUntil(bool $remember, ?string $device): ?int
    {
        return $device !== null || $remember ? self::FOREVER : null;
    }

    /**
     * A browser or app that stays signed in until signed out: renews its cookies (at most once a
     * day), so the 400-day limit browsers put on a cookie never signs it out.
     */
    public static function renewCookies(Request $request, User $user): void
    {
        $session = $request->session();
        if ((int) $session->get(self::SESSION_UNTIL) !== self::FOREVER || (int) $session->get(self::SESSION_RENEWED) > now()->subDay()->timestamp) {
            return;
        }
        $session->put(self::SESSION_RENEWED, now()->timestamp);
        $token = $request->cookie(self::COOKIE);
        if (is_string($token) && $token !== '') {
            CookieJar::queue(self::trustCookie($token, self::COOKIE_MINUTES));
        }
        $guard = Auth::guard('web');
        $remember = $user->getRememberToken();
        if ($guard instanceof SessionGuard && is_string($remember) && $remember !== '') {
            CookieJar::queue($guard->getRecallerName(), $user->getAuthIdentifier().'|'.$remember.'|'.$guard->hashPasswordForCookie($user->getAuthPassword()), self::COOKIE_MINUTES);
        }
    }

    /** Puts the verified sign-in on the session: since when, and until when it stays valid. */
    public static function stamp(Request $request, int $at, ?int $until = null, ?string $device = null): void
    {
        $request->session()->put(self::SESSION_STAMP, $at);
        $until !== null ? $request->session()->put(self::SESSION_UNTIL, $until) : $request->session()->forget(self::SESSION_UNTIL);
        $device !== null ? $request->session()->put(self::SESSION_DEVICE, $device) : $request->session()->forget(self::SESSION_DEVICE);
    }

    /** "Forget remembered devices": every browser must enter a code at its next sign-in. */
    public function forgetDevices(User $user): void
    {
        $user->forceFill(['login_trust_reset_at' => now()])->save();
    }

    /**
     * Emails a fresh code. Returns the wait in seconds when a send limit applies (nothing is sent).
     *
     * @return array{sent: bool, retry_in: int}
     */
    public function send(User $user): array
    {
        $minute = 'login-otp-send:'.$user->id;
        $hour = 'login-otp-send-hour:'.$user->id;
        if (RateLimiter::tooManyAttempts($minute, 1)) {
            return ['sent' => false, 'retry_in' => RateLimiter::availableIn($minute)];
        }
        if (RateLimiter::tooManyAttempts($hour, 5)) {
            return ['sent' => false, 'retry_in' => RateLimiter::availableIn($hour)];
        }
        RateLimiter::hit($minute, 60);
        RateLimiter::hit($hour, 3600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = now()->addMinutes(self::CODE_MINUTES);
        Cache::put($this->codeKey($user), ['hash' => Hash::make($code), 'attempts' => 0, 'expires_at' => $expires->timestamp], $expires);

        // Sent now, not queued: the person is looking at the code screen, and a mail failure must surface here.
        $user->notifyNow(new LoginCodeNotification($code, self::CODE_MINUTES));

        return ['sent' => true, 'retry_in' => 60];
    }

    /** @return 'ok'|'invalid'|'expired'|'locked' */
    public function check(User $user, string $code): string
    {
        $stored = Cache::get($this->codeKey($user));
        if (! is_array($stored) || (int) ($stored['expires_at'] ?? 0) <= now()->timestamp) {
            return 'expired';
        }
        if ((int) $stored['attempts'] >= 5) {
            return 'locked';
        }
        if (! Hash::check(preg_replace('/\D+/', '', $code) ?? '', (string) $stored['hash'])) {
            $stored['attempts'] = (int) $stored['attempts'] + 1;
            Cache::put($this->codeKey($user), $stored, Carbon::createFromTimestamp((int) $stored['expires_at']));

            return $stored['attempts'] >= 5 ? 'locked' : 'invalid';
        }
        Cache::forget($this->codeKey($user)); // single use

        return 'ok';
    }

    private function codeKey(User $user): string
    {
        return 'login-otp:'.$user->id;
    }

    private function trustKey(User $user, string $token): string
    {
        return 'login-trust:'.$user->id.':'.hash('sha256', $token);
    }
}
