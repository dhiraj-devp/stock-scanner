<?php

namespace Tests\Unit;

use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\MarketBreadthCalculator;
use App\Services\MarketData\MarketDirectionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketBreadthAndDirectionTest extends TestCase
{
    use RefreshDatabase;
    protected MarketBreadthCalculator $calculator;
    protected MarketDirectionResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new MarketBreadthCalculator(0.0, true, 100.0);
        $this->resolver = new MarketDirectionResolver(60.0, 60.0, true);
    }

    /**
     * Test 1: Nifty 70% advances, F&O 65% advances -> BULLISH
     */
    public function test_case_1_nifty_70_advances_fno_65_advances_is_bullish(): void
    {
        $niftyBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 50,
            'advances' => 35,
            'declines' => 15,
            'advance_percentage' => 70.0,
            'decline_percentage' => 30.0,
        ];

        $fnoBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 100,
            'advances' => 65,
            'declines' => 35,
            'advance_percentage' => 65.0,
            'decline_percentage' => 35.0,
        ];

        $result = $this->resolver->resolve($niftyBreadth, $fnoBreadth);

        $this->assertEquals('BULLISH', $result['final_direction']);
        $this->assertEquals('BULLISH', $result['nifty_direction']);
        $this->assertEquals('BULLISH', $result['fno_direction']);
        $this->assertTrue($result['gate_passed']);
        $this->assertStringContainsString('Both satisfy the 60% bullish condition', $result['reason']);
    }

    /**
     * Test 2: Nifty 65% declines, F&O 70% declines -> BEARISH
     */
    public function test_case_2_nifty_65_declines_fno_70_declines_is_bearish(): void
    {
        $niftyBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 50,
            'advances' => 17,
            'declines' => 33,
            'advance_percentage' => 34.0,
            'decline_percentage' => 66.0,
        ];

        $fnoBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 100,
            'advances' => 30,
            'declines' => 70,
            'advance_percentage' => 30.0,
            'decline_percentage' => 70.0,
        ];

        $result = $this->resolver->resolve($niftyBreadth, $fnoBreadth);

        $this->assertEquals('BEARISH', $result['final_direction']);
        $this->assertEquals('BEARISH', $result['nifty_direction']);
        $this->assertEquals('BEARISH', $result['fno_direction']);
        $this->assertTrue($result['gate_passed']);
        $this->assertStringContainsString('Both satisfy the 60% bearish condition', $result['reason']);
    }

    /**
     * Test 3: Nifty bullish, F&O bearish -> NEUTRAL (Conflicting)
     */
    public function test_case_3_nifty_bullish_fno_bearish_is_neutral(): void
    {
        $niftyBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 50,
            'advances' => 35,
            'declines' => 15,
            'advance_percentage' => 70.0,
            'decline_percentage' => 30.0,
        ];

        $fnoBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 100,
            'advances' => 30,
            'declines' => 70,
            'advance_percentage' => 30.0,
            'decline_percentage' => 70.0,
        ];

        $result = $this->resolver->resolve($niftyBreadth, $fnoBreadth);

        $this->assertEquals('NEUTRAL', $result['final_direction']);
        $this->assertFalse($result['gate_passed']);
        $this->assertStringContainsString('Conflicting market directions', $result['reason']);
    }

    /**
     * Test 4: Nifty bullish, F&O neutral -> NEUTRAL
     */
    public function test_case_4_nifty_bullish_fno_neutral_is_neutral(): void
    {
        $niftyBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 50,
            'advances' => 35,
            'declines' => 15,
            'advance_percentage' => 70.0,
            'decline_percentage' => 30.0,
        ];

        $fnoBreadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 100,
            'advances' => 55,
            'declines' => 45,
            'advance_percentage' => 55.0,
            'decline_percentage' => 45.0,
        ];

        $result = $this->resolver->resolve($niftyBreadth, $fnoBreadth);

        $this->assertEquals('NEUTRAL', $result['final_direction']);
        $this->assertFalse($result['gate_passed']);
        $this->assertStringContainsString('Market agreement condition failed', $result['reason']);
    }

    /**
     * Test 5: Unchanged included in snapshots but excluded from ratio denominator
     */
    public function test_case_5_unchanged_excluded_from_denominator(): void
    {
        $symbols = ['STOCKA', 'STOCKB', 'STOCKC', 'STOCKD'];
        $quotes = [
            'STOCKA' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 100, 'day_change' => 1.5]],
            'STOCKB' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 200, 'day_change' => 4.0]],
            'STOCKC' => ['data' => ['day_change_perc' => -1.0, 'last_price' => 150, 'day_change' => -1.5]],
            'STOCKD' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 300, 'day_change' => 0.0]], // UNCHANGED
        ];

        $breadth = $this->calculator->calculate($symbols, $quotes);

        $this->assertEquals(2, $breadth['advances']);
        $this->assertEquals(1, $breadth['declines']);
        $this->assertEquals(1, $breadth['unchanged']);
        // Directional total must be 2 + 1 = 3 (STOCKD excluded)
        $this->assertEquals(3, $breadth['directional_total']);
        // Advance % = 2 / 3 * 100 = 66.6666...%
        $this->assertEqualsWithDelta(66.6667, $breadth['advance_percentage'], 0.001);
        $this->assertEqualsWithDelta(33.3333, $breadth['decline_percentage'], 0.001);

        // Snapshots must still contain all 4 stocks
        $this->assertCount(4, $breadth['snapshots']);
        $unchangedSnap = collect($breadth['snapshots'])->firstWhere('symbol', 'STOCKD');
        $this->assertEquals('UNCHANGED', $unchangedSnap['direction']);
    }

    /**
     * Test 6: No directional stocks (advances + declines = 0) -> INVALID
     */
    public function test_case_6_no_directional_stocks_is_invalid(): void
    {
        $symbols = ['STOCKA', 'STOCKB'];
        $quotes = [
            'STOCKA' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 100, 'day_change' => 0.0]],
            'STOCKB' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 200, 'day_change' => 0.0]],
        ];

        $breadth = $this->calculator->calculate($symbols, $quotes);
        $this->assertEquals(0, $breadth['directional_total']);

        $res = $this->resolver->resolveUniverseDirection($breadth);
        $this->assertEquals('INVALID', $res['direction']);
        $this->assertStringContainsString('Zero directional stocks found', $res['reason']);
    }

    /**
     * Test 7: Missing price data fails coverage threshold
     */
    public function test_case_7_missing_price_data_fails_coverage(): void
    {
        $symbols = ['STOCKA', 'STOCKB', 'STOCKC', 'STOCKD', 'STOCKE'];
        $quotes = [
            'STOCKA' => ['data' => ['day_change_perc' => 1.5, 'last_price' => 100, 'day_change' => 1.5]],
            'STOCKB' => ['data' => ['day_change_perc' => 2.0, 'last_price' => 200, 'day_change' => 4.0]],
            'STOCKC' => ['data' => ['day_change_perc' => -1.0, 'last_price' => 150, 'day_change' => -1.5]],
            'STOCKD' => ['data' => ['day_change_perc' => 3.0, 'last_price' => 300, 'day_change' => 9.0]],
            // STOCKE missing
        ];

        $breadth = $this->calculator->calculate($symbols, $quotes);

        $this->assertEquals(4, $breadth['valid_records']);
        $this->assertEquals(5, $breadth['total_constituents']);
        $this->assertEquals(80.0, $breadth['coverage_percentage']);
        $this->assertFalse($breadth['coverage_passed']);
        $this->assertCount(1, $breadth['missing_symbols']);
        $this->assertEquals('STOCKE', $breadth['missing_symbols'][0]['symbol']);

        $universeRes = $this->resolver->resolveUniverseDirection($breadth);
        $this->assertEquals('INVALID', $universeRes['direction']);
        $this->assertStringContainsString('Data coverage 80.00% is below minimum required threshold', $universeRes['reason']);
    }

    /**
     * Test 11: Threshold exactly 60% -> PASS
     */
    public function test_case_11_threshold_exactly_60_percent_passes(): void
    {
        $breadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 10,
            'advances' => 6,
            'declines' => 4,
            'advance_percentage' => 60.0,
            'decline_percentage' => 40.0,
        ];

        $res = $this->resolver->resolveUniverseDirection($breadth);
        $this->assertEquals('BULLISH', $res['direction']);
        $this->assertEquals('PASS', $res['status']);
    }

    /**
     * Test 12: Threshold below 60% (e.g. 59.99%) -> FAIL (NEUTRAL)
     */
    public function test_case_12_threshold_below_60_percent_fails(): void
    {
        $breadth = [
            'coverage_passed' => true,
            'coverage_percentage' => 100.0,
            'directional_total' => 100,
            'advances' => 59,
            'declines' => 41,
            'advance_percentage' => 59.0,
            'decline_percentage' => 41.0,
        ];

        $res = $this->resolver->resolveUniverseDirection($breadth);
        $this->assertEquals('NEUTRAL', $res['direction']);
        $this->assertEquals('FAIL', $res['status']);
    }

    /**
     * Test 13: Price percentage exactly 0.0 -> UNCHANGED
     */
    public function test_case_13_price_percentage_zero_is_unchanged(): void
    {
        $symbols = ['ZERO_STOCK'];
        $quotes = [
            'ZERO_STOCK' => ['data' => ['day_change_perc' => 0.0, 'last_price' => 100.0, 'day_change' => 0.0]],
        ];

        $breadth = $this->calculator->calculate($symbols, $quotes);
        $this->assertEquals(0, $breadth['advances']);
        $this->assertEquals(0, $breadth['declines']);
        $this->assertEquals(1, $breadth['unchanged']);
        $this->assertEquals('UNCHANGED', $breadth['snapshots'][0]['direction']);
    }

    /**
     * Test 8: Invalid / Missing Groww token returns AUTH_REQUIRED
     */
    public function test_case_8_missing_groww_token_returns_auth_required(): void
    {
        $provider = new GrowwMarketDataProvider('');
        $status = $provider->checkTokenStatus();

        $this->assertEquals('AUTH_REQUIRED', $status['status']);
        $this->assertFalse($status['valid']);
    }
}
