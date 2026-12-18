<?php

use App\Jobs\Intraday\FinalizeIntradaySessionJob;
use App\Jobs\Intraday\InitializeIntradaySessionJob;
use App\Jobs\Intraday\ProcessIntradayCandlesAndStrategiesJob;
use App\Jobs\Intraday\RefreshGrowwTokenJob;
use App\Jobs\Intraday\RunScheduledStockScanJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| StockScanner Automated Intraday & Stock-Selection Schedule (Asia/Kolkata)
|--------------------------------------------------------------------------
| - 09:05: Proactively renew Groww daily Bearer access token (post-06:00 IST expiry)
| - 09:15: Initialize intraday session & sync previous trading day High/Low
| - 09:20: Scheduled Stock-Selection Scan #1 + 09:15-09:20 candle & Strategy 1/2
| - 09:25: Scheduled Stock-Selection Scan #2 + 09:20-09:25 candle & Strategy 1 final + Strategy 2
| - 09:30: Scheduled Stock-Selection Scan #3 (Immutable Snapshot) + 09:25-09:30 candle & start Strategy 3
| - 09:35-10:55: Every 5 minutes process Strategy 2 & Strategy 3 + match against 09:30 snapshot
| - 11:00: Finalize session, process 10:55-11:00 candle, stop new signals
*/

Schedule::call(fn () => RefreshGrowwTokenJob::dispatch())
    ->weekdays()
    ->dailyAt('09:05')
    ->timezone('Asia/Kolkata')
    ->name('groww-refresh-token-0905')
    ->withoutOverlapping();

Schedule::call(fn () => InitializeIntradaySessionJob::dispatch())
    ->weekdays()
    ->dailyAt('09:15')
    ->timezone('Asia/Kolkata')
    ->name('intraday-init-session-0915')
    ->withoutOverlapping();

// Scheduled Stock-Selection Scan #1 (09:20 IST)
Schedule::call(fn () => RunScheduledStockScanJob::dispatch('09:20'))
    ->weekdays()
    ->dailyAt('09:20')
    ->timezone('Asia/Kolkata')
    ->name('stock-selection-scan-0920');

Schedule::call(fn () => ProcessIntradayCandlesAndStrategiesJob::dispatch())
    ->weekdays()
    ->dailyAt('09:20')
    ->timezone('Asia/Kolkata')
    ->name('intraday-candles-strategies-0920');

// Scheduled Stock-Selection Scan #2 (09:25 IST)
Schedule::call(fn () => RunScheduledStockScanJob::dispatch('09:25'))
    ->weekdays()
    ->dailyAt('09:25')
    ->timezone('Asia/Kolkata')
    ->name('stock-selection-scan-0925');

Schedule::call(fn () => ProcessIntradayCandlesAndStrategiesJob::dispatch())
    ->weekdays()
    ->dailyAt('09:25')
    ->timezone('Asia/Kolkata')
    ->name('intraday-candles-strategies-0925');

// Scheduled Stock-Selection Scan #3 (09:30 IST - Immutable Final Snapshot)
Schedule::call(fn () => RunScheduledStockScanJob::dispatch('09:30'))
    ->weekdays()
    ->dailyAt('09:30')
    ->timezone('Asia/Kolkata')
    ->name('stock-selection-scan-0930');

Schedule::call(fn () => ProcessIntradayCandlesAndStrategiesJob::dispatch())
    ->weekdays()
    ->dailyAt('09:30')
    ->timezone('Asia/Kolkata')
    ->name('intraday-candles-strategies-0930');

// 09:35-09:55 IST every 5 minutes
Schedule::call(fn () => ProcessIntradayCandlesAndStrategiesJob::dispatch())
    ->cron('35,40,45,50,55 9 * * 1-5')
    ->timezone('Asia/Kolkata')
    ->name('intraday-candles-strategies-0935-0955');

// 10:00-10:55 IST every 5 minutes
Schedule::call(fn () => ProcessIntradayCandlesAndStrategiesJob::dispatch())
    ->cron('0,5,10,15,20,25,30,35,40,45,50,55 10 * * 1-5')
    ->timezone('Asia/Kolkata')
    ->name('intraday-candles-strategies-1000-1055');

// 11:00 AM IST cutoff: final evaluation and session completion
Schedule::call(fn () => FinalizeIntradaySessionJob::dispatch())
    ->weekdays()
    ->dailyAt('11:00')
    ->timezone('Asia/Kolkata')
    ->name('intraday-finalize-session-1100')
    ->withoutOverlapping();
