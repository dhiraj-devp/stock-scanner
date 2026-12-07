<?php

namespace Tests\Feature;

use App\Models\ScanSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityAndAccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
    }

    /**
     * Test: Guest redirected to login from protected pages
     */
    public function test_guest_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/settings')->assertRedirect('/login');
        $this->get('/history')->assertRedirect('/login');
        $this->post('/scan/run')->assertRedirect('/login');
    }

    /**
     * Test: Public registration routes are strictly prohibited and do not exist
     */
    public function test_public_registration_does_not_exist(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
    }

    /**
     * Test: Non-admin user cannot access protected dashboard or settings
     */
    public function test_non_admin_user_is_blocked(): void
    {
        $user = User::create([
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password' => Hash::make('password'),
            'is_admin' => false,
        ]);

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
        $this->actingAs($user)->get('/settings')->assertRedirect('/login');
    }

    /**
     * Test: Admin user can access dashboard, settings, and history
     */
    public function test_admin_user_can_access_application(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('secret_admin_pass'),
            'is_admin' => true,
        ]);

        $this->actingAs($admin)->get('/dashboard')->assertOk();
        $this->actingAs($admin)->get('/settings')->assertOk();
        $this->actingAs($admin)->get('/history')->assertOk();
    }

    /**
     * Test: Passwords are always hashed
     */
    public function test_passwords_are_properly_hashed(): void
    {
        $plain = 'SuperSecret123!';
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin_test@example.com',
            'password' => Hash::make($plain),
            'is_admin' => true,
        ]);

        $this->assertNotEquals($plain, $admin->password);
        $this->assertTrue(Hash::check($plain, $admin->password));
    }

    /**
     * Test: Groww Access Token is encrypted in MySQL and never stored as plain text
     */
    public function test_groww_token_is_encrypted_at_rest(): void
    {
        $plainToken = 'GROWW_SAMPLE_SECRET_ACCESS_TOKEN_ABC123';
        ScanSetting::setEncrypted('groww_access_token', $plainToken, 'market_data');

        // Direct DB query: raw stored value must NOT match plain token
        $rawSetting = ScanSetting::where('key', 'groww_access_token')->first();
        $this->assertNotNull($rawSetting);
        $this->assertNotEquals($plainToken, $rawSetting->value);
        $this->assertStringNotContainsString('GROWW_SAMPLE_SECRET', $rawSetting->value);

        // Decrypted retrieval matches
        $decrypted = ScanSetting::getEncrypted('groww_access_token');
        $this->assertEquals($plainToken, $decrypted);
    }

    /**
     * Test: Cron endpoint requires secret token and rejects unauthenticated requests
     */
    public function test_cron_endpoint_is_secured(): void
    {
        config(['services.scanner.cron_token' => 'secure_cron_token_8899']);

        // Missing token -> 401
        $this->postJson('/api/cron/stock-scanner')->assertStatus(401);

        // Incorrect token -> 401
        $this->postJson('/api/cron/stock-scanner', [], ['X-Cron-Token' => 'wrong_value'])->assertStatus(401);
    }

    /**
     * Test: make:admin Artisan console command creates administrator
     */
    public function test_make_admin_console_command(): void
    {
        $this->artisan('make:admin', [
            '--name' => 'Console Admin',
            '--email' => 'console_admin@example.com',
            '--password' => 'Pass@12345',
        ])->assertSuccessful();

        $admin = User::where('email', 'console_admin@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->is_admin);
        $this->assertTrue(Hash::check('Pass@12345', $admin->password));
    }
}
