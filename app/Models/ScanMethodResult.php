<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScanMethodResult extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_scan_id',
        'method_number',
        'status',
        'selected_count',
        'candidate_count',
        'rejection_count',
        'explanation',
    ];

    protected function casts(): array
    {
        return [
            'method_number' => 'integer',
            'selected_count' => 'integer',
            'candidate_count' => 'integer',
            'rejection_count' => 'integer',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }
}
