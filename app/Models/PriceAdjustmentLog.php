<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceAdjustmentLog extends Model
{
    protected $fillable = [
        'price_adjustment_id',
        'user_id',
        'action',
        'changes',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(PriceAdjustment::class, 'price_adjustment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}