<?php

namespace Database\Seeders;

use App\Models\MarketUniverse;
use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class Nifty50Seeder extends Seeder
{
    /**
     * Seeds the standard official Nifty 50 constituents.
     */
    public function run(): void
    {
        $nifty50Stocks = [
            ['symbol' => 'ADANIENT', 'name' => 'Adani Enterprises Limited'],
            ['symbol' => 'ADANIPORTS', 'name' => 'Adani Ports and Special Economic Zone Limited'],
            ['symbol' => 'APOLLOHOSP', 'name' => 'Apollo Hospitals Enterprise Limited'],
            ['symbol' => 'ASIANPAINT', 'name' => 'Asian Paints Limited'],
            ['symbol' => 'AXISBANK', 'name' => 'Axis Bank Limited'],
            ['symbol' => 'BAJAJ-AUTO', 'name' => 'Bajaj Auto Limited'],
            ['symbol' => 'BAJFINANCE', 'name' => 'Bajaj Finance Limited'],
            ['symbol' => 'BAJAJFINSV', 'name' => 'Bajaj Finserv Limited'],
            ['symbol' => 'BEL', 'name' => 'Bharat Electronics Limited'],
            ['symbol' => 'BPCL', 'name' => 'Bharat Petroleum Corporation Limited'],
            ['symbol' => 'BHARTIARTL', 'name' => 'Bharti Airtel Limited'],
            ['symbol' => 'BRITANNIA', 'name' => 'Britannia Industries Limited'],
            ['symbol' => 'CIPLA', 'name' => 'Cipla Limited'],
            ['symbol' => 'COALINDIA', 'name' => 'Coal India Limited'],
            ['symbol' => 'DRREDDY', 'name' => 'Dr. Reddys Laboratories Limited'],
            ['symbol' => 'EICHERMOT', 'name' => 'Eicher Motors Limited'],
            ['symbol' => 'GRASIM', 'name' => 'Grasim Industries Limited'],
            ['symbol' => 'HCLTECH', 'name' => 'HCL Technologies Limited'],
            ['symbol' => 'HDFCBANK', 'name' => 'HDFCBANK Limited'],
            ['symbol' => 'HDFCLIFE', 'name' => 'HDFC Life Insurance Company Limited'],
            ['symbol' => 'HEROMOTOCO', 'name' => 'Hero MotoCorp Limited'],
            ['symbol' => 'HINDALCO', 'name' => 'Hindalco Industries Limited'],
            ['symbol' => 'HINDUNILVR', 'name' => 'Hindustan Unilever Limited'],
            ['symbol' => 'ICICIBANK', 'name' => 'ICICI Bank Limited'],
            ['symbol' => 'ITC', 'name' => 'ITC Limited'],
            ['symbol' => 'INDUSINDBK', 'name' => 'IndusInd Bank Limited'],
            ['symbol' => 'INFY', 'name' => 'Infosys Limited'],
            ['symbol' => 'JSWSTEEL', 'name' => 'JSW Steel Limited'],
            ['symbol' => 'KOTAKBANK', 'name' => 'Kotak Mahindra Bank Limited'],
            ['symbol' => 'LT', 'name' => 'Larsen & Toubro Limited'],
            ['symbol' => 'LTIM', 'name' => 'LTIMindtree Limited'],
            ['symbol' => 'M&M', 'name' => 'Mahindra & Mahindra Limited'],
            ['symbol' => 'MARUTI', 'name' => 'Maruti Suzuki India Limited'],
            ['symbol' => 'NESTLEIND', 'name' => 'Nestle India Limited'],
            ['symbol' => 'NTPC', 'name' => 'NTPC Limited'],
            ['symbol' => 'ONGC', 'name' => 'Oil & Natural Gas Corporation Limited'],
            ['symbol' => 'POWERGRID', 'name' => 'Power Grid Corporation of India Limited'],
            ['symbol' => 'RELIANCE', 'name' => 'Reliance Industries Limited'],
            ['symbol' => 'SBILIFE', 'name' => 'SBI Life Insurance Company Limited'],
            ['symbol' => 'SHRIRAMFIN', 'name' => 'Shriram Finance Limited'],
            ['symbol' => 'SBIN', 'name' => 'State Bank of India'],
            ['symbol' => 'SUNPHARMA', 'name' => 'Sun Pharmaceutical Industries Limited'],
            ['symbol' => 'TCS', 'name' => 'Tata Consultancy Services Limited'],
            ['symbol' => 'TATACONSUM', 'name' => 'Tata Consumer Products Limited'],
            ['symbol' => 'TATAMOTORS', 'name' => 'Tata Motors Limited'],
            ['symbol' => 'TATASTEEL', 'name' => 'Tata Steel Limited'],
            ['symbol' => 'TECHM', 'name' => 'Tech Mahindra Limited'],
            ['symbol' => 'TITAN', 'name' => 'Titan Company Limited'],
            ['symbol' => 'TRENT', 'name' => 'Trent Limited'],
            ['symbol' => 'ULTRACEMCO', 'name' => 'UltraTech Cement Limited'],
            ['symbol' => 'WIPRO', 'name' => 'Wipro Limited'],
        ];

        $effectiveDate = Carbon::create(2026, 1, 1)->toDateString();

        foreach ($nifty50Stocks as $item) {
            $stock = Stock::updateOrCreate(
                ['symbol' => $item['symbol']],
                [
                    'company_name' => $item['name'],
                    'is_active' => true,
                ]
            );

            MarketUniverse::updateOrCreate(
                [
                    'universe_type' => 'NIFTY50',
                    'symbol' => $item['symbol'],
                ],
                [
                    'stock_id' => $stock->id,
                    'effective_date' => $effectiveDate,
                    'source' => 'NIFTY_INDICES_CSV',
                    'is_active' => true,
                ]
            );
        }
    }
}
