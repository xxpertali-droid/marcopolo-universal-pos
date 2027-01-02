<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class HappyHour extends Model
{
    protected $fillable = [
        'name',
        'business_type',
        'days',
        'start_time',
        'end_time',
        'discount_type',
        'discount_value',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'discount_value' => 'decimal:2',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'happy_hour_products');
    }

    /**
     * Whether the window is active at the given moment (day + time range).
     * A window that crosses midnight (end <= start) is supported.
     */
    public function isActiveAt(?\Carbon\Carbon $at = null): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $at ??= now();
        $day = (int) $at->format('w');
        $days = $this->days ? array_filter(array_map('trim', explode(',', $this->days)), fn ($d) => $d !== '') : [];
        if ($days !== [] && ! in_array((string) $day, $days, true)) {
            return false;
        }

        $now = $at->format('H:i');
        $start = $this->start_time;
        $end = $this->end_time;

        if ($end <= $start) {
            // Crosses midnight: active from start→23:59 or 00:00→end.
            return $now >= $start || $now <= $end;
        }

        return $now >= $start && $now <= $end;
    }

    /**
     * Discount amount for a line subtotal.
     */
    public function discountFor(float $amount): float
    {
        if ($amount <= 0) {
            return 0.0;
        }
        if ($this->discount_type === 'fixed') {
            return round(min($amount, (float) $this->discount_value), 2);
        }

        return round($amount * (float) $this->discount_value / 100, 2);
    }
}
