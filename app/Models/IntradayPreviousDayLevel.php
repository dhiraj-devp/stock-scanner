<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntradayPreviousDayLevel extends Model
{
    use HasFactory;

    protected $fillable = [
        'intraday_session_id',
        'trading_date',
        'stock_id',
        'symbol',
        'previous_trading_date',
        'previous_high',
        'previous_low',
        'source',
        'retrieved_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_high' => 'float',
            'previous_low' => 'float',
            'retrieved_at' => 'datetime',
        ];
    }

    public function setTradingDateAttribute($value): void
    {
        $this->attributes['trading_date'] = \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString();
    }

    public function setPreviousTradingDateAttribute($value): void
    {
        $this->attributes['previous_trading_date'] = $value
            ? \Carbon\Carbon::parse($value, 'Asia/Kolkata')->toDateString()
            : null;
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(IntradayTradingSession::class, 'intraday_session_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
