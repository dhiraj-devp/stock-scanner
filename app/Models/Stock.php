<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stock extends Model
{
    use HasFactory;

    protected $fillable = [
        'symbol',
        'company_name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'sector_stocks')->withTimestamps();
    }

    public function marketUniverses(): HasMany
    {
        return $this->hasMany(MarketUniverse::class);
    }

    public function breadthSnapshots(): HasMany
    {
        return $this->hasMany(ScanBreadthSnapshot::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(ScanCandidate::class);
    }
}
