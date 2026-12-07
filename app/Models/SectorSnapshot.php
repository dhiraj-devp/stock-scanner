<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SectorSnapshot extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_scan_id',
        'sector_id',
        'index_symbol',
        'last_price',
        'day_change',
        'change_percentage',
        'ranking',
        'is_selected',
        'retrieved_at',
    ];

    protected function casts(): array
    {
        return [
            'last_price' => 'float',
            'day_change' => 'float',
            'change_percentage' => 'float',
            'ranking' => 'integer',
            'is_selected' => 'boolean',
            'retrieved_at' => 'datetime',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
