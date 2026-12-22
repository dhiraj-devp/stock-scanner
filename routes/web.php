<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\IntradayController;
use App\Http\Controllers\LogViewerController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TempGrowwPreviousDaySyncController;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Support\Facades\Route;

// Authentication routes
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.post');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Protected Admin routes
Route::middleware(['auth', EnsureAdmin::class])->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'));
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Resumable & Chunked Scan Endpoints
    Route::post('/scan/start', [DashboardController::class, 'startScan'])->name('scan.start');
    Route::post('/scan/{scan}/process-next', [DashboardController::class, 'processNext'])->name('scan.process_next');
    Route::get('/scan/{scan}/status', [DashboardController::class, 'scanStatus'])->name('scan.status');
    Route::post('/scan/{scan}/retry', [DashboardController::class, 'retryScan'])->name('scan.retry');
    Route::post('/scan/run', [DashboardController::class, 'runScan'])->name('scan.run');
    Route::get('/scan/{id}', [DashboardController::class, 'showScan'])->name('scan.show');

    // Live Scanner Logging and Debugging Console
    Route::get('/logs', [LogViewerController::class, 'index'])->name('logs.index');
    Route::get('/logs/data', [LogViewerController::class, 'data'])->name('logs.data');
    Route::delete('/logs/clear', [LogViewerController::class, 'clear'])->name('logs.clear');
    Route::get('/logs/download/{type}', [LogViewerController::class, 'download'])->name('logs.download');

    // Historical Scans
    Route::get('/history', [HistoryController::class, 'index'])->name('history');

    // Intraday Signal Strategies & Matching
    Route::get('/intraday', [IntradayController::class, 'index'])->name('intraday.index');
    Route::get('/intraday/status', [IntradayController::class, 'status'])->name('intraday.status');

    // Temporary Groww Previous-Day Data Sync (Admin Only)
    Route::post('/intraday/temp-groww-sync/start', [TempGrowwPreviousDaySyncController::class, 'start'])->name('intraday.temp_groww_sync.start');
    Route::get('/intraday/temp-groww-sync/status', [TempGrowwPreviousDaySyncController::class, 'status'])->name('intraday.temp_groww_sync.status');

    // Integration Settings & Diagnostics
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/groww/credentials', [SettingsController::class, 'saveGrowwCredentials'])->name('settings.groww_credentials');
    Route::post('/settings/groww/generate-token', [SettingsController::class, 'generateGrowwToken'])->name('settings.groww_generate_token');
    Route::post('/settings/test-groww', [SettingsController::class, 'testGrowwConnection'])->name('settings.test_groww');
    Route::post('/settings/sync-instruments', [SettingsController::class, 'syncInstrumentMaster'])->name('settings.sync_instruments');
    Route::post('/settings/sectors/auto-discover', [SettingsController::class, 'autoDiscoverSectors'])->name('settings.sectors.auto_discover');
    Route::post('/settings/sectors/verify-all', [SettingsController::class, 'verifyAllSectors'])->name('settings.sectors.verify_all');
    Route::post('/settings/sectors/{sector}/verify', [SettingsController::class, 'verifySector'])->name('settings.sectors.verify');
    Route::post('/settings/upload-nifty50', [SettingsController::class, 'uploadNifty50'])->name('settings.upload_nifty50');
    Route::post('/settings/holidays', [SettingsController::class, 'addHoliday'])->name('settings.holidays.add');
    Route::delete('/settings/holidays/{id}', [SettingsController::class, 'deleteHoliday'])->name('settings.holidays.delete');
});

// Temporary Groww Previous-Day Data Sync Cron Endpoint
Route::get('/internal/cron/groww-previous-day-sync', [TempGrowwPreviousDaySyncController::class, 'cronTrigger'])
    ->middleware('throttle:temp-groww-sync-cron')
    ->name('cron.temp_groww_prev_day_sync');
