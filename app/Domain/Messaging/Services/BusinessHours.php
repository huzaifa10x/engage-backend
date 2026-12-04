<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Opening hours (WhatsApp Engagement Plan v4 §III.1): weekly hours per workspace, optionally
 * different hours per WhatsApp number, weekend days by switching days off (Saturday–Sunday,
 * Friday only, Friday–Saturday…), and a list of holiday dates (Eid, National Day). Time zone: the
 * workspace's, Asia/Dubai when none is set.
 *
 * Business hours switched off = always open (nothing is "after hours"), and response times are
 * then measured in plain time.
 */
final class BusinessHours
{
    public const DEFAULT_TIMEZONE = 'Asia/Dubai';

    private const SCAN_DAYS = 21;

    public static function timezone(?Tenant $tenant): string
    {
        $tz = $tenant?->timezone;

        return is_string($tz) && $tz !== '' ? $tz : self::DEFAULT_TIMEZONE;
    }

    /**
     * The week for a number: its own hours when set, otherwise the workspace's.
     *
     * @return array<string, array{open: bool, from: string, to: string, from2: ?string, to2: ?string}>
     */
    public static function week(?Tenant $tenant, ?string $numberId = null): array
    {
        $settings = InboxTools::settings($tenant);
        if ($numberId !== null && isset($settings['number_hours'][$numberId])) {
            return $settings['number_hours'][$numberId];
        }

        return $settings['business_hours']['days'];
    }

    public static function enabled(?Tenant $tenant): bool
    {
        return InboxTools::settings($tenant)['business_hours']['enabled'];
    }

    /**
     * The holiday or special hours that cover this date (local), if any.
     *
     * @return array{date: string, from: string, to: string, name: string, closed: bool, open_from: ?string, open_to: ?string}|null
     */
    public static function special(?Tenant $tenant, string $date): ?array
    {
        foreach (InboxTools::settings($tenant)['holidays'] as $h) {
            if ($date >= $h['from'] && $date <= $h['to']) {
                return $h;
            }
        }

        return null;
    }

    public static function isOpen(?Tenant $tenant, ?string $numberId = null, ?Carbon $at = null): bool
    {
        if (! self::enabled($tenant)) {
            return true;
        }
        $local = ($at ?? now())->copy()->setTimezone(self::timezone($tenant));
        foreach (self::spans($tenant, $numberId, $local) as [$from, $to]) {
            if ($local->gte($from) && $local->lt($to)) {
                return true;
            }
        }

        return false;
    }

    /** The next time the team is open (now when open); null when hours are off or no day is open. */
    public static function nextOpen(?Tenant $tenant, ?string $numberId = null, ?Carbon $at = null): ?Carbon
    {
        if (! self::enabled($tenant)) {
            return null;
        }
        $local = ($at ?? now())->copy()->setTimezone(self::timezone($tenant));
        for ($i = 0; $i < self::SCAN_DAYS; $i++) {
            $day = $local->copy()->startOfDay()->addDays($i);
            foreach (self::spans($tenant, $numberId, $day) as [$from, $to]) {
                if ($local->lt($to)) {
                    return $local->gte($from) ? $local : $from;
                }
            }
        }

        return null;
    }

    /** "today at 09:00", "tomorrow at 09:00", "on Friday 4 Dec at 09:00": for the away message ({opens_at}). */
    public static function nextOpenLabel(?Tenant $tenant, ?string $numberId = null, ?Carbon $at = null): string
    {
        $next = self::nextOpen($tenant, $numberId, $at);
        if ($next === null) {
            return 'soon';
        }
        $now = ($at ?? now())->copy()->setTimezone(self::timezone($tenant));
        $days = (int) $now->copy()->startOfDay()->diffInDays($next->copy()->startOfDay());
        $time = $next->format('H:i');

        // "tomorrow at 09:00", "on Friday 4 Dec at 09:00" (handoff II.5).
        return match (true) {
            $days === 0 => "today at {$time}",
            $days === 1 => "tomorrow at {$time}",
            default => 'on '.$next->format('l j M')." at {$time}",
        };
    }

    /**
     * Seconds between two moments that fall inside opening hours (holidays and closed days excluded).
     * Plain seconds when business hours are off.
     */
    public static function seconds(?Tenant $tenant, ?string $numberId, Carbon $from, Carbon $to): int
    {
        if ($to->lte($from)) {
            return 0;
        }
        if (! self::enabled($tenant)) {
            return (int) $from->diffInSeconds($to, true);
        }
        $tz = self::timezone($tenant);
        $a = $from->copy()->setTimezone($tz);
        $b = $to->copy()->setTimezone($tz);
        $total = 0;
        for ($day = $a->copy()->startOfDay(), $i = 0; $day->lte($b) && $i < 400; $day->addDay(), $i++) {
            foreach (self::spans($tenant, $numberId, $day) as [$from, $to]) {
                $start = $from->max($a);
                $end = $to->min($b);
                if ($end->gt($start)) {
                    $total += (int) $start->diffInSeconds($end, true);
                }
            }
        }

        return $total;
    }

