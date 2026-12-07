<?php

namespace Database\Seeders;

use App\Models\MarketHoliday;
use Illuminate\Database\Seeder;

class MarketHolidaySeeder extends Seeder
{
    /**
     * Standard Indian NSE market holidays (can be updated by admin).
     */
    public function run(): void
    {
        $holidays = [
            ['holiday_date' => '2026-01-26', 'description' => 'Republic Day'],
            ['holiday_date' => '2026-03-03', 'description' => 'Holi'],
            ['holiday_date' => '2026-03-20', 'description' => 'Id-Ul-Fitr (Ramzan Id)'],
            ['holiday_date' => '2026-03-27', 'description' => 'Ram Navami'],
            ['holiday_date' => '2026-04-03', 'description' => 'Good Friday'],
            ['holiday_date' => '2026-04-14', 'description' => 'Dr. Baba Saheb Ambedkar Jayanti'],
            ['holiday_date' => '2026-05-01', 'description' => 'Maharashtra Day'],
            ['holiday_date' => '2026-05-27', 'description' => 'Bakri Id / Eid-Ul-Adha'],
            ['holiday_date' => '2026-06-26', 'description' => 'Muharram'],
            ['holiday_date' => '2026-08-15', 'description' => 'Independence Day'],
            ['holiday_date' => '2026-10-02', 'description' => 'Mahatma Gandhi Jayanti'],
            ['holiday_date' => '2026-10-20', 'description' => 'Dussehra'],
            ['holiday_date' => '2026-11-08', 'description' => 'Diwali Laxmi Pujan (Muhurat trading only)'],
            ['holiday_date' => '2026-11-10', 'description' => 'Diwali Balipratipada'],
            ['holiday_date' => '2026-11-24', 'description' => 'Gurunanak Jayanti'],
            ['holiday_date' => '2026-12-25', 'description' => 'Christmas'],
        ];

        foreach ($holidays as $h) {
            MarketHoliday::updateOrCreate(
                ['holiday_date' => $h['holiday_date']],
                [
                    'description' => $h['description'],
                    'is_trading_holiday' => true,
                ]
            );
        }
    }
}
