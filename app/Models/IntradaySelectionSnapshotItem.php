<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntradaySelectionSnapshotItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'snapshot_id',
        'stock_id',
        'symbol',
        'company_name',
        'method_number',
        'sector_id',
        'sector_name',
        'ranking',
        'price_change_percentage',
        'oi_change_percentage',
    ];

    protected function casts(): array
    {
        return [
            'method_number' => 'integer',
            'ranking' => 'integer',
            'price_change_percentage' => 'float',
            'oi_change_percentage' => 'float',
        ];
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(IntradaySelectionSnapshot::class, 'snapshot_id');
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
