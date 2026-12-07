<?php

namespace Tests\Feature;

use App\Models\ScanSetting;
use App\Models\User;
use App\Services\MarketData\GrowwMarketDataProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GrowwCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
    }

    public function test_admin_can_save_groww_credentials_via_api(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_access_token' => 'sample_bearer_token_123456789',
            'groww_api_key' => 'sample_key_abc',
            'groww_api_secret' => 'sample_secret_xyz',
            'test_now' => false,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        // Verify encrypted storage in scan_settings
        $tokenSetting = ScanSetting::where('key', 'groww_access_token')->first();
        $this->assertNotNull($tokenSetting);
        $this->assertNotEquals('sample_bearer_token_123456789', $tokenSetting->value);
        $this->assertEquals('sample_bearer_token_123456789', Crypt::decryptString($tokenSetting->value));

        $keySetting = ScanSetting::where('key', 'groww_api_key')->first();
        $this->assertNotNull($keySetting);
        $this->assertEquals('sample_key_abc', Crypt::decryptString($keySetting->value));

        $secretSetting = ScanSetting::where('key', 'groww_api_secret')->first();
        $this->assertNotNull($secretSetting);
        $this->assertEquals('sample_secret_xyz', Crypt::decryptString($secretSetting->value));

        // Provider can retrieve credentials
        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('sample_bearer_token_123456789', $provider->getAccessToken());
        $this->assertEquals('sample_key_abc', $provider->getApiKey());
        $this->assertEquals('sample_secret_xyz', $provider->getApiSecret());
    }

    public function test_admin_can_save_with_api_key_and_secret_only_and_auto_generates_token(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'generated_bearer_token_abc_123',
                'token_type' => 'Bearer',
            ], 200),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 2950.50,
                    'day_change' => 25.00,
                    'day_change_perc' => 0.85,
                    'last_trade_time' => time(),
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        // Submit ONLY key and secret, no access token
        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'live_api_key_999',
            'groww_api_secret' => 'JBSWY3DPEHPK3PXP', // Base32 test secret
            'test_now' => true,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'status' => 'CONNECTED',
        ]);

        // Verify that access token was auto-generated, saved, and encrypted
        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('generated_bearer_token_abc_123', $provider->getAccessToken());
        $this->assertEquals('live_api_key_999', $provider->getApiKey());
        $this->assertEquals('JBSWY3DPEHPK3PXP', $provider->getApiSecret());

        $tokenStatus = $provider->checkTokenStatus();
        $this->assertTrue($tokenStatus['valid']);
    }

    public function test_check_token_status_auto_refreshes_expired_token_when_credentials_present(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'refreshed_daily_token_456',
            ], 200),
        ]);

        // Save key and secret, with an expired token update timestamp
        GrowwMarketDataProvider::saveCredentials('old_expired_token', 'stored_api_key', 'JBSWY3DPEHPK3PXP');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->subDays(2)->toDateTimeString());

        $provider = new GrowwMarketDataProvider();
        $status = $provider->checkTokenStatus();

        $this->assertTrue($status['valid']);
        $this->assertEquals('VALID', $status['status']);
        $this->assertEquals('refreshed_daily_token_456', $provider->getAccessToken());
    }

    public function test_artisan_groww_set_token_with_key_and_secret_only(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'artisan_generated_token_777',
            ], 200),
        ]);

        $this->artisan('groww:set-token', [
            '--key' => 'artisan_key_8888',
            '--secret' => 'JBSWY3DPEHPK3PXP',
            '--no-test' => true,
        ])->assertSuccessful();

        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('artisan_generated_token_777', $provider->getAccessToken());
        $this->assertEquals('artisan_key_8888', $provider->getApiKey());
        $this->assertEquals('JBSWY3DPEHPK3PXP', $provider->getApiSecret());
    }

    public function test_generate_groww_token_endpoint(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'endpoint_token_888',
            ], 200),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 2950.50,
                    'day_change' => 25.00,
                    'day_change_perc' => 0.85,
                    'last_trade_time' => time(),
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        GrowwMarketDataProvider::saveCredentials(null, 'test_key', 'JBSWY3DPEHPK3PXP');

        $response = $this->actingAs($admin)->postJson('/settings/groww/generate-token');
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'token' => 'endpoint_token_888',
        ]);
    }

    public function test_saving_credentials_always_succeeds_even_when_groww_returns_error_array(): void
    {
        // Mock Groww returning the exact nested error array returned during approval requirement
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'header' => null,
                'error' => [
                    'errorCode' => '403',
                    'errorMessage' => 'Session approval required before generating token',
                ],
                'response' => null,
            ], 403),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([], 401),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'sample_jwt_key_999',
            'groww_api_secret' => 'BO55XYZ123456789',
            'test_now' => true,
        ]);

        // MUST be 200 with success: true because credentials were saved to database!
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        // Verify credentials WERE saved in scan_settings!
        $this->assertEquals('sample_jwt_key_999', ScanSetting::getEncrypted('groww_api_key'));
        $this->assertEquals('BO55XYZ123456789', ScanSetting::getEncrypted('groww_api_secret'));

        // Verify last error is a clean string, NOT "Array to string conversion"
        $lastError = ScanSetting::get('groww_last_api_error');
        $this->assertStringNotContainsString('Array to string conversion', $lastError);
        $this->assertStringContainsString('Session approval required', $lastError);
    }
}
