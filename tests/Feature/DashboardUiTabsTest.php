<?php

namespace Tests\Feature;

use App\Models\ScanCandidate;
use App\Models\Stock;
use App\Models\StockScan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardUiTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_layout_contain_scan_trigger_and_tab_elements()
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        // 1. Visit dashboard without scan
        $response = $this->actingAs($user)->get(route('dashboard'));
        $response->assertStatus(200);

        // Assert scan trigger buttons exist
        $response->assertSee('id="btn-trigger-scan"', false);
        $response->assertSee('SCAN MARKET NOW', false);
        $response->assertSee('id="scan-progress-modal"', false);
        $response->assertSee('id="btn-dash-scan"', false);

        // 2. Create a mock completed scan to verify tabs
        $scan = StockScan::create([
            'scan_reference' => 'SCAN-TEST-TABS',
            'scan_date' => now()->toDateString(),
            'trigger_type' => 'manual',
            'initiated_by_user_id' => $user->id,
            'started_at' => now(),
            'completed_at' => now(),
            'market_direction' => 'BULLISH',
            'nifty_advances' => 35,
            'nifty_declines' => 15,
            'nifty_advance_percentage' => 70.0,
            'nifty_decline_percentage' => 30.0,
            'nifty_direction' => 'BULLISH',
            'nifty_condition_status' => 'PASS',
            'fno_advances' => 140,
            'fno_declines' => 60,
            'fno_advance_percentage' => 70.0,
            'fno_decline_percentage' => 30.0,
            'fno_direction' => 'BULLISH',
            'fno_condition_status' => 'PASS',
            'data_coverage_percentage' => 100.0,
            'is_direction_gate_passed' => true,
            'scan_status' => 'completed',
            'current_stage' => 'COMPLETED',
        ]);

        $scanResponse = $this->actingAs($user)->get(route('dashboard', ['scan_id' => $scan->id]));
        $scanResponse->assertStatus(200);

        // Assert tab buttons exist
        $scanResponse->assertSee('data-tab="tab-common"', false);
        $scanResponse->assertSee('data-tab="tab-m1"', false);
        $scanResponse->assertSee('data-tab="tab-m2"', false);
        $scanResponse->assertSee('data-tab="tab-m3"', false);
        $scanResponse->assertSee('data-tab="tab-rejected"', false);

        // Assert tab content panes exist
        $scanResponse->assertSee('id="tab-common"', false);
        $scanResponse->assertSee('id="tab-m1"', false);
        $scanResponse->assertSee('id="tab-m2"', false);
        $scanResponse->assertSee('id="tab-m3"', false);
        $scanResponse->assertSee('id="tab-rejected"', false);
    }

    public function test_method_1_tab_shows_initial_top_5_stocks_below_final_selected_top_2()
    {
        $user = User::factory()->create(['is_admin' => true]);

        $scan = StockScan::create([
            'scan_reference' => 'SCAN-TEST-M1-TOP5',
            'scan_date' => now()->toDateString(),
            'trigger_type' => 'manual',
            'initiated_by_user_id' => $user->id,
            'started_at' => now(),
            'completed_at' => now(),
            'market_direction' => 'BULLISH',
            'nifty_advances' => 35,
            'nifty_declines' => 15,
            'nifty_advance_percentage' => 70.0,
            'nifty_decline_percentage' => 30.0,
            'nifty_direction' => 'BULLISH',
            'nifty_condition_status' => 'PASS',
            'fno_advances' => 140,
            'fno_declines' => 60,
            'fno_advance_percentage' => 70.0,
            'fno_decline_percentage' => 30.0,
            'fno_direction' => 'BULLISH',
            'fno_condition_status' => 'PASS',
            'data_coverage_percentage' => 100.0,
            'is_direction_gate_passed' => true,
            'scan_status' => 'completed',
            'current_stage' => 'COMPLETED',
        ]);

        $symbols = [
            ['symbol' => 'M1ONE', 'rank' => 1, 'oi' => 25.0, 'price' => 6.5, 'selected' => false, 'status' => 'REJECTED', 'reason' => 'Absolute price movement (6.50%) exceeds 5.00% maximum threshold'],
            ['symbol' => 'M1TWO', 'rank' => 2, 'oi' => 22.0, 'price' => 2.1, 'selected' => true, 'status' => 'ELIGIBLE', 'reason' => null],
            ['symbol' => 'M1THREE', 'rank' => 3, 'oi' => 19.0, 'price' => -1.2, 'selected' => false, 'status' => 'REJECTED', 'reason' => 'Price movement (-1.20%) is non-positive in BULLISH market'],
            ['symbol' => 'M1FOUR', 'rank' => 4, 'oi' => 15.0, 'price' => 1.8, 'selected' => true, 'status' => 'ELIGIBLE', 'reason' => null],
            ['symbol' => 'M1FIVE', 'rank' => 5, 'oi' => 12.0, 'price' => 1.1, 'selected' => true, 'status' => 'ELIGIBLE', 'reason' => null],
        ];

        foreach ($symbols as $item) {
            $stock = Stock::create([
                'symbol' => $item['symbol'],
                'company_name' => $item['symbol'] . ' Ltd',
                'is_active' => true,
            ]);

            ScanCandidate::create([
                'stock_scan_id' => $scan->id,
                'method_number' => 1,
                'stock_id' => $stock->id,
                'ranking' => $item['rank'],
                'oi_change_percentage' => $item['oi'],
                'price_change_percentage' => $item['price'],
                'eligibility_status' => $item['status'],
                'rejection_reason' => $item['reason'],
                'selected' => $item['selected'],
            ]);
        }

        $response = $this->actingAs($user)->get(route('dashboard', ['scan_id' => $scan->id]));
        $response->assertStatus(200);

        $content = $response->getContent();
        $tabM1Start = strpos($content, 'id="tab-m1"');
        $tabM2Start = strpos($content, 'id="tab-m2"');
        $this->assertNotFalse($tabM1Start);
        $this->assertNotFalse($tabM2Start);

        $m1Html = substr($content, $tabM1Start, $tabM2Start - $tabM1Start);

        $finalHeadingPos = strpos($m1Html, 'Final Selected Stocks (In Market Direction)');
        $initialHeadingPos = strpos($m1Html, 'Initially Selected Top 5 Stocks (Ranked by OI Change %)');
        $this->assertNotFalse($finalHeadingPos);
        $this->assertNotFalse($initialHeadingPos);
        $this->assertLessThan($initialHeadingPos, $finalHeadingPos);

        // Initial top 5 section contains all 5 stocks and rejection reasons
        $initialSectionHtml = substr($m1Html, $initialHeadingPos);
        foreach ($symbols as $item) {
            $this->assertStringContainsString($item['symbol'], $initialSectionHtml);
            if ($item['reason'] !== null) {
                $this->assertStringContainsString($item['reason'], $initialSectionHtml);
            }
        }
    }
}
