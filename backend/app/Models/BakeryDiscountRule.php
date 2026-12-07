<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BakeryDiscountRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id', 'discount_percent', 'applies_after_time', 'applies_until_time',
        'is_auto', 'is_active', 'business_type',
    ];

    protected $casts = [
        'discount_percent' => 'decimal:2',
        'is_auto' => 'boolean',
        'is_active' => 'boolean',
        'applies_after_time' => 'datetime:H:i',
        'applies_until_time' => 'datetime:H:i',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Whether the rule is in force at the given time-of-day (default: now).
     */
    public function appliesAt(?string $time = null): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $now = $time ?? now()->format('H:i:s');
        $after = $this->applies_after_time ? $this->applies_after_time->format('H:i:s') : null;
        $until = $this->applies_until_time ? $this->applies_until_time->format('H:i:s') : null;

        if ($after && $now < $after) {
            return false;
        }
        if ($until && $now > $until) {
            return false;
        }

        return true;
    }
}