    /**
     * The moment $seconds of opening time have passed after $from (e.g. "10 minutes in business
     * hours"). Plain time when business hours are off.
     */
    public static function addSeconds(?Tenant $tenant, ?string $numberId, Carbon $from, int $seconds): Carbon
    {
        if (! self::enabled($tenant)) {
            return $from->copy()->addSeconds($seconds);
        }
        $tz = self::timezone($tenant);
        $cursor = $from->copy()->setTimezone($tz);
        $left = $seconds;
        for ($i = 0; $i < 400; $i++) {
            foreach (self::spans($tenant, $numberId, $cursor->copy()->startOfDay()) as [$from, $to]) {
                if ($cursor->gte($to)) {
                    continue;
                }
                $start = $cursor->max($from);
                $room = (int) $start->diffInSeconds($to, true);
                if ($room >= $left) {
                    return $start->copy()->addSeconds($left)->utc();
                }
                $left -= $room;
                $cursor = $to->copy();
            }
            $cursor = $cursor->copy()->startOfDay()->addDay();
        }

        return $from->copy()->addSeconds($seconds);
    }

    /**
     * That day's opening ranges in local time, in order: none when closed all day (day off, holiday),
     * one, or two with a break (split shifts). Special hours replace the week on their dates.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public static function spans(?Tenant $tenant, ?string $numberId, Carbon $local): array
    {
        $at = fn (string $hm) => $local->copy()->setTime(...array_map('intval', explode(':', $hm)));
        $special = self::special($tenant, $local->toDateString());
        if ($special !== null) {
            return $special['closed'] || $special['open_from'] === null || $special['open_to'] === null || $special['open_from'] >= $special['open_to']
                ? [] : [[$at($special['open_from']), $at($special['open_to'])]];
        }
        $d = self::week($tenant, $numberId)[InboxTools::DAYS[$local->dayOfWeekIso - 1]] ?? null;
        if ($d === null || ! $d['open'] || $d['from'] >= $d['to']) {
            return [];
        }
        $out = [[$at($d['from']), $at($d['to'])]];
        if (($d['from2'] ?? null) !== null && ($d['to2'] ?? null) !== null && $d['from2'] >= $d['to'] && $d['from2'] < $d['to2']) {
            $out[] = [$at($d['from2']), $at($d['to2'])];
        }

        return $out;
    }

    /** "09:00–13:00, 16:00–21:00" style summary of the week, for {hours} in the away message. */
    public static function hoursLine(?Tenant $tenant, ?string $numberId = null): string
    {
        $week = self::week($tenant, $numberId);
        $label = fn (array $d) => ! $d['open'] ? 'closed' : $d['from'].'–'.$d['to'].(($d['from2'] ?? null) !== null && ($d['to2'] ?? null) !== null ? ', '.$d['from2'].'–'.$d['to2'] : '');
        $names = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];
        $groups = [];
        foreach (InboxTools::DAYS as $day) {
            $l = $label($week[$day]);
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['label'] === $l) {
                $groups[$last]['to'] = $day;
            } else {
                $groups[] = ['from' => $day, 'to' => $day, 'label' => $l];
            }
        }

        $line = implode(', ', array_map(fn ($g) => ($g['from'] === $g['to'] ? $names[$g['from']] : $names[$g['from']].'–'.$names[$g['to']]).' '.$g['label'], $groups));

        // The same hours all week read "every day, 09:00–21:00" (prototype).
        return preg_match('/^Mon–Sun (.+)$/u', $line, $m) === 1 ? 'every day, '.$m[1] : $line;
    }

    /**
     * The /hours saved reply (handoff II): generated from the settings, so it can't contradict them.
     * "We are open every day, 09:00–21:00 (UAE time)." or "We are open Mon–Fri 09:00–18:00, Sat–Sun closed (UAE time)."
     */
    public static function savedReply(?Tenant $tenant): string
    {
        $line = self::hoursLine($tenant);
        $tz = (string) ($tenant !== null ? $tenant->timezone : 'Asia/Dubai');
        $zone = $tz === 'Asia/Dubai' || $tz === '' ? 'UAE time' : str_replace('_', ' ', $tz);

        return "We are open {$line} ({$zone}).";
    }
}
