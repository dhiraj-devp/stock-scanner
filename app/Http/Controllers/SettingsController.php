<?php

namespace App\Http\Controllers;

use App\Models\MarketHoliday;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Sector;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\IndexMappingService;
use App\Services\MarketData\UniverseManager;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    protected GrowwMarketDataProvider $provider;
    protected UniverseManager $universeManager;

    public function __construct(GrowwMarketDataProvider $provider, UniverseManager $universeManager)
    {
        $this->provider = $provider;
        $this->universeManager = $universeManager;
    }

    public function index(): View
    {
        $settings = ScanSetting::all()->keyBy('key');
        $sectors = Sector::orderBy('sort_order')->get();
        $holidays = MarketHoliday::orderBy('holiday_date')->get();

        $nifty50Count = MarketUniverse::where('universe_type', 'NIFTY50')->where('is_active', true)->count();
        $fnoCount = MarketUniverse::where('universe_type', 'FNO')->where('is_active', true)->count();

        $tokenStatus = $this->provider->checkTokenStatus();
        $hasToken = !empty($this->provider->getAccessToken());
        $hasKey = !empty($this->provider->getApiKey());
        $hasSecret = !empty($this->provider->getApiSecret());

        $diagnostics = [
            'php_version' => PHP_VERSION,
            'max_execution_time' => ini_get('max_execution_time') . 's',
            'memory_limit' => ini_get('memory_limit'),
            'curl_version' => extension_loaded('curl') ? curl_version()['version'] : 'N/A',
            'openssl_version' => OPENSSL_VERSION_TEXT,
            'ist_time' => Carbon::now('Asia/Kolkata')->format('d M Y, h:i:s A'),
            'instruments_count' => \App\Models\MarketInstrument::count(),
            'last_sync' => ScanSetting::get('groww_last_master_sync', 'Never'),
            'lock_status' => \App\Models\ScanLock::where('expires_at', '>', Carbon::now('Asia/Kolkata'))->exists() ? 'LOCKED' : 'UNLOCKED',
        ];

        return view('settings.index', [
            'settings' => $settings,
            'sectors' => $sectors,
            'holidays' => $holidays,
            'nifty50Count' => $nifty50Count,
            'fnoCount' => $fnoCount,
            'tokenStatus' => $tokenStatus,
            'hasToken' => $hasToken,
            'hasKey' => $hasKey,
            'hasSecret' => $hasSecret,
            'diagnostics' => $diagnostics,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // A. Market Direction
            'advance_threshold_percentage' => ['required', 'numeric', 'min:50', 'max:100'],
            'decline_threshold_percentage' => ['required', 'numeric', 'min:50', 'max:100'],
            'exclude_unchanged' => ['nullable'],
            'unchanged_tolerance_percentage' => ['required', 'numeric', 'min:0', 'max:5'],
            'both_universes_must_agree' => ['nullable'],
            'min_data_coverage_percentage' => ['required', 'numeric', 'min:50', 'max:100'],
            'max_data_age_minutes' => ['required', 'integer', 'min:1'],
            'max_collection_duration_seconds' => ['required', 'integer', 'min:5'],
            'api_request_timeout_seconds' => ['required', 'integer', 'min:1'],
            'api_retry_count' => ['required', 'integer', 'min:0', 'max:5'],

            // B. Method 1
            'method_1_enabled' => ['nullable'],
            'method_1_initial_candidates' => ['required', 'integer', 'min:1', 'max:20'],
            'method_1_final_selected' => ['required', 'integer', 'min:1', 'max:10'],
            'method_1_max_price_movement' => ['required', 'numeric', 'min:0.5', 'max:20'],
            'method_1_replace_rejected' => ['nullable'],

            // C. Method 2
            'method_2_enabled' => ['nullable'],
            'method_2_final_selected' => ['required', 'integer', 'min:1', 'max:20'],
            'method_2_max_price_movement' => ['required', 'numeric', 'min:0.5', 'max:20'],

            // D. Method 3
            'method_3_enabled' => ['nullable'],
            'method_3_sectors_to_select' => ['required', 'integer', 'min:1', 'max:10'],
            'method_3_stocks_per_sector' => ['required', 'integer', 'min:1', 'max:10'],
            'method_3_max_price_movement' => ['required', 'numeric', 'min:0.5', 'max:20'],

            // E. Common Stocks
            'common_stocks_min_overlap' => ['required', 'integer', 'min:2', 'max:3'],
            'common_stocks_all_overlap' => ['required', 'integer', 'min:2', 'max:3'],
            'common_stocks_deduplicate' => ['nullable'],

            // F. Schedule
            'schedule_auto_scan_enabled' => ['nullable'],
            'schedule_time' => ['required', 'string'],
            'schedule_timezone' => ['required', 'string'],
            'manual_scan_enabled' => ['nullable'],

            // G. Market Data / Groww Token
            'groww_access_token' => ['nullable', 'string'],
            'groww_api_rate_limit_per_sec' => ['required', 'integer', 'min:1', 'max:20'],
            'groww_api_rate_limit_per_min' => ['required', 'integer', 'min:10', 'max:600'],

            // H. Intraday Signal Strategies
            'intraday_strategy1_combined_formula' => ['nullable', 'in:PENDING_CONFIRMATION,NET_C1_OPEN_TO_C2_CLOSE,SUM_OF_CANDLE_MOVES'],
            'intraday_market_direction_mode' => ['nullable', 'in:SYNC_SCHEDULED_SCANS_LOCK_0930,FIXED_FIRST_SCAN_0920,REFRESH_EVERY_5_MIN'],

            // Sectors config
            'sectors' => ['nullable', 'array'],
        ]);

        // Save simple scalar settings
        $booleanFields = [
            'exclude_unchanged',
            'both_universes_must_agree',
            'method_1_enabled',
            'method_1_replace_rejected',
            'method_2_enabled',
            'method_3_enabled',
            'common_stocks_deduplicate',
            'schedule_auto_scan_enabled',
            'manual_scan_enabled',
        ];

        foreach ($booleanFields as $bf) {
            ScanSetting::set($bf, $request->has($bf) ? '1' : '0');
        }

        $scalarFields = [
            'advance_threshold_percentage',
            'decline_threshold_percentage',
            'unchanged_tolerance_percentage',
            'min_data_coverage_percentage',
            'max_data_age_minutes',
            'max_collection_duration_seconds',
            'api_request_timeout_seconds',
            'api_retry_count',
            'method_1_initial_candidates',
            'method_1_final_selected',
            'method_1_max_price_movement',
            'method_2_final_selected',
            'method_2_max_price_movement',
            'method_3_sectors_to_select',
            'method_3_stocks_per_sector',
            'method_3_max_price_movement',
            'common_stocks_min_overlap',
            'common_stocks_all_overlap',
            'schedule_time',
            'schedule_timezone',
            'groww_api_rate_limit_per_sec',
            'groww_api_rate_limit_per_min',
            'intraday_strategy1_combined_formula',
            'intraday_market_direction_mode',
        ];

        foreach ($scalarFields as $sf) {
            if (isset($data[$sf])) {
                ScanSetting::set($sf, $data[$sf]);
            }
        }

        // Handle Groww access token encryption
        if (!empty($data['groww_access_token'])) {
            ScanSetting::setEncrypted('groww_access_token', $data['groww_access_token'], 'market_data');
            ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');
            ScanSetting::set('groww_last_connection_status', 'TOKEN_UPDATED', 'market_data');
        }

        // Update Sectors enable/disable and provider index mappings
        if (isset($data['sectors']) && is_array($data['sectors'])) {
            foreach ($data['sectors'] as $secId => $secData) {
                Sector::where('id', $secId)->update([
                    'is_enabled' => !empty($secData['is_enabled']),
                    'provider_index_symbol' => !empty($secData['provider_index_symbol']) ? strtoupper(trim($secData['provider_index_symbol'])) : null,
                    'provider_exchange' => !empty($secData['provider_exchange']) ? strtoupper(trim($secData['provider_exchange'])) : 'NSE',
                    'provider_segment' => !empty($secData['provider_segment']) ? strtoupper(trim($secData['provider_segment'])) : 'CASH',
                ]);
            }
        }

        return redirect()->route('settings')->with('success', 'Settings updated successfully.');
    }

    /**
     * Dedicated, quick endpoint to set and verify Groww API credentials.
     * Easily supports saving API Key & Secret Token only, and auto-generating the access token.
     */
    public function saveGrowwCredentials(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'groww_access_token' => ['nullable', 'string'],
            'groww_api_key' => ['nullable', 'string'],
            'groww_api_secret' => ['nullable', 'string'],
            'test_now' => ['nullable'],
        ]);

        $submittedToken = !empty($data['groww_access_token']) ? trim($data['groww_access_token']) : null;
        $submittedKey = !empty($data['groww_api_key']) ? trim($data['groww_api_key']) : null;
        $submittedSecret = !empty($data['groww_api_secret']) ? trim($data['groww_api_secret']) : null;

        // Preserve existing stored key/secret if not passed in this submission
        $effectiveKey = $submittedKey ?? ScanSetting::getEncrypted('groww_api_key');
        $effectiveSecret = $submittedSecret ?? ScanSetting::getEncrypted('groww_api_secret');

        if (empty($submittedToken) && empty($effectiveKey) && empty($effectiveSecret)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide your Groww API Key and Secret Token (or Bearer token) to save.',
                ], 422);
            }
            return back()->with('error', 'Please provide Groww credentials to save.');
        }

        // Save credentials encrypted in MySQL scan_settings
        GrowwMarketDataProvider::saveCredentials(
            $submittedToken,
            $effectiveKey,
            $effectiveSecret
        );

        $provider = new GrowwMarketDataProvider();
        $tokenExchangeResult = null;

        // If user provided or has Key & Secret, and no explicit direct token was entered, attempt exchange
        if (empty($submittedToken) && !empty($effectiveKey) && !empty($effectiveSecret)) {
            $tokenExchangeResult = $provider->generateAccessTokenFromCredentials(
                $effectiveKey,
                $effectiveSecret
            );
        }

        $testResult = null;
        if ($request->boolean('test_now', true)) {
            $testResult = $provider->testConnection();
        }

        $status = ScanSetting::get('groww_last_connection_status', 'TOKEN_UPDATED');
        $msg = 'Groww API credentials saved successfully in database.';

        if ($tokenExchangeResult) {
            if ($tokenExchangeResult['success']) {
                $msg .= ' Access token generated automatically from API Key & Secret.';
            } else {
                $msg .= ' Note: ' . ($tokenExchangeResult['message'] ?? 'Token exchange pending');
            }
        }

        if ($testResult && $testResult['success']) {
            $msg .= ' Connection probe verified: CONNECTED.';
        } elseif ($testResult && !$testResult['success']) {
            $msg .= ' Probe: ' . ($testResult['message'] ?? 'Check credentials validity');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'status' => $status,
                'token_exchange' => $tokenExchangeResult,
                'test_result' => $testResult,
            ]);
        }

        return back()->with('success', $msg);
    }

    /**
     * Programmatically generate / refresh Groww access token from saved API Key and Secret.
     */
    public function generateGrowwToken(): JsonResponse
    {
        $result = $this->provider->generateAccessTokenFromCredentials();
        if ($result['success']) {
            $probe = $this->provider->testConnection();
            $result['probe'] = $probe;
        }
        return response()->json($result);
    }

    public function testGrowwConnection(): JsonResponse
    {
        $result = $this->provider->testConnection();
        return response()->json($result);
    }

    public function syncInstrumentMaster(): JsonResponse
    {
        $result = $this->provider->syncInstrumentMaster();
        if ($result['success']) {
            $fnoSync = $this->universeManager->syncFnoUniverseFromInstruments();
            $result['fno_universe_synced'] = $fnoSync['eligible_count'];
        }
        return response()->json($result);
    }

    public function uploadNifty50(Request $request): RedirectResponse
    {
        $request->validate([
            'nifty50_csv' => ['required', 'file', 'mimes:csv,txt'],
        ]);

        $file = $request->file('nifty50_csv');
        $result = $this->universeManager->importNifty50Csv($file->getRealPath());

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }

        return back()->with('error', $result['message']);
    }

    public function addHoliday(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'holiday_date' => ['required', 'date', 'unique:market_holidays,holiday_date'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        MarketHoliday::create([
            'holiday_date' => $data['holiday_date'],
            'description' => $data['description'],
            'is_trading_holiday' => true,
        ]);

        return back()->with('success', "Added market holiday: {$data['description']}");
    }

    public function deleteHoliday(int $id): RedirectResponse
    {
        MarketHoliday::findOrFail($id)->delete();
        return back()->with('success', 'Market holiday removed.');
    }

    /**
     * AJAX endpoint to test and verify a single sector index quote via Groww API.
     */
    public function verifySector(Request $request, Sector $sector, IndexMappingService $mappingService): JsonResponse
    {
        if ($request->has('provider_index_symbol')) {
            $sym = trim((string) $request->input('provider_index_symbol'));
            $sector->provider_index_symbol = $sym ? strtoupper($sym) : null;
            $sector->save();
        }

        $result = $mappingService->verifySectorQuote($sector);
        return response()->json($result);
    }

    /**
     * AJAX endpoint to verify all 13 sector index quotes sequentially.
     */
    public function verifyAllSectors(IndexMappingService $mappingService): JsonResponse
    {
        $results = $mappingService->verifyAllSectors();
        $verifiedCount = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === Sector::STATUS_VERIFIED));
        $totalCount = count($results);

        return response()->json([
            'success' => true,
            'message' => "Verification completed: {$verifiedCount} of {$totalCount} sector indices verified with live quotes.",
            'verified_count' => $verifiedCount,
            'total_count' => $totalCount,
            'sectors' => $results,
        ]);
    }

    /**
     * Auto-discover official index mappings from downloaded instrument master.
     */
    public function autoDiscoverSectors(IndexMappingService $mappingService): JsonResponse
    {
        $results = $mappingService->discoverAndSeedOfficialMappings();
        return response()->json([
            'success' => true,
            'message' => 'Official Groww instrument mappings auto-discovered from instrument master.',
            'results' => $results,
        ]);
    }
}
