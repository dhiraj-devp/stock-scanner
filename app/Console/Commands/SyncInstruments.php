<?php

namespace App\Console\Commands;

use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\UniverseManager;
use Illuminate\Console\Command;

class SyncInstruments extends Command
{
    protected $signature = 'scanner:sync-instruments {--file= : Optional path to local instrument CSV file}';
    protected $description = 'Download and sync official Groww instrument master and update F&O universe';

    public function handle(GrowwMarketDataProvider $provider, UniverseManager $universeManager): int
    {
        $filePath = $this->option('file');
        $this->info("Starting Groww instrument master synchronization...");

        $result = $provider->syncInstrumentMaster($filePath);

        if (!$result['success']) {
            $this->error("Sync failed: {$result['message']}");
            return self::FAILURE;
        }

        $this->info($result['message']);

        $this->info("Deriving F&O equity underlying universe...");
        $fnoResult = $universeManager->syncFnoUniverseFromInstruments();
        $this->info("Active F&O equity underlyings synced: {$fnoResult['eligible_count']}");

        return self::SUCCESS;
    }
}
