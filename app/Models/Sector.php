<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sector extends Model
{
    use HasFactory;

    public const STATUS_VERIFIED = 'VERIFIED';
    public const STATUS_NOT_FOUND = 'NOT_FOUND';
    public const STATUS_QUOTE_FAILED = 'QUOTE_FAILED';
    public const STATUS_INVALID_RESPONSE = 'INVALID_RESPONSE';
    public const STATUS_PENDING = 'PENDING';

    protected $fillable = [
        'code',
        'name',
        'index_symbol',
        'provider_index_symbol',
        'provider_exchange',
        'provider_segment',
        'provider_exchange_token',
        'mapping_status',
        'last_verification_at',
        'last_successful_quote_at',
        'last_quote_price',
        'last_quote_change_perc',
        'last_error',
        'is_enabled',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'sort_order' => 'integer',
            'last_verification_at' => 'datetime',
            'last_successful_quote_at' => 'datetime',
            'last_quote_price' => 'decimal:2',
            'last_quote_change_perc' => 'decimal:4',
        ];
    }

    public function isVerified(): bool
    {
        return $this->mapping_status === self::STATUS_VERIFIED;
    }

    public function stocks(): BelongsToMany
    {
        return $this->belongsToMany(Stock::class, 'sector_stocks')->withTimestamps();
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(SectorSnapshot::class);
    }
}
