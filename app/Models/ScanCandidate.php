<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScanCandidate extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_scan_id',
        'method_number',
        'stock_id',
        'sector_id',
        'ranking',
        'price_change_percentage',
        'oi_change_percentage',
        'eligibility_status',
        'rejection_reason',
        'selected',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'method_number' => 'integer',
            'ranking' => 'integer',
            'price_change_percentage' => 'float',
            'oi_change_percentage' => 'float',
            'selected' => 'boolean',
            'metadata' => 'array',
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

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
