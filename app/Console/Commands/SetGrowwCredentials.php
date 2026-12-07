<?php

namespace App\Console\Commands;

use App\Models\ScanSetting;
use App\Services\MarketData\GrowwMarketDataProvider;
use Illuminate\Console\Command;

class SetGrowwCredentials extends Command
{
    protected $signature = 'groww:set-token 
                            {token? : Groww Bearer access token} 
                            {--key= : Groww API Key} 
                            {--secret= : Groww API Secret / Secret Token} 
                            {--no-test : Skip immediate connection health test}';

    protected $aliases = ['groww:token', 'groww:set-credentials', 'groww:credentials'];

    protected $description = 'Quickly set, encrypt, and verify Groww Trading API key, secret token, and access token';

    public function handle(GrowwMarketDataProvider $provider): int
    {
        $token = $this->argument('token');
        $key = $this->option('key');
        $secret = $this->option('secret');

        // Interactive mode if no argument or options provided
        if (empty($token) && empty($key) && empty($secret)) {
            $choice = $this->choice(
                'How would you like to configure Groww Trading API?',
                [
                    'Groww API Key & Secret Token (Automated daily token - Recommended)',
                    'Direct Bearer Access Token'
                ],
                0
            );

            if ($choice === 'Direct Bearer Access Token') {
                $token = $this->secret('Enter Groww Access Token (Bearer):');
            } else {
                $key = $this->ask('Enter Groww API Key:');
                $secret = $this->secret('Enter Groww API Secret / Secret Token:');
            }
        }

        if (empty($token) && empty($key) && empty($secret)) {
            $this->error('No credentials entered. Aborted.');
            return self::FAILURE;
        }

        $this->info('Encrypting and saving Groww credentials in MySQL scan_settings...');
        GrowwMarketDataProvider::saveCredentials($token, $key, $secret);
        $this->info('Credentials saved successfully.');

        // If only API Key and Secret were provided, automatically generate Bearer access token
        if (empty($token) && !empty($key) && !empty($secret)) {
            $this->info('Exchanging API Key & Secret for daily Groww Bearer access token...');
            $exchangeRes = $provider->generateAccessTokenFromCredentials($key, $secret);
            if ($exchangeRes['success']) {
                $this->info('Access token generated and encrypted successfully.');
            } else {
                $this->warn('Notice: ' . $exchangeRes['message']);
            }
        }

        if (!$this->option('no-test')) {
            $this->info('Testing connection with Groww Trading API probe...');
            $newProvider = new GrowwMarketDataProvider();
            $testRes = $newProvider->testConnection();

            $this->table(
                ['Attribute', 'Status'],
                [
                    ['Connection Status', $testRes['status']],
                    ['Result', $testRes['message']],
                    ['Valid Token', $newProvider->checkTokenStatus()['valid'] ? 'YES' : 'NO'],
                ]
            );

            if ($testRes['success']) {
                $this->info('Connection verified! Market scanning is ready.');
                return self::SUCCESS;
            } else {
                $this->warn('Saved, but API connection test returned: ' . $testRes['message']);
                return self::SUCCESS;
            }
        }

        return self::SUCCESS;
    }
}
