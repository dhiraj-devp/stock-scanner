<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScannerExecutionLog extends Model
{
    use HasFactory;

    protected $table = 'scanner_execution_logs';

    protected $fillable = [
        'scan_id',
        'execution_stage',
        'log_level',
        'log_category',
        'message',
        'endpoint',
        'http_method',
        'request_parameters',
        'request_payload',
        'response_status',
        'response_payload',
        'processing_summary',
        'duration_ms',
        'symbol',
        'batch_number',
        'exception_class',
        'exception_message',
        'stack_trace',
    ];

    protected function casts(): array
    {
        return [
            'request_parameters' => 'array',
            'request_payload' => 'array',
            'processing_summary' => 'array',
            'duration_ms' => 'integer',
            'response_status' => 'integer',
            'batch_number' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(StockScan::class, 'scan_id');
    }
}
