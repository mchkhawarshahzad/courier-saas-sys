<?php

use App\Core\Health\HealthController;
use App\Core\Health\QueueHeartbeat;
use App\Modules\Platform\SupportAccess;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Invoices and payments first, so that nobody loses access while their payment is on its way.
Schedule::command('billing:run')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('subscriptions:advance')->hourly()->withoutOverlapping()->onOneServer();
Schedule::call(fn () => app(TenantContext::class)->runAsPlatform(fn () => app(SupportAccess::class)->expireStale()))
    ->everyFiveMinutes()->name('support-access:expire')->onOneServer();
Schedule::command('billing:costs')->dailyAt('01:20')->withoutOverlapping()->onOneServer();
Schedule::command('usage:record')->hourlyAt(20)->withoutOverlapping()->onOneServer();
// Before the nightly backup, so what was erased is not kept by it for longer than needed.
Schedule::command('data:prune')->dailyAt('01:40')->withoutOverlapping()->onOneServer();
Schedule::command('backup:run')->dailyAt('02:10')->withoutOverlapping(600)->onOneServer();
Schedule::command('backup:check')->weeklyOn(0, '04:30')->withoutOverlapping(600)->onOneServer();
Schedule::command('system:watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('domains:check')->dailyAt('03:40')->withoutOverlapping()->onOneServer();
// Hourly, because midnight comes at another time in every company's time zone.
Schedule::command('finance:invoice')->hourlyAt(10)->withoutOverlapping()->onOneServer();
Schedule::command('exports:prune')->hourly()->onOneServer();
Schedule::command('rider-app:prune')->dailyAt('02:20')->withoutOverlapping()->onOneServer();
Schedule::command('messages:sweep')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('messages:prune')->dailyAt('02:50')->withoutOverlapping()->onOneServer();
Schedule::command('shops:poll')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('carriers:track')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('routes:watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('sla:watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('tickets:watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('shops:prune')->dailyAt('03:00')->withoutOverlapping()->onOneServer();
Schedule::command('api:prune')->dailyAt('02:40')->withoutOverlapping()->onOneServer();
Schedule::command('queue:prune-failed --hours=720')->daily()->onOneServer();
Schedule::call(function () {
    Cache::put(HealthController::SCHEDULER_KEY, now()->timestamp, 3600);
    QueueHeartbeat::dispatch();
})->everyMinute()->name('health:heartbeat');
