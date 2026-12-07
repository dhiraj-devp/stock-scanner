<?php

namespace App\Console\Commands;

use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\Sector;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\MarketData\GrowwMarketDataProvider;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScannerDiagnose extends Command
{
    protected $signature = 'scanner:diagnose {--probe : Execute a live Groww API quote probe}';
    protected $description = 'Perform comprehensive system, database, and Groww API diagnostics';

    public function handle(GrowwMarketDataProvider $provider): int
    {
        $this->info("=======================================================");
        $this->info("       INDIAN STOCK SCANNER - SYSTEM DIAGNOSTICS       ");
        $this->info("=======================================================");
        $this->newLine();

        // 1. PHP Runtime
        $this->line("<comment>[1] PHP Runtime & Environment</comment>");
        $this->table(['Setting', 'Value'], [
            ['PHP Version', PHP_VERSION],
            ['OS', PHP_OS . ' (' . php_uname('s') . ')'],
            ['Max Execution Time', ini_get('max_execution_time') . 's'],
            ['Memory Limit', ini_get('memory_limit')],
            ['cURL Extension', extension_loaded('curl') ? 'Installed (' . (curl_version()['version'] ?? '') . ')' : 'MISSING'],
            ['OpenSSL Extension', extension_loaded('openssl') ? 'Installed (' . OPENSSL_VERSION_TEXT . ')' : 'MISSING'],
            ['Timezone Config', config('app.timezone') . ' (IST: ' . Carbon::now('Asia/Kolkata')->format('Y-m-d H:i:s') . ')'],
        ]);
        $this->newLine();

        // 2. Database & Universes
        $this->line("<comment>[2] Database & Universes Status</comment>");
        try {
            $dbVersion = DB::select('select version() as v')[0]->v ?? 'Unknown';
            $dbName = DB::connection()->getDatabaseName();
            $stocksCount = Stock::count();
            $nifty50Count = MarketUniverse::where('universe_type', 'NIFTY50')->count();
            $fnoCount = MarketUniverse::where('universe_type', 'FNO')->count();
            $sectorsCount = Sector::where('is_enabled', true)->count();
            $instrumentsCount = MarketInstrument::count();
            $fnoInstrumentsCount = MarketInstrument::where('segment', 'FNO')->count();

            $this->table(['Entity / Metric', 'Count / Value'], [
                ['Database Server', $dbVersion . ' (' . $dbName . ')'],
                ['Total Stocks in DB', $stocksCount],
                ['Nifty 50 Constituents', $nifty50Count . ($nifty50Count >= 50 ? ' (OK)' : ' (WARN: Need at least 50)')],
                ['F&O Equity Underlyings', $fnoCount . ($fnoCount > 0 ? ' (OK)' : ' (WARN: Empty)')],
                ['Active Sector Groups', $sectorsCount . ($sectorsCount === 13 ? ' (OK: 13 Groups)' : ' (WARN)')],
                ['Total Groww Instruments', $instrumentsCount],
                ['F&O Derivative Instruments', $fnoInstrumentsCount],
            ]);
        } catch (\Throwable $e) {
            $this->error("Database connection error: " . $e->getMessage());
        }
        $this->newLine();

        // 3. Groww API Integration
        $this->line("<comment>[3] Groww Trading API Credentials & Rate Limits</comment>");
        $hasKey = !empty(ScanSetting::getEncrypted('groww_api_key'));
        $hasSecret = !empty(ScanSetting::getEncrypted('groww_api_secret'));
        $hasToken = !empty(ScanSetting::getEncrypted('groww_access_token'));
        $lastTokenUpdate = ScanSetting::get('groww_last_token_update', 'Never');
        $lastSync = ScanSetting::get('groww_last_master_sync', 'Never');
        $rateLimitSec = ScanSetting::get('groww_api_rate_limit_per_sec', 10);
        $rateLimitMin = ScanSetting::get('groww_api_rate_limit_per_min', 300);

        $tokenStatus = $provider->checkTokenStatus();

        $this->table(['Parameter', 'Status / Value'], [
            ['Groww API Key (Encrypted)', $hasKey ? 'Configured (AES-256)' : 'Missing'],
            ['Groww Secret Token (Encrypted)', $hasSecret ? 'Configured (AES-256)' : 'Missing'],
            ['Groww Access Token (Encrypted)', $hasToken ? 'Configured (AES-256)' : 'Missing'],
            ['Token Validity Window', $tokenStatus['valid'] ? '<info>VALID</info>' : '<error>' . $tokenStatus['status'] . '</error> (' . $tokenStatus['message'] . ')'],
            ['Last Token Update', $lastTokenUpdate],
            ['Rate Limits Configured', "{$rateLimitSec} req/sec | {$rateLimitMin} req/min"],
            ['Last Instrument Master Sync', $lastSync],
        ]);
        $this->newLine();

        // 4. Live Groww Probe (Optional or if requested)
        if ($this->option('probe')) {
            $this->line("<comment>[4] Live Groww Connection Probe</comment>");
            $this->info("Sending live quote probe to Groww API (NSE CASH: RELIANCE)...");
            $probeRes = $provider->testConnection();
            if ($probeRes['success']) {
                $sample = $probeRes['sample'] ?? [];
                $this->info("Probe SUCCESS! HTTP 200 OK.");
                $this->line("Symbol: " . ($sample['symbol'] ?? 'RELIANCE'));
                $this->line("LTP: ₹" . ($sample['last_price'] ?? 'N/A'));
                $this->line("Day Change %: " . ($sample['day_change_perc'] ?? 'N/A') . '%');
            } else {
                $this->error("Probe FAILED! Status: " . $probeRes['status']);
                $this->line("Message: " . $probeRes['message']);
            }
            $this->newLine();
        }

        // 5. Active Scan Locks & State
        $this->line("<comment>[5] Active Scan Locks & Recent Session</comment>");
        $activeLock = ScanLock::where('lock_key', 'stock_scanner_scan')
            ->where('expires_at', '>', Carbon::now('Asia/Kolkata'))
            ->first();

        $latestScan = StockScan::latest('id')->first();

        $this->table(['Item', 'Value'], [
            ['Scan Lock Status', $activeLock ? "<error>LOCKED by {$activeLock->acquired_by} (Expires: {$activeLock->expires_at})</error>" : '<info>UNLOCKED</info> (Ready for scan)'],
            ['Latest Scan ID', $latestScan ? "#{$latestScan->id} [{$latestScan->scan_reference}]" : 'None'],
            ['Latest Scan Status', $latestScan ? $latestScan->scan_status : 'N/A'],
            ['Latest Execution Stage', $latestScan ? $latestScan->execution_stage : 'N/A'],
            ['Latest Market Direction', $latestScan ? ($latestScan->market_direction ?: 'N/A') : 'N/A'],
            ['Latest Coverage %', $latestScan ? "{$latestScan->data_coverage_percentage}%" : 'N/A'],
        ]);

        $this->newLine();
        $this->info("Diagnostics complete.");
        return self::SUCCESS;
    }
}
