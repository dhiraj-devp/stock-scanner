<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IntradaySignal extends Model
{
    use HasFactory;

    public const STRATEGY_1 = 'STRATEGY_1';
    public const STRATEGY_2 = 'STRATEGY_2';
    public const STRATEGY_3 = 'STRATEGY_3';

    protected $fillable = [
        'intraday_session_id',
        'trading_date',
        'stock_id',
        'symbol',
        'stock_name',
        'strategy_code',
        'market_direction',
        'confirmation_candle_start_at',
        'confirmation_candle_end_at',
        'confirmation_high',
        'confirmation_low',
        'confirmation_volume',
        'previous_candle_volume',
        'historical_min_volume',
        'is_matched',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'confirmation_candle_start_at' => 'datetime',
            'confirmation_candle_end_at' => 'datetime',
            'confirmation_high' => 'float',
            'confirmation_low' => 'float',
            'confirmation_volume' => 'integer',
            'previous_candle_volume' => 'integer',
            'historical_min_volume' => 'integer',
            'is_matched' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function setTradingDateAttribute($value): void
    {
        $this->attributes['trading_date'] = \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString();
    }

    public function setConfirmationCandleStartAtAttribute($value): void
    {
        $dt = $value instanceof \Carbon\Carbon ? $value->copy() : \Carbon\Carbon::parse($value, 'Asia/Kolkata');
        $this->attributes['confirmation_candle_start_at'] = $dt->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    public function setConfirmationCandleEndAtAttribute($value): void
    {
        $dt = $value instanceof \Carbon\Carbon ? $value->copy() : \Carbon\Carbon::parse($value, 'Asia/Kolkata');
        $this->attributes['confirmation_candle_end_at'] = $dt->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(IntradayTradingSession::class, 'intraday_session_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(IntradaySignalMatch::class, 'intraday_signal_id');
    }
}
