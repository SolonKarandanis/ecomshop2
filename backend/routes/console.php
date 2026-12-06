<?php

use App\Providers\PrometheusServiceProvider;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Records that the hPanel cron reached the scheduler, so Prometheus can alert
// when it stops (the scheduler_last_run_timestamp_seconds gauge). Registered
// before the worker, which can hold the minute for up to 55 seconds.
Schedule::call(fn () => Cache::forever(PrometheusServiceProvider::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp()))
    ->name('prometheus-scheduler-heartbeat')
    ->everyMinute();

// Hostinger keeps no long-running processes alive, so instead of a permanent
// `queue:work`, an hPanel cron runs `schedule:run` every minute and this starts
// a worker that drains the queue (queued mail and Notifications) and exits (#16).
// A failed job waits 1 minute, then 5, before its next try, so a mail server
// that's down isn't hit three times in a row while other jobs wait behind it.
// The overlap lock expires after 5 minutes rather than the default 24 hours: a
// worker killed outright (SIGKILL, OOM) can't release it, and until it expires
// no worker starts. A real run is at most about 2 minutes (55s plus one job).
Schedule::command('queue:work --stop-when-empty --tries=3 --backoff=60,300 --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(5);

// Deletes database sessions older than session.lifetime (Laravel 13.39+). This
// replaces the per-request lottery, which is turned off in config/session.php.
// Hourly suits the default 120-minute lifetime.
Schedule::command('session:garbage-collect')->hourly();
