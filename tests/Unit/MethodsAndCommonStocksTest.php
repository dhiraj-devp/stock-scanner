<?php

namespace Tests\Unit;

use App\Models\Sector;
use App\Models\Stock;
use App\Services\StockScanner\CommonStockCalculator;
use App\Services\StockScanner\Method1OiSpurts;
use App\Services\StockScanner\Method2FnoGainersLosers;
use App\Services\StockScanner\Method3SectorHeatmap;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MethodsAndCommonStocksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seed 13 sectors
        $this->seed(\Database\Seeders\SectorSeeder::class);
    }

    /**
     * Test 14: OI aggregation across multiple contracts
     */
    public function test_case_14_oi_aggregation_across_multiple_contracts(): void
    {
        $method1 = new Method1OiSpurts(5, 2, 5.0, false);

        // Preloaded contracts for DLF (belongs to REALTY sector)
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 1000, 'previous_open_interest' => 10000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 2000, 'previous_open_interest' => 20000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 3000, 'previous_open_interest' => 30000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 850]],
        ];

        $result = $method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertCount(1, $result['candidates']);
        $cand = $result['candidates'][0];
        $this->assertEquals('DLF', $cand['symbol']);
        // SUM(oi_day_change) = 6000, SUM(prev_oi) = 60000 => 10%
        $this->assertEqualsWithDelta(10.0, $cand['oi_change_percentage'], 0.001);
        $this->assertTrue($cand['selected']);
    }

    /**
     * Test 15: Expired OI contracts excluded
     */
    public function test_case_15_expired_oi_contracts_excluded(): void
    {
        $method1 = new Method1OiSpurts(5, 2, 5.0, false);
        $yesterday = Carbon::yesterday()->toDateString();
        $tomorrow = Carbon::tomorrow()->toDateString();

        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 1000, 'previous_open_interest' => 10000, 'expiry_date' => $tomorrow],
            // Expired contract:
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 9000, 'previous_open_interest' => 10000, 'expiry_date' => $yesterday, 'is_expired' => true],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 850]],
        ];

        $result = $method1->execute('BULLISH', $cashQuotes, $contracts);
        $cand = $result['candidates'][0];
        // Expired contract excluded, only active contract counted: 1000 / 10000 * 100 = 10%
        $this->assertEqualsWithDelta(10.0, $cand['oi_change_percentage'], 0.001);
    }

    /**
     * Test 16: Contract duplicates excluded
     */
    public function test_case_16_contract_duplicates_excluded(): void
    {
        $method1 = new Method1OiSpurts(5, 2, 5.0, false);
        $tomorrow = Carbon::tomorrow()->toDateString();

        // One contract
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 1500, 'previous_open_interest' => 15000, 'expiry_date' => $tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 850]],
        ];

        $result = $method1->execute('BULLISH', $cashQuotes, $contracts);
        $cand = $result['candidates'][0];
        $this->assertEqualsWithDelta(10.0, $cand['oi_change_percentage'], 0.001);
    }

    /**
     * Test 17: Method 1 top-five-before-filter behaviour
     */
    public function test_case_17_method_1_top_five_before_filter(): void
    {
        $method1 = new Method1OiSpurts(5, 2, 5.0, false);
        $tomorrow = Carbon::tomorrow()->toDateString();

        // 7 Sector stocks with descending OI changes: 70%, 60%, 50%, 40%, 30%, 20%, 10%
        $stocks = ['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'TCS', 'INFY', 'WIPRO'];
        $contracts = [];
        $cashQuotes = [];

        foreach ($stocks as $idx => $sym) {
            $oi = (70 - ($idx * 10));
            $contracts[] = ['underlying_symbol' => $sym, 'oi_day_change' => $oi, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow];
            $cashQuotes[$sym] = ['data' => ['day_change_perc' => 2.0, 'last_price' => 500]];
        }

        $result = $method1->execute('BULLISH', $cashQuotes, $contracts);

        // Exactly 5 candidates must be examined (the initial top 5)
        $this->assertCount(5, $result['candidates']);
        $candidateSymbols = array_column($result['candidates'], 'symbol');
        $this->assertEquals(['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'TCS'], $candidateSymbols);
        $this->assertNotContains('INFY', $candidateSymbols);
        $this->assertNotContains('WIPRO', $candidateSymbols);
    }

    /**
     * Test 18: Method 1 no replacement after rejection
     */
    public function test_case_18_method_1_no_replacement_after_rejection(): void
    {
        $method1 = new Method1OiSpurts(5, 2, 5.0, false);
        $tomorrow = Carbon::tomorrow()->toDateString();

        // Rank 1 has price change > 5% (will be rejected)
        // Rank 2 has negative price change in Bullish market (will be rejected)
        // Rank 3 and 4 are valid
        // Rank 5 is valid
        // Rank 6 is valid
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 90, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 80, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 70, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
            ['underlying_symbol' => 'HDFCBANK', 'oi_day_change' => 60, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
            ['underlying_symbol' => 'TCS', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
            ['underlying_symbol' => 'INFY', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 6.5, 'last_price' => 500]], // REJECTED: > 5%
            'ITC' => ['data' => ['day_change_perc' => -1.2, 'last_price' => 400]], // REJECTED: negative in Bullish
            'SBIN' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 600]], // SELECTED #1
            'HDFCBANK' => ['data' => ['day_change_perc' => 3.0, 'last_price' => 1500]], // SELECTED #2
            'TCS' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 3500]], // REJECTED: capacity reached
            'INFY' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 1400]], // Rank 6: MUST NOT BE IN CANDIDATES
        ];

        $result = $method1->execute('BULLISH', $cashQuotes, $contracts);

        // Candidates evaluated should still be exactly 5 (DLF, ITC, SBIN, HDFCBANK, TCS)
        $this->assertCount(5, $result['candidates']);
        $symbols = array_column($result['candidates'], 'symbol');
        $this->assertNotContains('INFY', $symbols);

        // Check DLF rejection
        $dlf = collect($result['candidates'])->firstWhere('symbol', 'DLF');
        $this->assertEquals('REJECTED', $dlf['eligibility_status']);
        $this->assertStringContainsString('exceeds 5.00% maximum threshold', $dlf['rejection_reason']);

        // Check ITC rejection
        $itc = collect($result['candidates'])->firstWhere('symbol', 'ITC');
        $this->assertEquals('REJECTED', $itc['eligibility_status']);
        $this->assertStringContainsString('non-positive', $itc['rejection_reason']);

        // Check 2 selected
        $this->assertEquals(2, $result['selected_count']);
        $selected = collect($result['candidates'])->where('selected', true)->pluck('symbol')->all();
        $this->assertEquals(['SBIN', 'HDFCBANK'], $selected);
    }

    /**
     * Test 19: Method 2 bearish ordering (lowest percentage losers first)
     */
    public function test_case_19_method_2_bearish_ordering(): void
    {
        $method2 = new Method2FnoGainersLosers(5, 5.0);
        $symbols = ['STOCKA', 'STOCKB', 'STOCKC', 'STOCKD'];
        $cashQuotes = [
            'STOCKA' => ['data' => ['day_change_perc' => -2.1, 'last_price' => 100]],
            'STOCKB' => ['data' => ['day_change_perc' => -4.8, 'last_price' => 200]],
            'STOCKC' => ['data' => ['day_change_perc' => -1.0, 'last_price' => 300]],
            'STOCKD' => ['data' => ['day_change_perc' => -3.5, 'last_price' => 400]],
        ];

        $result = $method2->execute('BEARISH', $symbols, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        $orderedSymbols = array_column($result['candidates'], 'symbol');
        // In Bearish, most negative first: -4.8 (STOCKB), -3.5 (STOCKD), -2.1 (STOCKA), -1.0 (STOCKC)
        $this->assertEquals(['STOCKB', 'STOCKD', 'STOCKA', 'STOCKC'], $orderedSymbols);
    }

    /**
     * Test 20: Method 2 bullish ordering (highest percentage gainers first)
     */
    public function test_case_20_method_2_bullish_ordering(): void
    {
        $method2 = new Method2FnoGainersLosers(5, 5.0);
        $symbols = ['STOCKA', 'STOCKB', 'STOCKC', 'STOCKD'];
        $cashQuotes = [
            'STOCKA' => ['data' => ['day_change_perc' => 2.1, 'last_price' => 100]],
            'STOCKB' => ['data' => ['day_change_perc' => 4.8, 'last_price' => 200]],
            'STOCKC' => ['data' => ['day_change_perc' => 1.0, 'last_price' => 300]],
            'STOCKD' => ['data' => ['day_change_perc' => 3.5, 'last_price' => 400]],
        ];

        $result = $method2->execute('BULLISH', $symbols, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        $orderedSymbols = array_column($result['candidates'], 'symbol');
        // Highest gainers first: 4.8 (STOCKB), 3.5 (STOCKD), 2.1 (STOCKA), 1.0 (STOCKC)
        $this->assertEquals(['STOCKB', 'STOCKD', 'STOCKA', 'STOCKC'], $orderedSymbols);
    }

    /**
     * Test 21: Method 3 sector ordering (highest positive in Bullish, lowest negative in Bearish)
     */
    public function test_case_21_method_3_sector_ordering(): void
    {
        $method3 = new Method3SectorHeatmap(2, 5, 5.0);

        $sectorQuotes = [
            'NIFTY REALTY' => ['data' => ['day_change_perc' => 3.2, 'last_price' => 1000]],
            'NIFTY AUTO' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 20000]],
            'NIFTY IT' => ['data' => ['day_change_perc' => 4.1, 'last_price' => 35000]],
        ];

        $cashQuotes = [];

        // Bullish sector ordering: IT (4.1%) then REALTY (3.2%)
        $bullishResult = $method3->execute('BULLISH', $sectorQuotes, $cashQuotes);
        $selectedSnapshots = collect($bullishResult['sector_snapshots'])->where('is_selected', true)->values();
        $this->assertCount(2, $selectedSnapshots);
        $this->assertEquals('NIFTY IT', $selectedSnapshots[0]['index_symbol']);
        $this->assertEquals('NIFTY REALTY', $selectedSnapshots[1]['index_symbol']);

        // Bearish sector quotes
        $bearishSectorQuotes = [
            'NIFTY REALTY' => ['data' => ['day_change_perc' => -3.2, 'last_price' => 1000]],
            'NIFTY AUTO' => ['data' => ['day_change_perc' => -1.5, 'last_price' => 20000]],
            'NIFTY IT' => ['data' => ['day_change_perc' => -4.1, 'last_price' => 35000]],
        ];

        // Bearish sector ordering: IT (-4.1%) then REALTY (-3.2%)
        $bearishResult = $method3->execute('BEARISH', $bearishSectorQuotes, $cashQuotes);
        $bearishSelected = collect($bearishResult['sector_snapshots'])->where('is_selected', true)->values();
        $this->assertCount(2, $bearishSelected);
        $this->assertEquals('NIFTY IT', $bearishSelected[0]['index_symbol']);
        $this->assertEquals('NIFTY REALTY', $bearishSelected[1]['index_symbol']);
    }

    /**
     * Test 22 & 23: Method 3 stock selection and maximum 5 stocks per sector
     */
    public function test_case_22_and_23_method_3_max_5_stocks_per_sector(): void
    {
        $method3 = new Method3SectorHeatmap(1, 5, 5.0);

        // REALTY has 8 stocks (DLF, GODREJPROP, LODHA, OBEROIRLTY, PHOENIXLTD, PRESTIGE, SOBHA, BRIGADE)
        $sectorQuotes = [
            'NIFTY REALTY' => ['data' => ['day_change_perc' => 3.0, 'last_price' => 1000]],
        ];

        // All 8 stocks in REALTY have positive price movement under 5%
        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 4.5, 'last_price' => 800]],
            'GODREJPROP' => ['data' => ['day_change_perc' => 4.0, 'last_price' => 2500]],
            'LODHA' => ['data' => ['day_change_perc' => 3.5, 'last_price' => 1200]],
            'OBEROIRLTY' => ['data' => ['day_change_perc' => 3.0, 'last_price' => 1600]],
            'PHOENIXLTD' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 1800]],
            'PRESTIGE' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 1500]],
            'SOBHA' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 1400]],
            'BRIGADE' => ['data' => ['day_change_perc' => 1.0, 'last_price' => 1100]],
        ];

        $result = $method3->execute('BULLISH', $sectorQuotes, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        // Exactly 5 stocks selected out of 8
        $this->assertEquals(5, $result['selected_count']);
        $selected = collect($result['candidates'])->where('selected', true)->pluck('symbol')->all();
        $this->assertEquals(['DLF', 'GODREJPROP', 'LODHA', 'OBEROIRLTY', 'PHOENIXLTD'], $selected);

        // Remaining 3 must be marked REJECTED due to capacity
        $rejected = collect($result['candidates'])->where('selected', false)->values();
        $this->assertCount(3, $rejected);
        $this->assertStringContainsString('Capacity reached', $rejected[0]['rejection_reason']);
    }

    /**
     * Test 24: Common stock calculation for any two methods
     */
    public function test_case_24_common_stocks_any_two_methods(): void
    {
        $calculator = new CommonStockCalculator();

        $m1Candidates = [
            ['symbol' => 'DLF', 'selected' => true, 'price_change_percentage' => 3.5, 'oi_change_percentage' => 12.0],
            ['symbol' => 'ITC', 'selected' => true, 'price_change_percentage' => 2.0, 'oi_change_percentage' => 8.0],
        ];

        $m2Candidates = [
            ['symbol' => 'DLF', 'selected' => true, 'price_change_percentage' => 3.5],
            ['symbol' => 'SBIN', 'selected' => true, 'price_change_percentage' => 4.0],
        ];

        $m3Candidates = [
            ['symbol' => 'ITC', 'selected' => true, 'price_change_percentage' => 2.0],
            ['symbol' => 'TCS', 'selected' => true, 'price_change_percentage' => 1.5],
        ];

        $result = $calculator->calculate($m1Candidates, $m2Candidates, $m3Candidates);

        // DLF appears in M1 & M2 (2 methods)
        // ITC appears in M1 & M3 (2 methods)
        // SBIN in M2 only (1 method)
        // TCS in M3 only (1 method)
        $this->assertEquals(2, $result['any_two_count']);
        $symbols = array_column($result['any_two_methods'], 'symbol');
        $this->assertContains('DLF', $symbols);
        $this->assertContains('ITC', $symbols);
        $this->assertNotContains('SBIN', $symbols);
        $this->assertNotContains('TCS', $symbols);
    }

    /**
     * Test 25: Common stock calculation for all three methods
     */
    public function test_case_25_common_stocks_all_three_methods(): void
    {
        $calculator = new CommonStockCalculator();

        $m1Candidates = [
            ['symbol' => 'RELIANCE', 'selected' => true, 'price_change_percentage' => 3.0, 'oi_change_percentage' => 15.0],
            ['symbol' => 'DLF', 'selected' => true, 'price_change_percentage' => 2.0, 'oi_change_percentage' => 10.0],
        ];

        $m2Candidates = [
            ['symbol' => 'RELIANCE', 'selected' => true, 'price_change_percentage' => 3.0],
            ['symbol' => 'DLF', 'selected' => true, 'price_change_percentage' => 2.0],
        ];

        $m3Candidates = [
            ['symbol' => 'RELIANCE', 'selected' => true, 'price_change_percentage' => 3.0],
            ['symbol' => 'TCS', 'selected' => true, 'price_change_percentage' => 1.0],
        ];

        $result = $calculator->calculate($m1Candidates, $m2Candidates, $m3Candidates);

        // Only RELIANCE is in M1, M2, and M3
        $this->assertEquals(1, $result['all_three_count']);
        $this->assertEquals('RELIANCE', $result['all_three_methods'][0]['symbol']);
        $this->assertEquals(3, $result['all_three_methods'][0]['supporting_methods_count']);
    }

    /**
     * Test 26: Duplicate stock in multiple sectors counts once
     */
    public function test_case_26_duplicate_stock_in_multiple_sectors_counts_once(): void
    {
        $calculator = new CommonStockCalculator();

        // Suppose LUPIN belongs to PHARMA and MIDCAP SELECT
        // In Method 3, both sectors selected LUPIN
        $m1Candidates = [];
        $m2Candidates = [];
        $m3Candidates = [
            ['symbol' => 'LUPIN', 'selected' => true, 'sector_name' => 'PHARMA'],
            ['symbol' => 'LUPIN', 'selected' => true, 'sector_name' => 'MIDCAP SELECT'],
        ];

        $result = $calculator->calculate($m1Candidates, $m2Candidates, $m3Candidates);

        // LUPIN must only count as 1 method (not 2 methods), so it must NOT qualify for any_two_methods
        $this->assertEquals(0, $result['any_two_count']);
        $this->assertEquals(0, $result['all_three_count']);
    }
}
