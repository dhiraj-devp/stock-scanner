<?php

use App\Http\Controllers\Api\CronScanController;
use Illuminate\Support\Facades\Route;

Route::post('/cron/stock-scanner', [CronScanController::class, 'handle']);
