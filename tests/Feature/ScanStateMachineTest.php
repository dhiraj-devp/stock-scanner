<?php

namespace Tests\Feature;

use App\Models\MarketUniverse;
use App\Models\ScannerExecutionLog;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\Sector;
use App\Models\Stock;
use App\Models\StockScan;
use App\Models\User;
use App\Services\StockScanner\ScannerLogger;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanStateMachineTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'is_admin' => true,
        ]);

        // Seed 13 sectors
        $sectors = [
            'Nifty Auto', 'Nifty Bank', 'Nifty Financial Services', 'Nifty FMCG',
            'Nifty Healthcare', 'Nifty IT', 'Nifty Media', 'Nifty Metal',
            'Nifty Pharma', 'Nifty Private Bank', 'Nifty PSU Bank', 'Nifty Realty', 'Nifty Consumer Durables'
        ];
        foreach ($sectors as $idx => $sec) {
            Sector::create([
                'name' => $sec,
                'code' => strtoupper(str_replace(' ', '_', $sec)),
                'index_symbol' => strtoupper($sec),
                'is_enabled' => true,
                'sort_order' => $idx + 1,
            ]);
        }

        // Seed stocks & universes
        for ($i = 1; $i <= 55; $i++) {
            $sym = "STOCK{$i}";
            $stock = Stock::create([
                'symbol' => $sym,
                'company_name' => "Company {$i}",
                'isin' => "IN999999" . sprintf('%04d', $i),
                'is_active' => true,
            ]);

            if ($i <= 50) {
                MarketUniverse::create([
                    'universe_type' => 'NIFTY50',
                    'stock_id' => $stock->id,
                    'symbol' => $sym,
                    'is_active' => true,
                ]);
            }

            MarketUniverse::create([
                'universe_type' => 'FNO',
                'stock_id' => $stock->id,
                'symbol' => $sym,
                'is_active' => true,
            ]);
        }
    }

    public function test_scanner_logger_redacts_sensitive_credentials(): void
    {
        $logger = new ScannerLogger();

        $sensitiveData = [
            'Authorization' => 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.secret_token_123',
            'groww_api_key' => 'my-super-secret-api-key',
            'groww_api_secret' => 'topsecret123',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'normal_field' => 'NSE_RELIANCE',
            'nested' => [
                'access_token' => 'token_abc',
                'password' => 'secret_pass',
                'symbol' => 'TCS',
            ],
        ];

        $redacted = $logger->redactSensitiveData($sensitiveData);

        $this->assertEquals('[REDACTED]', $redacted['Authorization']);
        $this->assertEquals('[REDACTED]', $redacted['groww_api_key']);
        $this->assertEquals('[REDACTED]', $redacted['groww_api_secret']);
        $this->assertEquals('[REDACTED]', $redacted['totp_secret']);
        $this->assertEquals('NSE_RELIANCE', $redacted['normal_field']);
        $this->assertEquals('[REDACTED]', $redacted['nested']['access_token']);
        $this->assertEquals('[REDACTED]', $redacted['nested']['password']);
        $this->assertEquals('TCS', $redacted['nested']['symbol']);
    }

    public function test_scanner_logger_persists_log_entry_to_database(): void
    {
        $logger = new ScannerLogger();
        $log = $logger->info('API_REQUEST', 'Testing quote fetch', [
            'symbol' => 'RELIANCE',
            'duration_ms' => 450,
            'response_status' => 200,
        ]);

        $this->assertNotNull($log);
        $this->assertDatabaseHas('scanner_execution_logs', [
            'id' => $log->id,
            'log_level' => 'INFO',
            'log_category' => 'API_REQUEST',
            'symbol' => 'RELIANCE',
            'duration_ms' => 450,
            'response_status' => 200,
        ]);
    }

    public function test_start_scan_initializes_state_machine(): void
    {
        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->startScan('manual');

        $this->assertEquals('running', $scan->scan_status);
        $this->assertEquals(StockScan::STAGE_1_INITIALIZATION, $scan->execution_stage);
        $this->assertNotNull($scan->started_at);
        $this->assertDatabaseHas('stock_scans', [
            'id' => $scan->id,
            'execution_stage' => StockScan::STAGE_1_INITIALIZATION,
        ]);
    }

    public function test_state_machine_advances_stage_by_stage_via_process_next(): void
    {
        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->startScan('manual');

        // Stage 1 -> Stage 2
        $res1 = $orchestrator->processNextStage($scan);
        $scan->refresh();
        $this->assertTrue($res1['success']);
        $this->assertEquals(StockScan::STAGE_2_AUTH_VALIDATION, $scan->execution_stage);

        // Stage 2 -> Stage 3 (testing with mock bypass)
        $res2 = $orchestrator->processNextStage($scan, []);
        $scan->refresh();
        $this->assertTrue($res2['success']);
        $this->assertEquals(StockScan::STAGE_3_UNIVERSE_VALIDATION, $scan->execution_stage);

        // Stage 3 -> Stage 4
        $res3 = $orchestrator->processNextStage($scan);
        $scan->refresh();
        $this->assertTrue($res3['success']);
        $this->assertEquals(StockScan::STAGE_4_MARKET_DATA_COLLECTION, $scan->execution_stage);
        $this->assertTrue($scan->total_symbols_count > 0);
        $this->assertTrue($scan->total_batches > 0);
    }

    public function test_retry_scan_resumes_interrupted_state(): void
    {
        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->startScan('manual');

        // Move to Stage 3
        $scan->update([
            'execution_stage' => StockScan::STAGE_3_UNIVERSE_VALIDATION,
            'scan_status' => 'failed',
            'error_message' => 'Simulated network failure',
        ]);

        $res = $orchestrator->retryScan($scan);
        $scan->refresh();

        $this->assertEquals('running', $scan->scan_status);
        $this->assertNull($scan->error_message);
        $this->assertEquals(1, $scan->retry_count);
        $this->assertNotNull($scan->resumed_at);
    }

    public function test_web_routes_chunked_scan_endpoints(): void
    {
        $this->actingAs($this->adminUser);

        // POST /scan/start
        $startRes = $this->postJson('/scan/start');
        $startRes->assertStatus(200);
        $startRes->assertJsonStructure([
            'success',
            'scan_id',
            'scan_reference',
            'scan_status',
            'execution_stage',
            'stages',
        ]);

        $scanId = $startRes->json('scan_id');
        $scan = StockScan::findOrFail($scanId);

        // GET /scan/{scan}/status
        $statusRes = $this->getJson("/scan/{$scanId}/status");
        $statusRes->assertStatus(200);
        $statusRes->assertJson([
            'scan_id' => $scanId,
            'scan_status' => 'running',
        ]);

        // POST /scan/{scan}/process-next
        $nextRes = $this->postJson("/scan/{$scanId}/process-next");
        $nextRes->assertStatus(200);
        $nextRes->assertJsonStructure([
            'success',
            'execution_stage',
            'progress_percentage',
        ]);

        // POST /scan/{scan}/retry
        $scan->update(['scan_status' => 'failed', 'error_message' => 'Temporary test error']);
        $retryRes = $this->postJson("/scan/{$scanId}/retry");
        $retryRes->assertStatus(200);
        $scan->refresh();
        $this->assertEquals('running', $scan->scan_status);
    }

    public function test_logs_endpoints_and_export(): void
    {
        $this->actingAs($this->adminUser);

        // Create dummy log
        $logger = new ScannerLogger();
        $logger->info('SYSTEM', 'Unit test log message for export testing', ['symbol' => 'INFY']);

        // GET /logs view
        $viewRes = $this->get('/logs');
        $viewRes->assertStatus(200);
        $viewRes->assertSee('Live Scanner Logging');

        // GET /logs/data JSON API
        $dataRes = $this->getJson('/logs/data');
        $dataRes->assertStatus(200);
        $dataRes->assertJsonStructure([
            'success',
            'data',
            'total',
        ]);

        // GET /logs/download/json
        $jsonExport = $this->get('/logs/download/json');
        $jsonExport->assertStatus(200);
        $this->assertStringContainsString('application/json', $jsonExport->headers->get('Content-Type'));

        // GET /logs/download/txt
        $txtExport = $this->get('/logs/download/txt');
        $txtExport->assertStatus(200);
        $this->assertStringContainsString('text/plain', $txtExport->headers->get('Content-Type'));

        // DELETE /logs/clear
        $clearRes = $this->deleteJson('/logs/clear');
        $clearRes->assertStatus(200);
        $this->assertEquals(0, ScannerExecutionLog::count());
    }
}
