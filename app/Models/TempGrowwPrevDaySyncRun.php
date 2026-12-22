<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TempGrowwPrevDaySyncRun extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_RUNNING = 'RUNNING';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_FAILED = 'FAILED';

    protected $fillable = [
        'run_uuid',
        'trigger_source',
        'triggered_by_user_id',
        'trading_date',
        'previous_trading_date',
        'status',
        'batch_id',
        'total_symbols',
        'success_count',
        'failed_count',
        'pending_count',
        'committed_count',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'total_symbols' => 'integer',
            'success_count' => 'integer',
            'failed_count' => 'integer',
            'pending_count' => 'integer',
            'committed_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TempGrowwPrevDaySyncItem::class, 'sync_run_id');
    }
}
