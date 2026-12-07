<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketDataLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_scan_id',
        'endpoint',
        'request_method',
        'status_code',
        'duration_ms',
        'symbols_requested',
        'is_success',
        'error_message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'symbols_requested' => 'integer',
            'is_success' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }
}
