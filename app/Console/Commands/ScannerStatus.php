<?php

namespace App\Console\Commands;

use App\Models\MarketUniverse;
use App\Models\Sector;
use App\Models\Stock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScannerStatus extends Command
{
    protected $signature = 'scanner:status';
    protected $description = 'Displays current database status, stocks, sectors, and universes';

    public function handle(): int
    {
        $uniqueStocks = Stock::count();
        $sectorsCount = Sector::count();
        $sectorMemberships = DB::table('sector_stocks')->count();
        $nifty50Count = MarketUniverse::where('universe_type', 'NIFTY50')->where('is_active', true)->count();
        $fnoCount = MarketUniverse::where('universe_type', 'FNO')->where('is_active', true)->count();

        $this->table(
            ['Metric', 'Count'],
            [
                ['Unique Stocks', $uniqueStocks],
                ['Configured Sectors', $sectorsCount],
                ['Sector Memberships', $sectorMemberships],
                ['NIFTY 50 Active Members', $nifty50Count],
                ['F&O Active Members', $fnoCount],
            ]
        );

        return self::SUCCESS;
    }
}
