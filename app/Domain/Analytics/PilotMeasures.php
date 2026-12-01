<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Domain\Messaging\Services\ReplyState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The pilot measures (Inbox and CRM handoff XII.5), for one workspace and a period. Log a baseline
 * week before switching the features on, then compare weeks 3–4 of the pilot with it.
 *
 *  - first_reply_median_minutes: median first reply time, business hours only;
 *  - answered_in_window: share of Needs reply chats answered before the 24-hour window closed;
 *  - deals_on_sales_chats: share of new customer enquiries a teammate turned into a deal (set a stage,
 *    a name or a value) within 24 hours;
 *  - follow_ups_on_time: share of follow-ups due in the period that were completed by their due time;
 *  - after_hours_handled: share of after-hours chats answered within 1 hour of opening;
 *  - still_used: agents who opened the CRM panel or deal drawer on most of the days they replied.
 *
 * Runs in the workspace's context.
 */
final class PilotMeasures
{
    /** @return array<string, mixed> */
    public function for(Carbon $from, Carbon $to): array
    {
        $first = DB::table('inbox_response_times')->where('kind', 'first_response')->whereBetween('started_at', [$from, $to]);
        $times = (clone $first)->pluck('business_seconds')->map(fn ($s) => (int) $s)->sort()->values();
        $median = $times->isEmpty() ? null : round(($times->count() % 2 ? $times[intdiv($times->count(), 2)] : ($times[$times->count() / 2 - 1] + $times[$times->count() / 2]) / 2) / 60, 1);

        $answered = (clone $first)->get(['started_at', 'ended_at']);
        $inWindow = $answered->filter(fn ($r) => Carbon::parse($r->ended_at)->lte(Carbon::parse($r->started_at)->addDay()))->count();
        // Still waiting more than 24 hours: missed the window without a reply.
        $missed = DB::table('conversations')->where('reply_state', ReplyState::NEEDS_REPLY)->whereBetween('needs_reply_since', [$from, $to])
            ->where('needs_reply_since', '<', now()->subDay())->count();

        $enquiries = DB::table('enquiries')->where('started_by', 'customer')->whereBetween('started_at', [$from, $to])->get(['id', 'started_at', 'details_updated_at']);
        $withDeal = $enquiries->filter(function ($e) {
            $deadline = Carbon::parse($e->started_at)->addDay();
            if ($e->details_updated_at !== null && Carbon::parse($e->details_updated_at)->lte($deadline)) {
                return true;
            }

            return DB::table('contact_stage_events')->where('enquiry_id', $e->id)->where('source', 'user')->where('changed_at', '<=', $deadline)->exists();
        })->count();

        $steps = DB::table('next_steps')->whereNull('cancelled_at')->whereBetween('due_at', [$from, $to])->where('due_at', '<=', now())->get(['due_at', 'done_at']);
        $onTime = $steps->filter(fn ($s) => $s->done_at !== null && Carbon::parse($s->done_at)->lte(Carbon::parse($s->due_at)))->count();

        $afterHours = (clone $first)->where('after_hours', true)->get(['business_seconds']);
        $afterHoursFast = $afterHours->filter(fn ($r) => (int) $r->business_seconds <= 3600)->count();

        // Days each agent replied (their working days) and days they opened the panel or drawer.
        $replied = DB::table('messages')->where('origin', 'agent')->whereNotNull('sent_by_membership_id')->whereBetween('created_at', [$from, $to])
            ->selectRaw("sent_by_membership_id AS m, count(DISTINCT (created_at AT TIME ZONE 'Asia/Dubai')::date) AS days")->groupBy('sent_by_membership_id')->pluck('days', 'm');
        $used = DB::table('crm_usage_days')->whereBetween('day', [$from->copy()->setTimezone('Asia/Dubai')->toDateString(), $to->copy()->setTimezone('Asia/Dubai')->toDateString()])
            ->selectRaw('membership_id AS m, count(DISTINCT day) AS days')->groupBy('membership_id')->pluck('days', 'm');
        $stillUsing = collect($replied)->filter(fn ($days, $m) => (int) $days > 0 && (int) ($used[$m] ?? 0) * 2 > (int) $days)->count();

        $share = fn (int $part, int $whole) => $whole === 0 ? null : round($part * 100 / $whole, 1);

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'first_reply_median_minutes' => $median,
            'first_replies' => $times->count(),
            'answered_in_window' => $share($inWindow, $answered->count() + $missed),
            'deals_on_sales_chats' => $share($withDeal, $enquiries->count()),
            'new_enquiries' => $enquiries->count(),
            'follow_ups_on_time' => $share($onTime, $steps->count()),
            'follow_ups_due' => $steps->count(),
            'after_hours_handled' => $share($afterHoursFast, $afterHours->count()),
            'after_hours_chats' => $afterHours->count(),
            'still_used' => ['agents' => $stillUsing, 'of' => count($replied)],
        ];
    }
}
