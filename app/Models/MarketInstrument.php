<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MarketInstrument extends Model
{
    use HasFactory;

    protected $fillable = [
        'exchange',
        'segment',
        'trading_symbol',
        'groww_symbol',
        'instrument_type',
        'series',
        'underlying_symbol',
        'expiry_date',
        'strike_price',
        'is_active',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'strike_price' => 'decimal:2',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }
}
