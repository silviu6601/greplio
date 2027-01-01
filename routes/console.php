<?php

use App\Models\ProviderPurchase;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Schedule::command('app:generate-sitemap')->everyOddHour();

Schedule::command('app:metrics-beat')->dailyAt('00:01');

Schedule::command('dataforseo:spend')->hourly();

Schedule::command('app:local-subscription-expiring-soon-reminder')->dailyAt('00:01');

Schedule::command('app:cleanup-local-subscription-statuses')->hourly();

Schedule::command('app:sync-seat-based-subscription-quantities')->hourly();

Schedule::command('ai-brain:dispatch-research')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('business-manager:dispatch-assessments')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('business-manager:send-request-reminders')
    ->everySixHours()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('business-twin:dispatch-daily')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('greplio:start-connected-analyses')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => ProviderPurchase::expireEnvelopes())->daily()->name('business-twin:expire-raw')->onOneServer();

Schedule::command('profile-optimization:purge-expired')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('profile-optimization:dispatch-audits')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('prospect-intelligence:purge')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('free-audit:cleanup')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('profile-guard:dispatch-scans')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('reviews:sync-pending-imports')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

if (filled(config('continuous_intelligence.qa.cron'))) {
    // Development only: the command finds no location anywhere else.
    Schedule::command('greplio:dispatch-weekly-cycles --qa')->cron(config('continuous_intelligence.qa.cron'));
}

Schedule::command('greplio:dispatch-weekly-cycles')
    ->weeklyOn(1, '08:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('greplio:dispatch-weekly-post-drafts')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

if (config('profile_audit.development_tier') === 'development') {
    Schedule::command('greplio:provision-weekly-post-qa --owner-email=team@greplio.com')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
    Schedule::command('greplio:queue-weekly-post-qa')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
    // Isolated fictional DEV businesses. The command is empty in every other deployment.
    Schedule::command('greplio:dispatch-weekly-post-drafts --qa')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
}

// Free reads of tasks already bought; no new paid collection is scheduled.
Schedule::command('business-twin:reconcile')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Free reads of paid tasks that completed after their synchronous wait ended.
Schedule::command('dataforseo:recover-tasks')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Schedule::command('maintenance:monitor-tmp-space')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
