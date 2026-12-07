<?php

namespace Tests\Unit;

use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\StockScanner\Method1OiSpurts;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Method1OiSpurtsSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected Method1OiSpurts $method1;
    protected string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\SectorSeeder::class);
        $this->method1 = new Method1OiSpurts(5, 5, 5.0, false);
        $this->tomorrow = Carbon::tomorrow('Asia/Kolkata')->toDateString();
    }

    /**
     * 1. Bullish market with 2 eligible stocks out of Top 5.
     */
    public function test_bullish_market_with_two_eligible_stocks(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],       // Rank 1: 50%
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],     // Rank 2: 40%
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 30, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],       // Rank 3: 30%
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 20, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],      // Rank 4: 20%
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 10, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow], // Rank 5: 10%
            ['underlying_symbol' => 'CANBK', 'oi_day_change' => 5, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],      // Rank 6: 5%
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => -1.5, 'last_price' => 800]],      // Rejected: negative in bullish
            'LODHA' => ['data' => ['day_change_perc' => 2.4, 'last_price' => 1200]],    // Selected #1 (Rank 2)
            'ITC' => ['data' => ['day_change_perc' => 6.2, 'last_price' => 450]],       // Rejected: > 5%
            'SBIN' => ['data' => ['day_change_perc' => 3.1, 'last_price' => 780]],      // Selected #2 (Rank 4)
            'BRITANNIA' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 5000]], // Rejected: 0% not > 0
            'CANBK' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 110]],     // Rank 6 excluded
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertCount(5, $result['candidates']);
        $this->assertEquals(2, $result['selected_count']);
        $this->assertEquals(3, $result['rejection_count']);

        $selected = collect($result['candidates'])->where('selected', true)->values();
        $this->assertEquals(['LODHA', 'SBIN'], $selected->pluck('symbol')->all());
        // Original OI rankings must remain unchanged (#2 and #4)
        $this->assertEquals([2, 4], $selected->pluck('ranking')->all());
    }

    /**
     * 2. Bearish market with 2 eligible stocks out of Top 5.
     */
    public function test_bearish_market_with_two_eligible_stocks(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 80, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],       // Rank 1: 80%
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 60, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],     // Rank 2: 60%
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],       // Rank 3: 50%
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],      // Rank 4: 40%
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 30, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow], // Rank 5: 30%
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 1.8, 'last_price' => 800]],        // Rejected: positive in bearish
            'LODHA' => ['data' => ['day_change_perc' => -2.2, 'last_price' => 1200]],    // Selected #1 (Rank 2)
            'ITC' => ['data' => ['day_change_perc' => -5.8, 'last_price' => 450]],       // Rejected: abs > 5%
            'SBIN' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 780]],       // Rejected: 0% not < 0
            'BRITANNIA' => ['data' => ['day_change_perc' => -4.9, 'last_price' => 5000]], // Selected #2 (Rank 5)
        ];

        $result = $this->method1->execute('BEARISH', $cashQuotes, $contracts);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertCount(5, $result['candidates']);
        $this->assertEquals(2, $result['selected_count']);

        $selected = collect($result['candidates'])->where('selected', true)->values();
        $this->assertEquals(['LODHA', 'BRITANNIA'], $selected->pluck('symbol')->all());
        $this->assertEquals([2, 5], $selected->pluck('ranking')->all());
    }

    /**
     * 3. All 5 stocks rejected.
     */
    public function test_all_five_stocks_rejected(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 30, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 20, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 10, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'CANBK', 'oi_day_change' => 5, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow], // Eligible Rank 6
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => -1.0, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => 7.0, 'last_price' => 1200]],
            'ITC' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 450]],
            'SBIN' => ['data' => ['day_change_perc' => null, 'last_price' => 780]],
            'BRITANNIA' => ['data' => ['day_change_perc' => -5.5, 'last_price' => 5000]],
            'CANBK' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 110]],
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertCount(5, $result['candidates']);
        $this->assertEquals(0, $result['selected_count']);
        $this->assertEquals(5, $result['rejection_count']);

        foreach ($result['candidates'] as $idx => $cand) {
            $this->assertFalse($cand['selected']);
            $this->assertEquals('REJECTED', $cand['eligibility_status']);
            $this->assertNotEmpty($cand['rejection_reason']);
            $this->assertEquals($idx + 1, $cand['ranking']);
        }
    }

    /**
     * 4. Only 1 eligible stock in Top 5.
     */
    public function test_only_one_eligible_stock(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 30, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 20, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 10, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'CANBK', 'oi_day_change' => 5, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => -2.0, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => 5.5, 'last_price' => 1200]],
            'ITC' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 450]], // Only eligible stock (Rank 3)
            'SBIN' => ['data' => ['day_change_perc' => -0.5, 'last_price' => 780]],
            'BRITANNIA' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 5000]],
            'CANBK' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 110]], // Rank 6 eligible but excluded
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals(1, $result['selected_count']);
        $this->assertEquals(4, $result['rejection_count']);
        $this->assertCount(5, $result['candidates']);

        $selected = collect($result['candidates'])->where('selected', true)->values();
        $this->assertEquals(['ITC'], $selected->pluck('symbol')->all());
        $this->assertEquals([3], $selected->pluck('ranking')->all());
    }

    /**
     * 5. More than 2 eligible stocks in Top 5: selects all eligible stocks in market direction from Top 5.
     */
    public function test_more_than_two_eligible_stocks(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 30, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 20, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 10, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 1.0, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 1200]],
            'ITC' => ['data' => ['day_change_perc' => 3.0, 'last_price' => 450]],
            'SBIN' => ['data' => ['day_change_perc' => 4.0, 'last_price' => 780]],
            'BRITANNIA' => ['data' => ['day_change_perc' => 5.0, 'last_price' => 5000]], // Exact 5.0% allowed
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals(5, $result['selected_count']);
        $this->assertEquals(0, $result['rejection_count']);
        $this->assertCount(5, $result['candidates']);

        $selected = collect($result['candidates'])->where('selected', true)->values();
        $this->assertEquals(['DLF', 'LODHA', 'ITC', 'SBIN', 'BRITANNIA'], $selected->pluck('symbol')->all());
        $this->assertEquals([1, 2, 3, 4, 5], $selected->pluck('ranking')->all());
    }

    /**
     * 6. Price movement exceeding 5% threshold (both Bullish > +5% and Bearish < -5%), while exact +/-5% is permitted.
     */
    public function test_price_movement_exceeding_five_percent_is_rejected(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $bullishResult = $this->method1->execute('BULLISH', [
            'DLF' => ['data' => ['day_change_perc' => 5.01, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => 5.00, 'last_price' => 1200]],
        ], $contracts);

        $dlf = collect($bullishResult['candidates'])->firstWhere('symbol', 'DLF');
        $lodha = collect($bullishResult['candidates'])->firstWhere('symbol', 'LODHA');
        $this->assertFalse($dlf['selected']);
        $this->assertStringContainsString('exceeds 5.00%', $dlf['rejection_reason']);
        $this->assertTrue($lodha['selected']);

        $bearishResult = $this->method1->execute('BEARISH', [
            'DLF' => ['data' => ['day_change_perc' => -5.01, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => -5.00, 'last_price' => 1200]],
        ], $contracts);

        $dlfB = collect($bearishResult['candidates'])->firstWhere('symbol', 'DLF');
        $lodhaB = collect($bearishResult['candidates'])->firstWhere('symbol', 'LODHA');
        $this->assertFalse($dlfB['selected']);
        $this->assertStringContainsString('exceeds 5.00%', $dlfB['rejection_reason']);
        $this->assertTrue($lodhaB['selected']);
    }

    /**
     * 7. Missing price quote rejects candidate with explicit reason.
     */
    public function test_missing_price_quote_rejects_candidate(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $result = $this->method1->execute('BULLISH', [
            // DLF completely missing
            'LODHA' => ['data' => ['day_change_perc' => null, 'last_price' => 1200]], // Null day_change_perc
        ], $contracts);

        $this->assertEquals(0, $result['selected_count']);
        $this->assertEquals(2, $result['rejection_count']);
        foreach ($result['candidates'] as $cand) {
            $this->assertEquals('REJECTED', $cand['eligibility_status']);
            $this->assertEquals('Underlying CASH equity price quote missing', $cand['rejection_reason']);
        }
    }

    /**
     * 8. Neutral market blocks Method 1 execution.
     */
    public function test_neutral_market_blocks_method_1(): void
    {
        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $result = $this->method1->execute('NEUTRAL', [
            'DLF' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 800]],
        ], $contracts);

        $this->assertEquals('BLOCKED', $result['status']);
        $this->assertEmpty($result['candidates']);
        $this->assertEquals(0, $result['selected_count']);
    }

    /**
     * 9. Rank 6 never replaces rejected Top 5 candidates (even if all 5 fail or setting flag is true).
     */
    public function test_rank_six_never_replaces_rejected_top_five(): void
    {
        $method1EvenWithReplaceFlag = new Method1OiSpurts(5, 2, 5.0, true);

        $contracts = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 90, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'LODHA', 'oi_day_change' => 80, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 70, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'SBIN', 'oi_day_change' => 60, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'BRITANNIA', 'oi_day_change' => 50, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'CANBK', 'oi_day_change' => 45, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'PNB', 'oi_day_change' => 40, 'previous_open_interest' => 100, 'expiry_date' => $this->tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 6.0, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => -2.0, 'last_price' => 1200]],
            'ITC' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 450]],
            'SBIN' => ['data' => ['day_change_perc' => -6.5, 'last_price' => 780]],
            'BRITANNIA' => ['data' => ['day_change_perc' => 2.1, 'last_price' => 5000]], // Only 1 eligible in Top 5
            'CANBK' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 110]],     // Rank 6 eligible
            'PNB' => ['data' => ['day_change_perc' => 1.8, 'last_price' => 105]],       // Rank 7 eligible
        ];

        $result = $method1EvenWithReplaceFlag->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertCount(5, $result['candidates']);
        $symbols = array_column($result['candidates'], 'symbol');
        $this->assertEquals(['DLF', 'LODHA', 'ITC', 'SBIN', 'BRITANNIA'], $symbols);
        $this->assertNotContains('CANBK', $symbols);
        $this->assertNotContains('PNB', $symbols);
        $this->assertEquals(1, $result['selected_count']);
    }

    /**
     * 10. Correct OI Change % calculation across contracts and fallback calculation.
     */
    public function test_correct_oi_change_percentage_calculation(): void
    {
        $contracts = [
            // DLF: (2500 + 1500) / (10000 + 10000) * 100 = 20.0%
            ['underlying_symbol' => 'DLF', 'trading_symbol' => 'DLF26DECFUT', 'oi_day_change' => 2500, 'previous_open_interest' => 10000, 'expiry_date' => $this->tomorrow],
            ['underlying_symbol' => 'DLF', 'trading_symbol' => 'DLF27JANFUT', 'oi_day_change' => 1500, 'previous_open_interest' => 10000, 'expiry_date' => $this->tomorrow],
            // Duplicate trading_symbol must not be double counted
            ['underlying_symbol' => 'DLF', 'trading_symbol' => 'DLF26DECFUT', 'oi_day_change' => 2500, 'previous_open_interest' => 10000, 'expiry_date' => $this->tomorrow],
            // LODHA: fallback open_interest (13000) - previous_open_interest (10000) = 3000 / 10000 * 100 = 30.0%
            ['underlying_symbol' => 'LODHA', 'trading_symbol' => 'LODHA26DECFUT', 'oi_day_change' => null, 'open_interest' => 13000, 'previous_open_interest' => 10000, 'expiry_date' => $this->tomorrow],
            // ITC: negative OI change (-2000 / 10000) = -20.0%
            ['underlying_symbol' => 'ITC', 'trading_symbol' => 'ITC26DECFUT', 'oi_day_change' => -2000, 'previous_open_interest' => 10000, 'expiry_date' => $this->tomorrow],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 800]],
            'LODHA' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 1200]],
            'ITC' => ['data' => ['day_change_perc' => 1.0, 'last_price' => 450]],
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals(['LODHA', 'DLF', 'ITC'], array_column($result['candidates'], 'symbol'));
        $this->assertEqualsWithDelta(30.0, $result['candidates'][0]['oi_change_percentage'], 0.001);
        $this->assertEqualsWithDelta(20.0, $result['candidates'][1]['oi_change_percentage'], 0.001);
        $this->assertEqualsWithDelta(-20.0, $result['candidates'][2]['oi_change_percentage'], 0.001);
    }

    /**
     * Integration check: Groww 'FUT' instrument_type resolves all eligible sector stocks and orchestrator persists all 5 candidates.
     */
    public function test_groww_fut_instruments_resolved_and_all_five_candidates_persisted_by_orchestrator(): void
    {
        $this->seed(\Database\Seeders\Nifty50Seeder::class);

        $symbols = ['DLF', 'LODHA', 'ITC', 'SBIN', 'BRITANNIA', 'CANBK'];
        foreach ($symbols as $sym) {
            MarketInstrument::create([
                'exchange' => 'NSE',
                'segment' => 'FNO',
                'trading_symbol' => $sym . '26DECFUT',
                'instrument_type' => 'FUT',
                'underlying_symbol' => $sym,
                'expiry_date' => $this->tomorrow,
                'is_active' => true,
            ]);

            $stock = Stock::where('symbol', $sym)->first();
            MarketUniverse::firstOrCreate(
                ['universe_type' => 'FNO', 'symbol' => $sym],
                ['stock_id' => $stock->id, 'effective_date' => Carbon::today()->toDateString(), 'is_active' => true]
            );
        }

        $contracts = $this->method1->resolveEligibleContracts();
        $resolvedUnderlyings = array_column($contracts, 'underlying_symbol');
        foreach ($symbols as $sym) {
            $this->assertContains($sym, $resolvedUnderlyings);
        }

        $mockProvider = $this->createMock(GrowwMarketDataProvider::class);
        $oiMap = [
            'DLF26DECFUT' => ['oi_day_change' => 6000, 'previous_open_interest' => 10000],       // 60% (Rank 1)
            'LODHA26DECFUT' => ['oi_day_change' => 5000, 'previous_open_interest' => 10000],     // 50% (Rank 2)
            'ITC26DECFUT' => ['oi_day_change' => 4000, 'previous_open_interest' => 10000],       // 40% (Rank 3)
            'SBIN26DECFUT' => ['oi_day_change' => 3000, 'previous_open_interest' => 10000],      // 30% (Rank 4)
            'BRITANNIA26DECFUT' => ['oi_day_change' => 2000, 'previous_open_interest' => 10000], // 20% (Rank 5)
            'CANBK26DECFUT' => ['oi_day_change' => 1000, 'previous_open_interest' => 10000],     // 10% (Rank 6)
        ];

        $mockProvider->method('getQuote')->willReturnCallback(function (string $tradingSymbol) use ($oiMap) {
            $entry = $oiMap[$tradingSymbol] ?? ['oi_day_change' => 0, 'previous_open_interest' => 10000];
            return [
                'success' => true,
                'status' => 'OK',
                'data' => [
                    'oi_day_change' => $entry['oi_day_change'],
                    'previous_open_interest' => $entry['previous_open_interest'],
                    'open_interest' => $entry['previous_open_interest'] + $entry['oi_day_change'],
                ],
            ];
        });

        $niftySymbols = MarketUniverse::where('universe_type', 'NIFTY50')->pluck('symbol')->all();
        $fnoSymbols = MarketUniverse::where('universe_type', 'FNO')->pluck('symbol')->all();

        $mockQuotes = [];
        foreach ($niftySymbols as $idx => $s) {
            $mockQuotes[$s] = ['data' => ['day_change_perc' => ($idx % 10) < 8 ? 2.0 : -1.0, 'last_price' => 500.0]];
        }
        foreach ($fnoSymbols as $idx => $s) {
            $mockQuotes[$s] = ['data' => ['day_change_perc' => ($idx % 10) < 8 ? 2.0 : -1.0, 'last_price' => 500.0]];
        }
        // Specific cash filters for top 6:
        $mockQuotes['DLF'] = ['data' => ['day_change_perc' => 6.4, 'last_price' => 800.0]];      // Rank 1 rejected (>5%)
        $mockQuotes['LODHA'] = ['data' => ['day_change_perc' => 2.1, 'last_price' => 1200.0]];   // Rank 2 selected #1
        $mockQuotes['ITC'] = ['data' => ['day_change_perc' => -1.5, 'last_price' => 450.0]];     // Rank 3 rejected (negative)
        $mockQuotes['SBIN'] = ['data' => ['day_change_perc' => 3.2, 'last_price' => 780.0]];     // Rank 4 selected #2
        $mockQuotes['BRITANNIA'] = ['data' => ['day_change_perc' => 1.5, 'last_price' => 5000.0]]; // Rank 5 rejected (capacity)
        $mockQuotes['CANBK'] = ['data' => ['day_change_perc' => 2.0, 'last_price' => 110.0]];    // Rank 6 excluded

        $orchestrator = new StockScanOrchestrator(provider: $mockProvider);
        $scan = $orchestrator->execute('manual', $mockQuotes, [
            'NIFTYREALTY' => ['data' => ['day_change_perc' => 2.5, 'last_price' => 980.0]],
        ]);

        $this->assertEquals('completed', $scan->scan_status);
        $this->assertEquals('BULLISH', $scan->market_direction);

        $persistedM1 = $scan->candidates()->with('stock')->where('method_number', 1)->orderBy('ranking')->get();
        $this->assertCount(5, $persistedM1);

        $this->assertEquals(['DLF', 'LODHA', 'ITC', 'SBIN', 'BRITANNIA'], $persistedM1->map(fn ($c) => $c->stock->symbol)->all());
        $this->assertEquals([1, 2, 3, 4, 5], $persistedM1->pluck('ranking')->all());
        $this->assertEquals([false, true, false, true, true], $persistedM1->pluck('selected')->all());
        $this->assertNotEmpty($persistedM1[0]->rejection_reason);
        $this->assertNull($persistedM1[1]->rejection_reason);
        $this->assertNotEmpty($persistedM1[2]->rejection_reason);
        $this->assertNull($persistedM1[3]->rejection_reason);
        $this->assertNull($persistedM1[4]->rejection_reason);
    }

    /**
     * Regression test: GrowwMarketDataProvider normalizes oi_day_change in lots (open_interest - previous_open_interest)
     * rather than forwarding Groww's (lot_size / 100)-scaled oi_day_change.
     */
    public function test_groww_quote_normalization_computes_true_oi_change_in_lots_from_raw_payload(): void
    {
        ScanSetting::setEncrypted('groww_access_token', 'test_token', 'market_data');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');

        Http::fake([
            'https://api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 99.08,
                    'day_change' => 1.49,
                    'day_change_perc' => 1.5268,
                    'open_interest' => 6392.0,
                    'previous_open_interest' => 5841.0,
                    'oi_day_change' => 35815.0, // Raw Groww bug/scale: 551 * (6500 / 100)
                    'oi_day_change_percentage' => 9.43331621297723,
                ],
            ], 200),
        ]);

        $provider = new GrowwMarketDataProvider('test_token');
        $res = $provider->getQuote('MAHABANK26DECFUT', 'FNO', 'NSE');

        $this->assertTrue($res['success']);
        $this->assertEqualsWithDelta(6392.0, $res['data']['open_interest'], 0.001);
        $this->assertEqualsWithDelta(5841.0, $res['data']['previous_open_interest'], 0.001);
        // Normalized oi_day_change must be 551 lots, not 35815
        $this->assertEqualsWithDelta(551.0, $res['data']['oi_day_change'], 0.001);
        $this->assertEqualsWithDelta(35815.0, $res['data']['raw_oi_day_change'], 0.001);
        $this->assertEqualsWithDelta(9.4333, $res['data']['oi_day_change_percentage'], 0.001);
    }

    /**
     * Regression test: Method 1 uses ((open_interest - previous_open_interest) / previous_open_interest) * 100
     * even when contracts still carry Groww's raw lot-scaled oi_day_change values.
     */
    public function test_method1_uses_open_interest_minus_previous_open_interest_for_real_groww_scan_data(): void
    {
        // Exact captured 04-Dec-2026 Scan #19 FNO figures (MAHABANK, IDFCFIRSTB, YESBANK, BANKINDIA, UNIONBANK, DIXON)
        $contracts = [
            ['underlying_symbol' => 'MAHABANK', 'trading_symbol' => 'MAHABANK26DECFUT', 'open_interest' => 6392.0, 'previous_open_interest' => 5841.0, 'oi_day_change' => 35815.0, 'expiry_date' => $this->tomorrow],       // True: +9.43% (Old buggy: +613.17%)
            ['underlying_symbol' => 'IDFCFIRSTB', 'trading_symbol' => 'IDFCFIRSTB26DECFUT', 'open_interest' => 40288.0, 'previous_open_interest' => 38021.0, 'oi_day_change' => 210264.25, 'expiry_date' => $this->tomorrow], // True: +5.96% (Old buggy: +553.02%)
            ['underlying_symbol' => 'YESBANK', 'trading_symbol' => 'YESBANK26DECFUT', 'open_interest' => 36869.0, 'previous_open_interest' => 36495.0, 'oi_day_change' => 116314.0, 'expiry_date' => $this->tomorrow],      // True: +1.02% (Old buggy: +318.71%)
            ['underlying_symbol' => 'BANKINDIA', 'trading_symbol' => 'BANKINDIA26DECFUT', 'open_interest' => 11549.0, 'previous_open_interest' => 10998.0, 'oi_day_change' => 28652.0, 'expiry_date' => $this->tomorrow],   // True: +5.01% (Old buggy: +260.52%)
            ['underlying_symbol' => 'UNIONBANK', 'trading_symbol' => 'UNIONBANK26DECFUT', 'open_interest' => 21800.0, 'previous_open_interest' => 20726.0, 'oi_day_change' => 47524.5, 'expiry_date' => $this->tomorrow],   // True: +5.18% (Old buggy: +229.30%)
            ['underlying_symbol' => 'DIXON', 'trading_symbol' => 'DIXON26DECFUT', 'open_interest' => 42232.0, 'previous_open_interest' => 38555.0, 'oi_day_change' => 1838.5, 'expiry_date' => $this->tomorrow],            // True: +9.54% (Old buggy: +4.77%)
        ];

        $cashQuotes = [
            'DIXON' => ['data' => ['day_change_perc' => 2.1, 'last_price' => 15000]],
            'MAHABANK' => ['data' => ['day_change_perc' => 1.74, 'last_price' => 99]],
            'IDFCFIRSTB' => ['data' => ['day_change_perc' => 1.42, 'last_price' => 87]],
            'UNIONBANK' => ['data' => ['day_change_perc' => 0.47, 'last_price' => 210]],
            'BANKINDIA' => ['data' => ['day_change_perc' => 4.32, 'last_price' => 168]],
            'YESBANK' => ['data' => ['day_change_perc' => 0.69, 'last_price' => 17.6]],
        ];

        $result = $this->method1->execute('BULLISH', $cashQuotes, $contracts);

        $this->assertEquals('COMPLETED', $result['status']);
        $this->assertCount(5, $result['candidates']);

        // Expected descending order by true OI %: DIXON (9.54%), MAHABANK (9.43%), IDFCFIRSTB (5.96%), UNIONBANK (5.18%), BANKINDIA (5.01%)
        // YESBANK (1.02%) is Rank #6 and must NOT be in Top 5
        $orderedSymbols = array_column($result['candidates'], 'symbol');
        $this->assertEquals(['DIXON', 'MAHABANK', 'IDFCFIRSTB', 'UNIONBANK', 'BANKINDIA'], $orderedSymbols);
        $this->assertNotContains('YESBANK', $orderedSymbols);

        $bySym = collect($result['candidates'])->keyBy('symbol');
        $this->assertEqualsWithDelta(9.54, $bySym['DIXON']['oi_change_percentage'], 0.02);
        $this->assertEqualsWithDelta(9.43, $bySym['MAHABANK']['oi_change_percentage'], 0.02);
        $this->assertEqualsWithDelta(5.96, $bySym['IDFCFIRSTB']['oi_change_percentage'], 0.02);
        $this->assertEqualsWithDelta(5.18, $bySym['UNIONBANK']['oi_change_percentage'], 0.02);
        $this->assertEqualsWithDelta(5.01, $bySym['BANKINDIA']['oi_change_percentage'], 0.02);

        $selected = collect($result['candidates'])->where('selected', true)->pluck('symbol')->all();
        $this->assertEquals(['DIXON', 'MAHABANK', 'IDFCFIRSTB', 'UNIONBANK', 'BANKINDIA'], $selected);
    }
}
