<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Carbon;

/**
 * A seasonal sale / promotion. Auto-applied at billing for the owning business
 * type: when an order line's product (or its category) matches an ACTIVE
 * promotion, the line gets the discount.
 */
class Promotion extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'business_type',
        'type',
        'target_id',
        'discount_type',
        'discount_value',
        'start_date',
        'end_date',
        'is_active',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'is_active' => 'boolean',
    ];

    /**
     * Promotions currently in force (active + within their date window).
     */
    public function scopeInForce($query)
    {
        $today = Carbon::today();

        return $query->where('is_active', true)
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today);
    }

    /**
     * The discount a line qualifies for, as a multiplier of the line subtotal.
     * Returns 0 when the line's product/category is not covered.
     */
    public static function discountMultiplierFor(Product $product): float
    {
        $promo = static::query()
            ->where('business_type', \App\Support\BusinessType::resolve($product->business_type))
            ->inForce()
            ->where(function ($q) use ($product) {
                $q->where(fn ($x) => $x->where('type', 'product')->where('target_id', $product->id))
                  ->orWhere(fn ($x) => $x->where('type', 'category')->where('target_id', $product->category_id));
            })
            ->orderBy('discount_value', 'desc')
            ->first();

        if (! $promo) {
            return 0.0;
        }

        return $promo->discount_type === 'percent'
            ? (float) $promo->discount_value / 100
            : 0.0; // fixed amount handled per-line by the caller
    }
}
