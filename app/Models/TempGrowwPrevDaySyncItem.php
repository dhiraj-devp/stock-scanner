<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TempGrowwPrevDaySyncItem extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_VALID = 'VALID';

    public const STATUS_FAILED = 'FAILED';

    protected $fillable = [
        'sync_run_id',
        'trading_date',
        'stock_id',
        'symbol',
        'previous_trading_date',
        'previous_open',
        'previous_high',
        'previous_low',
        'previous_close',
        'previous_volume',
        'source',
        'status',
        'error_reason',
        'attempts',
        'retrieved_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_open' => 'float',
            'previous_high' => 'float',
            'previous_low' => 'float',
            'previous_close' => 'float',
            'previous_volume' => 'integer',
            'attempts' => 'integer',
            'retrieved_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(TempGrowwPrevDaySyncRun::class, 'sync_run_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
