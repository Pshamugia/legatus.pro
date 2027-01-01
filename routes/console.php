<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Full-site knowledge refresh remains manual. Refresh one due catalog,
// language or category index per tick so new products enter rotation.
Schedule::command('legatus:sync-knowledge --auto-social-sources')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('legatus:purge-expired-data')->dailyAt('03:45')->withoutOverlapping();
Schedule::command('legatus:order-intake --dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('legatus:sync-gmail')->everyMinute()->withoutOverlapping();
Schedule::command('legatus:expire-reservations')->everyMinute()->withoutOverlapping();
// The catalog is an authoritative discovery snapshot. Price and stock are checked
// live per customer question, so an hourly refresh avoids hammering shared stores.
Schedule::command('legatus:sync-commerce')->hourly()->withoutOverlapping();
Schedule::command('legatus:dispatch-channel-outbox')->everyMinute()->withoutOverlapping();
Schedule::command('legatus:dispatch-social-posts')->everyMinute()->withoutOverlapping(10);
Schedule::command('legatus:dispatch-writer-anniversaries')->everyMinute()->withoutOverlapping(10);
Schedule::command('legatus:dispatch-ai-reels')->everyMinute()->withoutOverlapping(10);
// Webhooks remain the real-time path. This lightweight reconciliation closes
// delivery gaps caused by Meta development mode, routing changes, or outages.
Schedule::command('legatus:reconcile-meta-inbox')->everyMinute()->withoutOverlapping();

// Rebuild legacy category mappings one at a time. This keeps tenant taxonomy
// indexes moving without creating a burst of crawlers on shared hosting.
Schedule::command('legatus:rebuild-category-indexes')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('legatus:resume-knowledge')->everyFiveMinutes()->withoutOverlapping(10);

// This is a transaction-rolled-back synthetic check: it sends nothing to a
// customer and makes no provider call, but proves the shared reply contract and
// the controlled recommendation flow are still healthy in production.
Schedule::command('legatus:reliability-check')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('legatus:reliability-check --live')->dailyAt('08:10')->withoutOverlapping(60);
Schedule::command('legatus:record-scheduler-heartbeat')->everyMinute()->withoutOverlapping(5);
Schedule::command('legatus:monitor-platform-health')->everyFiveMinutes()->withoutOverlapping(10);

// Shared-hosting production does not necessarily provide Supervisor. Run a
// short-lived worker from the platform scheduler so every tenant's one-click
// sync continues after the browser request ends. The scheduler is configured
// once by the Legatus operator; individual businesses never use a terminal.
Schedule::command('queue:work database --queue=channels,default --stop-when-empty --max-time=50 --timeout=3600 --tries=3 --memory=128')
    ->everyMinute()
    // Shared hosts commonly disable the shell primitives Laravel uses for
    // runInBackground(). Cron already provides the outer process, so execute
    // the bounded worker directly and use the scheduler lock for overlap.
    ->withoutOverlapping(10);
Schedule::command('queue:work database --queue=knowledge --stop-when-empty --max-jobs=1 --max-time=150 --timeout=150 --tries=1 --memory=128')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);
