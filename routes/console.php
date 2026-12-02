<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule the SMM Sync Command to run daily at midnight
Schedule::command('smm:sync-services')->dailyAt('00:00')->withoutOverlapping();

// Schedule the Order Status Check to run every 5 minutes
Schedule::command('smm:check-orders')->everyFiveMinutes()->withoutOverlapping();

// Schedule background check for abandoned virtual number orders every minute
Schedule::command('vn:check-expired')->everyMinute()->withoutOverlapping();

// Schedule SMSPool balance check every hour
Schedule::command('smspool:check-balance')->hourly()->withoutOverlapping();

// Schedule SMSPool price update every 5 minutes
Schedule::command('smspool:update-prices')->everyFiveMinutes()->withoutOverlapping();

// Refresh Fadded Logs Marketplace products, prices, and stock every 20 seconds.
Schedule::command('fadded:sync')
    ->everyTwentySeconds()
    ->withoutOverlapping()
    ->when(fn () => app(\App\Services\FaddedApi::class)->isConfigured());

// Refresh Rakib Socials Logs Marketplace categories, prices, and stock every 20 seconds.
// The scheduler's overlap lock prevents a new sync while the previous sync is still running.
Schedule::command('rakibsocials:sync')
    ->everyTwentySeconds()
    ->withoutOverlapping()
    ->when(fn () => app(\App\Services\RakibSocialsApi::class)->isConfigured());

// Schedule AI Tools product synchronization every 10 seconds
Schedule::command('ai-tools:sync-products --force')->everyTenSeconds()->withoutOverlapping();

// Poll stale AI Tools orders directly from the scheduler as a fallback to queued jobs.
// This keeps automatic fulfillment progressing even when delayed queue jobs are missed.
Schedule::command('ai-tools:poll-stale-orders')->everyMinute()->withoutOverlapping();

// Schedule background queue worker to process delayed jobs (like delayed welcome emails)
Schedule::command('queue:work --stop-when-empty --tries=3')->everyMinute()->withoutOverlapping();


