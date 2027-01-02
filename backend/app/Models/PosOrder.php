<?php

namespace App\Models;

use App\Models\Concerns\ScopesToUserBranch;
use App\Services\CurrencyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PosOrder extends Model
{
    use HasFactory;
    use ScopesToUserBranch;

    protected $table = 'pos_orders';

    protected $fillable = [
        'order_number',
        'client_ref',
        'user_id',
        'pharmacist_id',
        'prescription_id',
        'customer_id',
        'cash_register_id',
        'branch_id',
        'business_type',
        'subtotal',
        'tax',
        'discount_amount',
        'promotion_discount',
        'promotion_id',
        'loyalty_points_used',
        'loyalty_discount',
        'total',
        'paid_amount',
        'credit_amount',
        'payment_method',
        'currency',
        'exchange_rate',
        'status',
        // Restaurant vertical
        'order_type',
        'restaurant_table_id',
        'waiter_id',
        'guests_count',
        'service_charge',
        'service_charge_rate',
        'delivery_charge',
        'deal_charge',
        'delivery_address',
        'delivery_phone',
        'delivery_customer_name',
        'delivery_source',
        'delivery_note',
        'food_cost',
        'kot_printed_at',
        'kot_printed_by',
        // Restaurant vertical — operational completion
        'priority',
        'scheduled_for',
        'tip_amount',
        'tip_waiter_id',
        'channel',
        'ready_at',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'promotion_discount' => 'decimal:2',
        'loyalty_points_used' => 'integer',
        'loyalty_discount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'service_charge' => 'decimal:2',
        'service_charge_rate' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'deal_charge' => 'decimal:2',
        'food_cost' => 'decimal:2',
        'guests_count' => 'integer',
        'kot_printed_at' => 'datetime',
        'tip_amount' => 'decimal:2',
        'scheduled_for' => 'datetime',
        'ready_at' => 'datetime',
    ];

    protected $appends = ['display_total'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The cashier shift that rung up this sale (null for legacy/offline sales).
     */
    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosOrderItem::class);
    }

    /**
     * The tender lines that settled this sale (one or more when the sale was
     * paid across several methods). May be empty for legacy records created
     * before the payments feature.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The table the party is seated at (dine-in orders only).
     */
    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    /**
     * The waiter serving this order (dine-in).
     */
    public function waiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiter_id');
    }

    /**
     * Kitchen Order Tickets printed for this order (one per station).
     */
    public function kitchenTickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class, 'pos_order_id');
    }

    /**
     * Deals/combos sold on this order (snapshots of name + price).
     */
    public function deals(): HasMany
    {
        return $this->hasMany(PosOrderDeal::class, 'pos_order_id');
    }

    /**
     * The delivery record attached to this order (delivery orders only).
     */
    public function delivery(): HasMany
    {
        return $this->hasMany(Delivery::class, 'pos_order_id');
    }

    /**
     * The branch this sale was rung up at (null for single-branch installs).
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The waiter a tip on this order is attributed to.
     */
    public function tipWaiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tip_waiter_id');
    }

    /**
     * Customer feedback submitted for this order.
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(CustomerFeedback::class, 'pos_order_id');
    }

    /**
     * The display currency recorded when this order was created (base currency
     * when the display currency had no rate at sale time).
     */
    public function snapshotCurrency(): string
    {
        return $this->currency ?: CurrencyService::baseCurrency();
    }

    /**
     * Restrict a query to orders of the ACTIVE business type: an order belongs
     * to a business when at least one of its item products belongs to it
     * (legacy untagged products are treated as belonging — safe migration).
     * Used to keep dashboards, order history and reports free of records from
     * other business types. Not applied to the create path (an order is always
     * created under the active business and its products are validated).
     */
    public function scopeInActiveBusiness($query)
    {
        // Scope via the line items' product business_type, which exists on every
        // DB (products.business_type). The direct pos_orders.business_type column
        // (added by the migration) is used when present for strict filtering;
        // falling back to the product path keeps pre-migration DBs working.
        if (\App\Models\Setting::tableHasColumn('pos_orders', 'business_type')) {
            return $query->where(\App\Models\Setting::activeBusinessScope());
        }

        return $query->whereHas('items.product', function ($q) {
            $q->where('business_type', \App\Models\Setting::activeBusinessType());
        });
    }

    /**
     * The order total re-expressed in the currency that was on display at the
     * moment of sale, using the exchange-rate snapshot captured then — so a
     * historical amount is reproduced exactly as the cashier saw it, even after
     * the rate changes. When the snapshot rate is missing it falls back to the
     * stored base total (never a wrong conversion).
     */
    public function displayTotal(): ?float
    {
        $rate = $this->exchange_rate !== null ? (float) $this->exchange_rate : null;

        return CurrencyService::convertWithRate((float) $this->total, $this->snapshotCurrency(), $rate);
    }

    /**
     * Accessor for the appended `display_total` attribute.
     */
    public function getDisplayTotalAttribute(): ?float
    {
        return $this->displayTotal();
    }
}
