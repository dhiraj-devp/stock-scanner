<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IntradaySelectionSnapshot extends Model
{
    use HasFactory;

    protected $fillable = [
        'intraday_session_id',
        'trading_date',
        'stock_scan_id',
        'scheduled_slot',
        'market_direction',
        'is_immutable',
        'locked_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_immutable' => 'boolean',
            'locked_at' => 'datetime',
            'metadata' => 'array',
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

    public function items(): HasMany
    {
        return $this->hasMany(IntradaySelectionSnapshotItem::class, 'snapshot_id');
    }
}
