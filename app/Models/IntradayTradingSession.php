<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IntradayTradingSession extends Model
{
    use HasFactory;

    public const STATUS_WAITING = 'WAITING';
    public const STATUS_RUNNING = 'RUNNING';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_SKIPPED = 'SKIPPED';

    protected $fillable = [
        'trading_date',
        'session_status',
        'market_direction',
        'direction_mode',
        'direction_source_scan_id',
        'candle_collection_status',
        'latest_candle_status',
        'last_processed_candle_at',
        'strategy_1_status',
        'strategy_2_status',
        'strategy_3_status',
        'matching_status',
        'status_reason',
        'error_message',
        'started_at',
        'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'last_processed_candle_at' => 'datetime',
            'started_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    public function setTradingDateAttribute($value): void
    {
        $this->attributes['trading_date'] = \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString();
    }

    public function directionSourceScan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'direction_source_scan_id');
    }

    public function snapshot(): HasOne
    {
        return $this->hasOne(IntradaySelectionSnapshot::class, 'intraday_session_id');
    }

    public function previousDayLevels(): HasMany
    {
        return $this->hasMany(IntradayPreviousDayLevel::class, 'intraday_session_id');
    }

    public function candles(): HasMany
    {
        return $this->hasMany(IntradayCandle::class, 'intraday_session_id');
    }

    public function signals(): HasMany
    {
        return $this->hasMany(IntradaySignal::class, 'intraday_session_id');
    }

    public function automationLogs(): HasMany
    {
        return $this->hasMany(IntradayAutomationLog::class, 'intraday_session_id');
    }
}
