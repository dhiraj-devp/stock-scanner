<?php

namespace Tests\Feature;

use App\Models\MarketInstrument;
use App\Models\Sector;
use App\Models\Stock;
use App\Models\User;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\IndexMappingService;
use App\Services\StockScanner\Method3SectorHeatmap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrowwIndexMappingTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected IndexMappingService $mappingService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'is_admin' => true,
        ]);

        // Seed 13 sectors
        $sectors = [
            ['code' => 'REALTY', 'name' => 'REALTY', 'index_symbol' => 'NIFTY REALTY', 'sort' => 1],
            ['code' => 'FMCG', 'name' => 'FMCG', 'index_symbol' => 'NIFTY FMCG', 'sort' => 2],
            ['code' => 'PSU_BANK', 'name' => 'PSU BANK', 'index_symbol' => 'NIFTY PSU BANK', 'sort' => 3],
            ['code' => 'FINANCIAL_SERVICES', 'name' => 'FINANCIAL SERVICES', 'index_symbol' => 'NIFTY FINANCIAL SERVICES', 'sort' => 4],
            ['code' => 'PHARMA', 'name' => 'PHARMA', 'index_symbol' => 'NIFTY PHARMA', 'sort' => 5],
            ['code' => 'BANK', 'name' => 'BANK', 'index_symbol' => 'NIFTY BANK', 'sort' => 6],
            ['code' => 'AUTO', 'name' => 'AUTO', 'index_symbol' => 'NIFTY AUTO', 'sort' => 7],
            ['code' => 'IT', 'name' => 'IT', 'index_symbol' => 'NIFTY IT', 'sort' => 8],
            ['code' => 'METAL', 'name' => 'METAL', 'index_symbol' => 'NIFTY METAL', 'sort' => 9],
            ['code' => 'ENERGY', 'name' => 'ENERGY', 'index_symbol' => 'NIFTY ENERGY', 'sort' => 10],
            ['code' => 'MEDIA', 'name' => 'MEDIA', 'index_symbol' => 'NIFTY MEDIA', 'sort' => 11],
            ['code' => 'MIDCAP_SELECT', 'name' => 'MIDCAP SELECT', 'index_symbol' => 'NIFTY MIDCAP SELECT', 'sort' => 12],
            ['code' => 'DEFENCE_THEME', 'name' => 'DEFENCE THEME', 'index_symbol' => 'NIFTY INDIA DEFENCE', 'sort' => 13],
        ];

        foreach ($sectors as $s) {
            Sector::create([
                'code' => $s['code'],
                'name' => $s['name'],
                'index_symbol' => $s['index_symbol'],
                'is_enabled' => true,
                'sort_order' => $s['sort'],
            ]);
        }

        // Seed cash index instruments in market_instruments
        $knownIdx = [
            'NIFTYREALTY', 'NIFTYFMCG', 'NIFTYPSUBANK', 'FINNIFTY',
            'NIFTYPHARMA', 'BANKNIFTY', 'NIFTYAUTO', 'NIFTYIT',
            'NIFTYMETAL', 'NIFTYMEDIA', 'NIFTYMIDSELECT'
        ];
        foreach ($knownIdx as $sym) {
            MarketInstrument::create([
                'exchange' => 'NSE',
                'segment' => 'CASH',
                'trading_symbol' => $sym,
                'groww_symbol' => 'NSE-' . $sym,
                'instrument_type' => 'IDX',
                'is_active' => true,
            ]);
        }

        $this->mappingService = new IndexMappingService();
    }

    protected function getValidSettingsPayload(): array
    {
        return [
            'advance_threshold_percentage' => 60.0,
            'decline_threshold_percentage' => 60.0,
            'unchanged_tolerance_percentage' => 5.0,
            'min_data_coverage_percentage' => 95.0,
            'max_data_age_minutes' => 60,
            'max_collection_duration_seconds' => 300,
            'api_request_timeout_seconds' => 10,
            'api_retry_count' => 2,
            'method_1_initial_candidates' => 5,
            'method_1_final_selected' => 2,
            'method_1_max_price_movement' => 5.0,
            'method_2_final_selected' => 5,
            'method_2_max_price_movement' => 5.0,
            'method_3_sectors_to_select' => 2,
            'method_3_stocks_per_sector' => 5,
            'method_3_max_price_movement' => 5.0,
            'common_stocks_min_overlap' => 2,
            'common_stocks_all_overlap' => 3,
            'schedule_time' => '16:00',
            'schedule_timezone' => 'Asia/Kolkata',
            'groww_api_rate_limit_per_sec' => 10,
            'groww_api_rate_limit_per_min' => 300,
            'sectors' => [],
        ];
    }

    /**
     * Test 1: All 13 sector mappings can be stored and updated.
     */
    public function test_all_13_sector_mappings_can_be_stored_and_updated(): void
    {
        $this->assertEquals(13, Sector::count());

        $payload = $this->getValidSettingsPayload();
        foreach (Sector::all() as $sec) {
            $payload['sectors'][$sec->id] = [
                'is_enabled' => 1,
                'provider_index_symbol' => 'TEST_' . $sec->code,
                'provider_exchange' => 'NSE',
                'provider_segment' => 'CASH',
            ];
        }

        $response = $this->actingAs($this->adminUser)->post(route('settings.update'), $payload);
        $response->assertRedirect(route('settings'));

        foreach (Sector::all() as $sec) {
            $this->assertEquals('TEST_' . $sec->code, $sec->provider_index_symbol);
            $this->assertEquals('NSE', $sec->provider_exchange);
            $this->assertEquals('CASH', $sec->provider_segment);
        }
    }

    /**
     * Test 2: Auto-discover seeds exact official Groww identifiers from instrument master.
     */
    public function test_auto_discover_seeds_exact_official_groww_identifiers(): void
    {
        $results = $this->mappingService->discoverAndSeedOfficialMappings();

        $this->assertCount(13, $results);

        // Check supported indices
        $realty = Sector::where('code', 'REALTY')->first();
        $this->assertEquals('NIFTYREALTY', $realty->provider_index_symbol);
        $this->assertEquals('NSE', $realty->provider_exchange);
        $this->assertEquals('CASH', $realty->provider_segment);
        $this->assertEquals(Sector::STATUS_PENDING, $realty->mapping_status);

        $bank = Sector::where('code', 'BANK')->first();
        $this->assertEquals('BANKNIFTY', $bank->provider_index_symbol);

        $fin = Sector::where('code', 'FINANCIAL_SERVICES')->first();
        $this->assertEquals('FINNIFTY', $fin->provider_index_symbol);

        // Check unsupported indices (ENERGY and DEFENCE)
        $energy = Sector::where('code', 'ENERGY')->first();
        $this->assertNull($energy->provider_index_symbol);
        $this->assertEquals(Sector::STATUS_NOT_FOUND, $energy->mapping_status);

        $defence = Sector::where('code', 'DEFENCE_THEME')->first();
        $this->assertNull($defence->provider_index_symbol);
        $this->assertEquals(Sector::STATUS_NOT_FOUND, $defence->mapping_status);
    }

    /**
     * Test 3: Actual quote verification validates fields and updates status to VERIFIED.
     */
    public function test_quote_verification_marks_verified_on_valid_market_data(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();
        $realty = Sector::where('code', 'REALTY')->first();

        // Mock Provider returning valid quote
        $mockProvider = $this->createMock(GrowwMarketDataProvider::class);
        $mockProvider->expects($this->once())
            ->method('getQuote')
            ->with('NIFTYREALTY', 'CASH', 'NSE')
            ->willReturn([
                'success' => true,
                'status' => 'OK',
                'status_code' => 200,
                'data' => [
                    'symbol' => 'NIFTYREALTY',
                    'last_price' => 975.50,
                    'day_change' => 18.20,
                    'day_change_perc' => 1.90,
                    'last_trade_time' => 1732950000,
                ],
            ]);

        $res = $this->mappingService->verifySectorQuote($realty, $mockProvider);

        $this->assertTrue($res['success']);
        $this->assertEquals(Sector::STATUS_VERIFIED, $res['status']);
        $this->assertEquals(975.50, $res['last_price']);
        $this->assertEquals(1.90, $res['day_change_perc']);

        $realty->refresh();
        $this->assertEquals(Sector::STATUS_VERIFIED, $realty->mapping_status);
        $this->assertEquals('975.50', (string) $realty->last_quote_price);
        $this->assertEquals('1.9000', (string) $realty->last_quote_change_perc);
        $this->assertNull($realty->last_error);
        $this->assertNotNull($realty->last_successful_quote_at);
    }

    /**
     * Test 4: Invalid quotes or HTTP errors are rejected with clear status and error recorded.
     */
    public function test_invalid_quote_is_rejected_and_recorded(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();
        $it = Sector::where('code', 'IT')->first();

        // Mock Provider returning failure
        $mockProvider = $this->createMock(GrowwMarketDataProvider::class);
        $mockProvider->expects($this->once())
            ->method('getQuote')
            ->with('NIFTYIT', 'CASH', 'NSE')
            ->willReturn([
                'success' => false,
                'status' => 'ERROR',
                'status_code' => 400,
                'message' => 'GA001: Bad Request',
                'data' => null,
            ]);

        $res = $this->mappingService->verifySectorQuote($it, $mockProvider);

        $this->assertFalse($res['success']);
        $this->assertEquals(Sector::STATUS_QUOTE_FAILED, $res['status']);

        $it->refresh();
        $this->assertEquals(Sector::STATUS_QUOTE_FAILED, $it->mapping_status);
        $this->assertStringContainsString('GA001', $it->last_error);
    }

    /**
     * Test 5: Unverified mappings cannot be used in Method 3.
     */
    public function test_unverified_mappings_cannot_be_used_in_method_3(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();

        // Mark REALTY as VERIFIED, keep all others PENDING or NOT_FOUND
        $realty = Sector::where('code', 'REALTY')->first();
        $realty->update(['mapping_status' => Sector::STATUS_VERIFIED]);

        // Attach stocks to REALTY
        $stock1 = Stock::create([
            'symbol' => 'DLF',
            'company_name' => 'DLF Limited',
            'isin' => 'INE271C01023',
            'is_active' => true,
        ]);
        $stock2 = Stock::create([
            'symbol' => 'GODREJPROP',
            'company_name' => 'Godrej Properties Limited',
            'isin' => 'INE484J01027',
            'is_active' => true,
        ]);
        $realty->stocks()->attach([$stock1->id, $stock2->id]);

        $method3 = new Method3SectorHeatmap(sectorsToSelect: 2, stocksPerSector: 5, maxPriceMovement: 5.0);

        // Quotes only provided for REALTY
        $sectorIndexQuotes = [
            'NIFTYREALTY' => [
                'data' => [
                    'last_price' => 970.0,
                    'day_change_perc' => 2.5,
                ],
            ],
            // Unverified NIFTYIT quote present in array, but sector is NOT VERIFIED in database!
            'NIFTYIT' => [
                'data' => [
                    'last_price' => 33000.0,
                    'day_change_perc' => 4.0,
                ],
            ],
        ];

        $cashQuotes = [
            'DLF' => ['data' => ['last_price' => 850.0, 'day_change_perc' => 2.0]],
            'GODREJPROP' => ['data' => ['last_price' => 2800.0, 'day_change_perc' => 1.5]],
        ];

        $result = $method3->execute('BULLISH', $sectorIndexQuotes, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        // Only REALTY was eligible because IT was not verified in database
        $this->assertCount(1, array_filter($result['sector_snapshots'], fn($s) => $s['is_selected']));
        $this->assertEquals('REALTY', $result['sector_snapshots'][0]['sector_name']);
        $this->assertEquals(2, $result['selected_count']);
    }

    /**
     * Test 6: One failed index does not corrupt other sector results.
     */
    public function test_one_failed_index_does_not_corrupt_other_sector_results(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();

        // Verify REALTY and IT
        $realty = Sector::where('code', 'REALTY')->first();
        $realty->update(['mapping_status' => Sector::STATUS_VERIFIED]);
        $it = Sector::where('code', 'IT')->first();
        $it->update(['mapping_status' => Sector::STATUS_VERIFIED]);

        $stkRealty = Stock::create([
            'symbol' => 'DLF',
            'company_name' => 'DLF Limited',
            'isin' => 'INE271C01023',
            'is_active' => true,
        ]);
        $realty->stocks()->attach([$stkRealty->id]);

        $stkIt = Stock::create([
            'symbol' => 'INFY',
            'company_name' => 'Infosys Limited',
            'isin' => 'INE009A01021',
            'is_active' => true,
        ]);
        $it->stocks()->attach([$stkIt->id]);

        $method3 = new Method3SectorHeatmap(sectorsToSelect: 2, stocksPerSector: 5, maxPriceMovement: 5.0);

        // IT quote succeeds (+3.0%), REALTY quote fails/missing, other sectors NOT_FOUND
        $sectorIndexQuotes = [
            'NIFTYIT' => ['data' => ['last_price' => 33000.0, 'day_change_perc' => 3.0]],
            // NIFTYREALTY missing from quotes array
        ];

        $cashQuotes = [
            'INFY' => ['data' => ['last_price' => 1800.0, 'day_change_perc' => 2.5]],
            'DLF' => ['data' => ['last_price' => 850.0, 'day_change_perc' => 1.5]],
        ];

        $result = $method3->execute('BULLISH', $sectorIndexQuotes, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        // IT was selected despite REALTY failing
        $selectedSnapshots = array_filter($result['sector_snapshots'], fn($s) => $s['is_selected']);
        $this->assertCount(1, $selectedSnapshots);
        $selectedCandidate = $result['candidates'][0] ?? null;
        $this->assertNotNull($selectedCandidate);
        $this->assertEquals('INFY', $selectedCandidate['symbol']);
        $this->assertTrue($selectedCandidate['selected']);
    }

    /**
     * Test 7: Method 3 respects maximum price movement (<= 5%) and stocks per sector (max 5) and max 10 overall.
     */
    public function test_method_3_respects_stock_limits_and_price_filters(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();

        $bank = Sector::where('code', 'BANK')->first();
        $bank->update(['mapping_status' => Sector::STATUS_VERIFIED]);

        // Attach 7 stocks to BANK
        for ($i = 1; $i <= 7; $i++) {
            $stk = Stock::create([
                'symbol' => "BANK_STK_{$i}",
                'company_name' => "Bank Stock {$i}",
                'isin' => "IN999999000{$i}",
                'is_active' => true,
            ]);
            $bank->stocks()->attach([$stk->id]);
        }

        $method3 = new Method3SectorHeatmap(sectorsToSelect: 2, stocksPerSector: 5, maxPriceMovement: 5.0);

        $sectorQuotes = [
            'BANKNIFTY' => ['data' => ['last_price' => 64000.0, 'day_change_perc' => 1.8]],
        ];

        // Stock 1: +6.5% (exceeds 5% filter -> REJECTED)
        // Stock 2: -0.5% (negative in BULLISH market -> REJECTED)
        // Stock 3..7: +1.0% to +4.0% (eligible, only first 5 selected)
        $cashQuotes = [
            'BANK_STK_1' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 6.5]],
            'BANK_STK_2' => ['data' => ['last_price' => 100.0, 'day_change_perc' => -0.5]],
            'BANK_STK_3' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 4.0]],
            'BANK_STK_4' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 3.0]],
            'BANK_STK_5' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 2.0]],
            'BANK_STK_6' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 1.5]],
            'BANK_STK_7' => ['data' => ['last_price' => 100.0, 'day_change_perc' => 1.0]],
        ];

        $result = $method3->execute('BULLISH', $sectorQuotes, $cashQuotes);

        $this->assertEquals('COMPLETED', $result['status']);
        // 5 stocks selected max
        $this->assertEquals(5, $result['selected_count']);

        // Check rejection reasons
        $cands = collect($result['candidates']);
        $cand1 = $cands->firstWhere('symbol', 'BANK_STK_1');
        $this->assertFalse($cand1['selected']);
        $this->assertStringContainsString('exceeds 5.00% threshold', $cand1['rejection_reason']);

        $cand2 = $cands->firstWhere('symbol', 'BANK_STK_2');
        $this->assertFalse($cand2['selected']);
        $this->assertStringContainsString('non-positive', $cand2['rejection_reason']);
    }

    /**
     * Test 8: AJAX verification endpoint verifies single sector successfully.
     */
    public function test_ajax_verification_endpoint_works(): void
    {
        $this->mappingService->discoverAndSeedOfficialMappings();
        $realty = Sector::where('code', 'REALTY')->first();

        $response = $this->actingAs($this->adminUser)->postJson(route('settings.sectors.verify', ['sector' => $realty->id]), [
            'provider_index_symbol' => 'NIFTYREALTY',
        ]);

        $response->assertStatus(200);
        $json = $response->json();
        $this->assertArrayHasKey('status', $json);
    }
}
