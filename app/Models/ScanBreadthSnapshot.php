<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScanBreadthSnapshot extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_scan_id',
        'universe_type',
        'stock_id',
        'symbol',
        'last_price',
        'day_change',
        'change_percentage',
        'direction',
        'retrieved_at',
    ];

    protected function casts(): array
    {
        return [
            'last_price' => 'float',
            'day_change' => 'float',
            'change_percentage' => 'float',
            'retrieved_at' => 'datetime',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
