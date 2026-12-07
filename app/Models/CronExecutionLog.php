<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CronExecutionLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'execution_date',
        'trigger_time',
        'status',
        'skip_reason',
        'stock_scan_id',
        'response_payload',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'execution_date' => 'date',
            'trigger_time' => 'datetime',
            'response_payload' => 'array',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'stock_scan_id');
    }
}
