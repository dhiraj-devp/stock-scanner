<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockScan extends Model
{
    use HasFactory;

    public const STAGE_1_INITIALIZATION = 'STAGE_1_INITIALIZATION';
    public const STAGE_2_AUTH_VALIDATION = 'STAGE_2_AUTH_VALIDATION';
    public const STAGE_3_UNIVERSE_VALIDATION = 'STAGE_3_UNIVERSE_VALIDATION';
    public const STAGE_4_MARKET_DATA_COLLECTION = 'STAGE_4_MARKET_DATA_COLLECTION';
    public const STAGE_5_NIFTY_BREADTH = 'STAGE_5_NIFTY_BREADTH';
    public const STAGE_6_FNO_BREADTH = 'STAGE_6_FNO_BREADTH';
    public const STAGE_7_MARKET_DIRECTION = 'STAGE_7_MARKET_DIRECTION';
    public const STAGE_8_METHOD_1 = 'STAGE_8_METHOD_1';
    public const STAGE_9_METHOD_2 = 'STAGE_9_METHOD_2';
    public const STAGE_10_METHOD_3 = 'STAGE_10_METHOD_3';
    public const STAGE_11_COMMON_STOCKS = 'STAGE_11_COMMON_STOCKS';
    public const STAGE_12_FINAL_PERSISTENCE = 'STAGE_12_FINAL_PERSISTENCE';
    public const STAGE_13_COMPLETED = 'STAGE_13_COMPLETED';

    public const STAGES = [
        self::STAGE_1_INITIALIZATION => '1. Initialization',
        self::STAGE_2_AUTH_VALIDATION => '2. Authentication Validation',
        self::STAGE_3_UNIVERSE_VALIDATION => '3. Universe Validation',
        self::STAGE_4_MARKET_DATA_COLLECTION => '4. Market Data Collection',
        self::STAGE_5_NIFTY_BREADTH => '5. Nifty Breadth Calculation',
        self::STAGE_6_FNO_BREADTH => '6. F&O Breadth Calculation',
        self::STAGE_7_MARKET_DIRECTION => '7. Market Direction Evaluation',
        self::STAGE_8_METHOD_1 => '8. Method 1 (OI Spurts)',
        self::STAGE_9_METHOD_2 => '9. Method 2 (F&O Gainers/Losers)',
        self::STAGE_10_METHOD_3 => '10. Method 3 (Sector Heatmap)',
        self::STAGE_11_COMMON_STOCKS => '11. Common Stocks Calculation',
        self::STAGE_12_FINAL_PERSISTENCE => '12. Final Persistence',
        self::STAGE_13_COMPLETED => '13. Completed',
    ];

    protected $fillable = [
        'scan_reference',
        'scan_date',
        'scan_type',
        'scheduled_slot',
        'scheduled_at',
        'scan_status',
        'execution_stage',
        'current_batch',
        'total_batches',
        'processed_symbols_count',
        'total_symbols_count',
        'stage_details',
        'retry_count',
        'resumed_at',
        'market_direction',
        'nifty_advances',
        'nifty_declines',
        'nifty_unchanged',
        'nifty_advance_percentage',
        'nifty_decline_percentage',
        'nifty_direction',
        'nifty_condition_status',
        'fno_advances',
        'fno_declines',
        'fno_unchanged',
        'fno_advance_percentage',
        'fno_decline_percentage',
        'fno_direction',
        'fno_condition_status',
        'final_market_reason',
        'data_coverage_percentage',
        'provider_name',
        'data_retrieved_at',
        'started_at',
        'completed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'scan_date' => 'date',
            'scheduled_at' => 'datetime',
            'current_batch' => 'integer',
            'total_batches' => 'integer',
            'processed_symbols_count' => 'integer',
            'total_symbols_count' => 'integer',
            'stage_details' => 'array',
            'retry_count' => 'integer',
            'resumed_at' => 'datetime',
            'nifty_advances' => 'integer',
            'nifty_declines' => 'integer',
            'nifty_unchanged' => 'integer',
            'nifty_advance_percentage' => 'float',
            'nifty_decline_percentage' => 'float',
            'fno_advances' => 'integer',
            'fno_declines' => 'integer',
            'fno_unchanged' => 'integer',
            'fno_advance_percentage' => 'float',
            'fno_decline_percentage' => 'float',
            'data_coverage_percentage' => 'float',
            'data_retrieved_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function breadthSnapshots(): HasMany
    {
        return $this->hasMany(ScanBreadthSnapshot::class, 'stock_scan_id');
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(ScanCandidate::class, 'stock_scan_id');
    }

    public function methodResults(): HasMany
    {
        return $this->hasMany(ScanMethodResult::class, 'stock_scan_id');
    }

    public function sectorSnapshots(): HasMany
    {
        return $this->hasMany(SectorSnapshot::class, 'stock_scan_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(MarketDataLog::class, 'stock_scan_id');
    }

    public function executionLogs(): HasMany
    {
        return $this->hasMany(ScannerExecutionLog::class, 'scan_id');
    }
}
