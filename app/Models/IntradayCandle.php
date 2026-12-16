<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntradayCandle extends Model
{
    use HasFactory;

    protected $fillable = [
        'intraday_session_id',
        'trading_date',
        'stock_id',
        'symbol',
        'stock_name',
        'candle_start_at',
        'candle_end_at',
        'interval_minutes',
        'open',
        'high',
        'low',
        'close',
        'volume',
        'is_complete',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'candle_start_at' => 'datetime',
            'candle_end_at' => 'datetime',
            'interval_minutes' => 'integer',
            'open' => 'float',
            'high' => 'float',
            'low' => 'float',
            'close' => 'float',
            'volume' => 'integer',
            'is_complete' => 'boolean',
        ];
    }

    public function setTradingDateAttribute($value): void
    {
        $this->attributes['trading_date'] = \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString();
    }

    public function setCandleStartAtAttribute($value): void
    {
        $dt = $value instanceof \Carbon\Carbon ? $value->copy() : \Carbon\Carbon::parse($value, 'Asia/Kolkata');
        $this->attributes['candle_start_at'] = $dt->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    public function setCandleEndAtAttribute($value): void
    {
        $dt = $value instanceof \Carbon\Carbon ? $value->copy() : \Carbon\Carbon::parse($value, 'Asia/Kolkata');
        $this->attributes['candle_end_at'] = $dt->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(IntradayTradingSession::class, 'intraday_session_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function isGreen(): bool
    {
        return $this->close > $this->open;
    }

    public function isRed(): bool
    {
        return $this->close < $this->open;
    }

    public function touchesLevel(float $level): bool
    {
        return $this->low <= $level && $this->high >= $level;
    }
}
