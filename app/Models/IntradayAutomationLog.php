<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntradayAutomationLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'intraday_session_id',
        'stock_scan_id',
        'trading_date',
        'job_type',
        'scheduled_slot',
        'scheduled_time',
        'actual_start_at',
        'completed_at',
        'status',
        'retry_count',
        'error_message',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_time' => 'datetime',
            'actual_start_at' => 'datetime',
            'completed_at' => 'datetime',
            'retry_count' => 'integer',
            'payload' => 'array',
        ];
    }

    public function setTradingDateAttribute($value): void
    {
        $this->attributes['trading_date'] = \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString();
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(IntradayTradingSession::class, 'intraday_session_id');
    }

    public function stockScan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }
}
