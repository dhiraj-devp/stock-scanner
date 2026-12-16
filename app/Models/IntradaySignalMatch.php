<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntradaySignalMatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'intraday_signal_id',
        'snapshot_id',
        'snapshot_item_id',
        'stock_scan_id',
        'method_number',
        'symbol',
    ];

    protected function casts(): array
    {
        return [
            'method_number' => 'integer',
        ];
    }

    public function signal(): BelongsTo
    {
        return $this->belongsTo(IntradaySignal::class, 'intraday_signal_id');
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(IntradaySelectionSnapshot::class, 'snapshot_id');
    }

    public function snapshotItem(): BelongsTo
    {
        return $this->belongsTo(IntradaySelectionSnapshotItem::class, 'snapshot_item_id');
    }

    public function stockScan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }
}
