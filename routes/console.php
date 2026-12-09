<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('engage:partitions')->dailyAt('01:00')->onOneServer()->withoutOverlapping();
Schedule::command('engage:subscriptions:expire-trials')->everyFifteenMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('queue:prune-failed --hours=336')->daily()->onOneServer();
// Behind Stripe's webhooks: ended or unpaid subscriptions always fall back to the Free plan.
Schedule::command('engage:coexistence:import')->everyMinute()->onOneServer()->withoutOverlapping();
// Fallback for when Meta sends no webhook: a disconnection at Meta shows here within two minutes.
// (With a webhook it is seconds.) Costs two small API calls per connected account per run.
Schedule::command('engage:whatsapp:verify-access')->everyFifteenMinutes()->onOneServer()->withoutOverlapping();
// Connect own number (Super Admin): tokens, webhook subscriptions, quality and blue tick, once a day.
Schedule::command('engage:own-numbers:check')->dailyAt('06:20')->onOneServer()->withoutOverlapping();
Schedule::command('engage:coexistence:watch')->everyTenMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('engage:billing:reconcile')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('engage:retention:apply')->dailyAt('02:30')->onOneServer()->withoutOverlapping();
Schedule::command('engage:workspace-deletions')->hourly()->onOneServer()->withoutOverlapping();
// Replies stuck in sending after a worker restart: queued again, or failed with Retry after 6 hours.
Schedule::command('engage:messages:requeue-stuck')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('engage:presence:sweep')->everyMinute()->onOneServer()->withoutOverlapping();
Schedule::command('engage:inbox:release-held')->everyMinute()->onOneServer()->withoutOverlapping();
Schedule::command('engage:followups:remind')->everyMinute()->onOneServer()->withoutOverlapping();
Schedule::command('engage:inbox:wake-snoozed')->everyMinute()->onOneServer()->withoutOverlapping();
// Safety net behind the follow-up rules: every waiting chat has the alerts of its current wait.
Schedule::command('engage:followups:sweep')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
// Monday morning (Dubai): last week's missed-leads report to each workspace's Owners (3.3, A3).
Schedule::command('engage:reports:missed-leads')->weeklyOn(1, '04:37')->onOneServer()->withoutOverlapping();
Schedule::command('engage:campaigns:dispatch')->everyMinute()->onOneServer()->withoutOverlapping();
// Safety net behind the template webhooks (statuses, edits and deletions made on Meta).
Schedule::command('engage:templates:sync')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
// Safety net behind the limit webhooks: Meta's daily messaging limit of every number, re-read hourly.
Schedule::command('engage:whatsapp:refresh-limits')->hourly()->onOneServer()->withoutOverlapping();
// Marketing Messages API: status safety net behind the webhook, and asks eligible businesses to accept the terms.
Schedule::command('engage:mm:sync')->hourlyAt(20)->onOneServer()->withoutOverlapping();
Schedule::command('engage:webhooks:prune')->dailyAt('02:30')->onOneServer()->withoutOverlapping();
// Integrations: abandoned-checkout reminders go out when their waiting time has passed.
Schedule::command('engage:integrations:run')->everyMinute()->onOneServer()->withoutOverlapping();
// Chatbots: reminders to customers who stopped answering, abandonment, and Delay blocks.
Schedule::command('engage:chatbots:tick')->everyMinute()->onOneServer()->withoutOverlapping();
// Growth Hub (CN-01): internal alert when a workspace passes 100k accepted taps in a month.
Schedule::command('engage:growth:usage-alerts')->hourlyAt(40)->onOneServer()->withoutOverlapping();
// Analytics → Marketing: recent days every 5 minutes, the 30-day qualification window nightly.
Schedule::command('engage:growth:marketing-refresh --days=2')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('engage:growth:marketing-refresh --days=31')->dailyAt('03:10')->onOneServer()->withoutOverlapping();
// Growth Hub websites: pending codes, expired taps, daily totals, retention and alerts.
Schedule::command('engage:growth:website-maintenance')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

// Conversions to Meta: send waiting conversion events (maintenance queue, per WhatsApp account).
Schedule::command('engage:conversions:send')->everyMinute()->onOneServer()->withoutOverlapping();
// Conversions to Meta: Sentry alert below a 90% success rate or when events wait more than 24 hours.
Schedule::command('engage:conversions:monitor')->everyFifteenMinutes()->onOneServer()->withoutOverlapping();
