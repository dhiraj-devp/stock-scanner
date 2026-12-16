<?php

namespace Tests\Unit;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Models\Stock;
use App\Services\Intraday\IntradayCommonRuleValidator;
use App\Services\Intraday\IntradayStrategy1FirstCandleBreakout;
use App\Services\Intraday\IntradayStrategy2InsideCandle;
use App\Services\Intraday\IntradayStrategy3VolumeReversal;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntradayStrategiesTest extends TestCase
{
    use RefreshDatabase;

    protected IntradayTradingSession $session;
    protected Stock $stock;
    protected string $tradingDate = '2026-12-16';

    protected function setUp(): void
    {
        parent::setUp();

        $this->stock = Stock::create([
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries Limited',
            'is_active' => true,
        ]);

        $this->session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => 'RUNNING',
            'market_direction' => 'BULLISH',
            'started_at' => Carbon::parse($this->tradingDate . ' 09:15:00', 'Asia/Kolkata'),
        ]);
    }

    protected function makePrevLevels(float $high = 1000.0, float $low = 980.0): IntradayPreviousDayLevel
    {
        return IntradayPreviousDayLevel::updateOrCreate(
            ['trading_date' => $this->tradingDate, 'symbol' => 'RELIANCE'],
            [
                'intraday_session_id' => $this->session->id,
                'stock_id' => $this->stock->id,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => $high,
                'previous_low' => $low,
            ]
        );
    }

    protected function addCandle(string $startHm, float $o, float $h, float $l, float $c, int $vol, bool $complete = true): IntradayCandle
    {
        $start = Carbon::parse("{$this->tradingDate} {$startHm}:00", 'Asia/Kolkata');
        return IntradayCandle::create([
            'intraday_session_id' => $this->session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $this->stock->id,
            'symbol' => 'RELIANCE',
            'stock_name' => 'Reliance Industries Limited',
            'candle_start_at' => $start,
            'candle_end_at' => $start->copy()->addMinutes(5),
            'interval_minutes' => 5,
            'open' => $o,
            'high' => $h,
            'low' => $l,
            'close' => $c,
            'volume' => $vol,
            'is_complete' => $complete,
        ]);
    }

    public function test_common_rules_reject_first_candle_not_breaking_prev_high_or_low(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // First candle close == 1000.0 (not strictly > 1000.0)
        $c1 = $this->addCandle('09:15', 990.0, 1002.0, 989.0, 1000.0, 5000);
        $c2 = $this->addCandle('09:20', 1001.0, 1006.0, 1001.0, 1005.0, 3000);

        $validator = new IntradayCommonRuleValidator();
        $res = $validator->validate('BULLISH', $prev, collect([$c1, $c2]), $c2, $this->tradingDate);

        $this->assertFalse($res['passed']);
        $this->assertStringContainsString('strictly greater', $res['reason']);
    }

    public function test_common_rules_exempt_first_candle_touch_but_reject_subsequent_candle_touch(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // First candle touches prev high (low 995 <= 1000 <= high 1010) and closes above 1000 -> exempt!
        $c1 = $this->addCandle('09:15', 995.0, 1010.0, 995.0, 1008.0, 5000);
        // Second candle touches prev high (low 1000 <= 1000) -> MUST REJECT!
        $c2 = $this->addCandle('09:20', 1008.0, 1012.0, 1000.0, 1011.0, 3000);

        $validator = new IntradayCommonRuleValidator();
        $res = $validator->validate('BULLISH', $prev, collect([$c1, $c2]), $c2, $this->tradingDate);

        $this->assertFalse($res['passed']);
        $this->assertStringContainsString('touched previous day HIGH', $res['reason']);
    }

    public function test_common_rules_reject_incomplete_confirmation_candle(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        $c1 = $this->addCandle('09:15', 995.0, 1010.0, 995.0, 1008.0, 5000, true);
        $c2 = $this->addCandle('09:20', 1008.0, 1012.0, 1005.0, 1011.0, 3000, false);

        $validator = new IntradayCommonRuleValidator();
        $res = $validator->validate('BULLISH', $prev, collect([$c1, $c2]), $c2, $this->tradingDate);

        $this->assertFalse($res['passed']);
        $this->assertStringContainsString('incomplete', $res['reason']);
    }

    public function test_strategy_1_refuses_to_fabricate_when_combined_formula_is_pending_confirmation(): void
    {
        $this->makePrevLevels(1000.0, 980.0);
        $this->addCandle('09:15', 1001.0, 1010.0, 1000.5, 1009.0, 5000);
        $this->addCandle('09:20', 1009.0, 1015.0, 1008.0, 1014.0, 4000);

        $s1 = new IntradayStrategy1FirstCandleBreakout(); // default PENDING_CONFIRMATION
        $res = $s1->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata'));

        $this->assertEquals('AWAITING_RULE_CONFIRMATION', $res['status']);
        $this->assertEquals(0, IntradaySignal::count());
    }

    public function test_strategy_1_bullish_and_bearish_setups_and_boundaries(): void
    {
        $this->makePrevLevels(1000.0, 980.0);
        // C1: 1000 -> 1010 (1.0%), C2: 1010 -> 1018 (~0.79%), net 1.8% <= 2.5%
        $this->addCandle('09:15', 1000.0, 1011.0, 999.0, 1010.0, 5000);
        $this->addCandle('09:20', 1010.0, 1020.0, 1009.0, 1018.0, 4000);

        $s1 = new IntradayStrategy1FirstCandleBreakout(null, IntradayStrategy1FirstCandleBreakout::FORMULA_NET_C1_OPEN_TO_C2_CLOSE);
        $res = $s1->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata'));

        $this->assertEquals('COMPLETED', $res['status']);
        $this->assertEquals(1, $res['signals_created']);

        // Second call does not duplicate or re-scan after 09:25
        $res2 = $s1->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata'));
        $this->assertEquals(0, $res2['signals_created']);
        $this->assertEquals(1, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_1)->count());
    }

    public function test_strategy_1_rejects_second_candle_over_1_percent_and_combined_over_2_5_percent(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // Second candle = 1.01% (> 1.0%)
        $c1 = $this->addCandle('09:15', 1000.0, 1011.0, 999.0, 1010.0, 5000);
        $c2 = $this->addCandle('09:20', 1010.0, 1021.0, 1009.0, 1020.201, 4000);

        $s1 = new IntradayStrategy1FirstCandleBreakout(null, IntradayStrategy1FirstCandleBreakout::FORMULA_NET_C1_OPEN_TO_C2_CLOSE);
        $eval = $s1->evaluateSymbol('BULLISH', $prev, collect([$c1, $c2]), $this->tradingDate);
        $this->assertFalse($eval['qualified']);
        $this->assertStringContainsString('1.00%', $eval['reason']);

        // Now test 2.5% combined limit (C1 = 2.0%, C2 = 0.6%, net = 2.6% > 2.5%)
        IntradayCandle::query()->delete();
        $c1b = $this->addCandle('09:15', 1000.0, 1021.0, 999.0, 1020.0, 5000);
        $c2b = $this->addCandle('09:20', 1020.0, 1027.0, 1019.0, 1026.0, 4000);
        $eval2 = $s1->evaluateSymbol('BULLISH', $prev, collect([$c1b, $c2b]), $this->tradingDate);
        $this->assertFalse($eval2['qualified']);
        $this->assertStringContainsString('2.50%', $eval2['reason']);
    }

    public function test_strategy_1_bearish_setup_and_incorrect_color_rejection(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // Bearish valid: C1 red closing < 980, C2 red within 1% & combined <= 2.5%, no touch
        $c1 = $this->addCandle('09:15', 985.0, 986.0, 974.0, 975.0, 5000);
        $c2 = $this->addCandle('09:20', 975.0, 976.0, 969.0, 970.0, 4000);

        $s1 = new IntradayStrategy1FirstCandleBreakout(null, IntradayStrategy1FirstCandleBreakout::FORMULA_NET_C1_OPEN_TO_C2_CLOSE);
        $eval = $s1->evaluateSymbol('BEARISH', $prev, collect([$c1, $c2]), $this->tradingDate);
        $this->assertTrue($eval['qualified']);

        // Incorrect second candle color (GREEN in BEARISH)
        IntradayCandle::query()->delete();
        $c1b = $this->addCandle('09:15', 985.0, 986.0, 974.0, 975.0, 5000);
        $c2b = $this->addCandle('09:20', 970.0, 976.0, 969.0, 975.0, 4000);
        $evalWrong = $s1->evaluateSymbol('BEARISH', $prev, collect([$c1b, $c2b]), $this->tradingDate);
        $this->assertFalse($evalWrong['qualified']);
    }

    public function test_strategy_2_bullish_and_bearish_inside_candles_volume_bounds_and_multiple_signals(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // C1: green > 1000 (09:15)
        $this->addCandle('09:15', 998.0, 1015.0, 997.0, 1012.0, 10000);
        // C2: red inside C1 with lower volume (09:20) -> QUALIFIES #1
        $this->addCandle('09:20', 1011.0, 1014.0, 1001.0, 1006.0, 8000);
        // C3: green (09:25)
        $this->addCandle('09:25', 1006.0, 1020.0, 1005.0, 1018.0, 9000);
        // C4: red inside C3 but EQUAL volume -> REJECTED
        $this->addCandle('09:30', 1017.0, 1019.0, 1007.0, 1010.0, 9000);
        // C5: green (09:35)
        $this->addCandle('09:35', 1010.0, 1025.0, 1009.0, 1022.0, 9500);
        // C6: red with equal high (1025 == 1025) -> REJECTED (not strictly below)
        $this->addCandle('09:40', 1021.0, 1025.0, 1011.0, 1015.0, 5000);
        // C7: green (09:45)
        $this->addCandle('09:45', 1015.0, 1030.0, 1014.0, 1028.0, 8500);
        // C8: red strictly inside C7 and strictly lower vol -> QUALIFIES #2
        $this->addCandle('09:50', 1027.0, 1029.0, 1015.0, 1020.0, 4000);

        $s2 = new IntradayStrategy2InsideCandle();
        $res = $s2->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:55:00", 'Asia/Kolkata'));

        $this->assertEquals('RUNNING', $res['status']);
        $this->assertEquals(2, $res['total_signals']);

        // Re-running must not duplicate
        $resRepeat = $s2->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:55:00", 'Asia/Kolkata'));
        $this->assertEquals(0, $resRepeat['signals_created']);

        // Bearish inside candle: prev RED, conf GREEN
        IntradayCandle::query()->delete();
        IntradaySignal::query()->delete();
        $this->session->update(['market_direction' => 'BEARISH']);
        $c1 = $this->addCandle('09:15', 982.0, 983.0, 965.0, 970.0, 10000);
        $c2 = $this->addCandle('09:20', 971.0, 979.0, 966.0, 976.0, 6000); // green, high < 983, low > 965, vol < 10000
        $hits = $s2->evaluateSymbol('BEARISH', $prev, collect([$c1, $c2]), $this->tradingDate);
        $this->assertCount(1, $hits);
    }

    public function test_strategy_1_sum_of_candle_moves_formula_mode_and_exact_boundaries(): void
    {
        $prev = $this->makePrevLevels(1000.0, 980.0);
        // C1: 1000 -> 1015 (+1.50%), C2: 1015 -> 1025.15 (+1.00%) => Sum = 2.50% <= 2.50% (PASS)
        $c1 = $this->addCandle('09:15', 1000.0, 1016.0, 999.0, 1015.0, 5000);
        $c2 = $this->addCandle('09:20', 1015.0, 1026.0, 1014.0, 1025.15, 4000);

        $s1Sum = new IntradayStrategy1FirstCandleBreakout(null, IntradayStrategy1FirstCandleBreakout::FORMULA_SUM_OF_CANDLE_MOVES);
        $passEval = $s1Sum->evaluateSymbol('BULLISH', $prev, collect([$c1, $c2]), $this->tradingDate);
        $this->assertTrue($passEval['qualified']);

        // C1: 1000 -> 1016 (+1.60%), C2: 1016 -> 1025.55 (+0.94%) => Sum = 2.54% > 2.50% (REJECT)
        IntradayCandle::query()->delete();
        $c1b = $this->addCandle('09:15', 1000.0, 1017.0, 999.0, 1016.0, 5000);
        $c2b = $this->addCandle('09:20', 1016.0, 1026.0, 1015.0, 1025.55, 4000);
        $failEval = $s1Sum->evaluateSymbol('BULLISH', $prev, collect([$c1b, $c2b]), $this->tradingDate);
        $this->assertFalse($failEval['qualified']);
    }

    public function test_strategy_2_rejects_when_previous_day_level_touched(): void
    {
        $this->makePrevLevels(1000.0, 980.0);
        $this->addCandle('09:15', 998.0, 1015.0, 997.0, 1012.0, 10000);
        // C2 touches 1000.0 (low == 1000.0)
        $this->addCandle('09:20', 1011.0, 1014.0, 1000.0, 1006.0, 5000);

        $s2 = new IntradayStrategy2InsideCandle();
        $res = $s2->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata'));
        $this->assertEquals(0, $res['total_signals']);
    }

    public function test_strategy_3_respects_0930_start_strict_lowest_volume_and_touch_rejection(): void
    {
        $this->makePrevLevels(1000.0, 980.0);
        // First 3 candles (09:15-09:30): min volume is 5000 at 09:20
        $this->addCandle('09:15', 998.0, 1012.0, 997.0, 1010.0, 9000);
        $this->addCandle('09:20', 1010.0, 1015.0, 1005.0, 1008.0, 5000); // RED but before 09:30 -> no S3 signal!
        $this->addCandle('09:25', 1008.0, 1018.0, 1006.0, 1016.0, 7000);

        // Before 09:35, Strategy 3 is WAITING
        $s3 = new IntradayStrategy3VolumeReversal();
        $waitRes = $s3->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata'));
        $this->assertEquals('WAITING', $waitRes['status']);
        $this->assertEquals(0, IntradaySignal::count());

        // 09:30 candle: RED with equal volume 5000 -> REJECTED (must be strictly < 5000)
        $this->addCandle('09:30', 1016.0, 1017.0, 1011.0, 1012.0, 5000);
        // 09:35 candle: RED with higher volume 6000 -> REJECTED
        $this->addCandle('09:35', 1012.0, 1015.0, 1009.0, 1010.0, 6000);
        // 09:40 candle: GREEN with lowest volume 3000 -> REJECTED (must be RED in BULLISH)
        $this->addCandle('09:40', 1010.0, 1014.0, 1009.0, 1013.0, 3000);
        // 09:45 candle: RED with volume 2000 (< 3000) -> QUALIFIES!
        $this->addCandle('09:45', 1013.0, 1014.0, 1008.0, 1009.0, 2000);
        // 09:50 candle: RED touches 1000.0 with volume 1000 -> REJECTED by common touch rule!
        $this->addCandle('09:50', 1009.0, 1010.0, 1000.0, 1002.0, 1000);

        $res = $s3->evaluateSession($this->session, Carbon::parse("{$this->tradingDate} 10:00:00", 'Asia/Kolkata'));
        $this->assertEquals('RUNNING', $res['status']);
        $this->assertEquals(1, $res['total_signals']);

        $sig = IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_3)->first();
        $this->assertNotNull($sig);
        $this->assertEquals('09:45', $sig->confirmation_candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i'));
        $this->assertEquals(2000, $sig->confirmation_volume);
        $this->assertEquals(3000, $sig->historical_min_volume);
    }

    public function test_strategy_3_bearish_reversal(): void
    {
        $this->session->update(['market_direction' => 'BEARISH']);
        $prev = $this->makePrevLevels(1000.0, 980.0);

        $c1 = $this->addCandle('09:15', 982.0, 983.0, 970.0, 972.0, 8000);
        $c2 = $this->addCandle('09:20', 972.0, 975.0, 968.0, 969.0, 6000);
        $c3 = $this->addCandle('09:25', 969.0, 971.0, 965.0, 966.0, 7000);
        // 09:30 GREEN reversal with volume 3500 < 6000
        $c4 = $this->addCandle('09:30', 966.0, 972.0, 965.5, 971.0, 3500);

        $s3 = new IntradayStrategy3VolumeReversal();
        $hits = $s3->evaluateSymbol('BEARISH', $prev, collect([$c1, $c2, $c3, $c4]), $this->tradingDate);
        $this->assertCount(1, $hits);
        $this->assertEquals(6000, $hits[0]['historical_min_volume']);
    }
}
