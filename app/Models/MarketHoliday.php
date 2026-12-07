<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MarketHoliday extends Model
{
    use HasFactory;

    protected $fillable = [
        'holiday_date',
        'description',
        'is_trading_holiday',
    ];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
            'is_trading_holiday' => 'boolean',
        ];
    }

    public static function isHoliday(string|Carbon $date): bool
    {
        $d = $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString();
        return static::where('holiday_date', $d)->where('is_trading_holiday', true)->exists();
    }
}
