<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Validation\ValidationException;

class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * How many days ahead a product is flagged as "expiring soon". Any product
     * whose expiry_date falls within this window (including already-expired
     * stock that is still on hand) raises a real expiry alert.
     */
    public const EXPIRY_ALERT_DAYS = 30;

    protected $fillable = [
        'category_id',
        'branch_id',
        'brand_id',
        'unit_id',
        'business_type',
        'device_condition',
        'name',
        'sku',
        'barcode',
        'plu',
        'food_type',
        'storage_type',
        'shelf_life_days',
        'batch_tracking',
        'description',
        'image',
        'emoji',
        'purchase_price',
        'avg_cost',
        'selling_price',
        'wholesale_price',
        'distributor_price',
        'min_order_qty',
        'is_weighable',
        'weight_value',
        'is_loose',
        'perishable',
        'generic_name',
        'generic_medicine_id',
        'active_ingredient_id',
        'dosage_form_id',
        'medicine_strength',
        'manufacturer',
        'requires_cold_chain',
        'storage_requirement',
        'dosage_instructions',
        'pack_size',
        'dosage_strength',
        'is_controlled',
        'prescription_required',
        'kitchen_station_id',
        'season',
        'collection_id',
        'style_id',
        'fabric_id',
        'size_chart_id',
        'is_clearance',
        'discount_percent',
        'loyalty_points',
        'stock_quantity',
        'tracks_stock',
        'billing_type',
        'service_duration_minutes',
        'low_stock_threshold',
        'expiry_date',
        'shelf_life_days',
        'is_seasonal',
        'season_name',
        'is_packaging',
        'is_semi_finished',
        'production_stage',
        'is_active',
    ];

    protected $casts = [
        'purchase_price' => 'decimal:2',
        'avg_cost' => 'decimal:4',
        'selling_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'distributor_price' => 'decimal:2',
        'weight_value' => 'decimal:3',
        'discount_percent' => 'decimal:2',
        'is_weighable' => 'boolean',
        'is_loose' => 'boolean',
        'perishable' => 'boolean',
        'is_controlled' => 'boolean',
        'prescription_required' => 'boolean',
        'requires_cold_chain' => 'boolean',
        'generic_medicine_id' => 'integer',
        'active_ingredient_id' => 'integer',
        'dosage_form_id' => 'integer',
        'tracks_stock' => 'boolean',
        'service_duration_minutes' => 'integer',
        'batch_tracking' => 'boolean',
        'shelf_life_days' => 'integer',
        'is_seasonal' => 'boolean',
        'is_packaging' => 'boolean',
        'is_semi_finished' => 'boolean',
        'is_clearance' => 'boolean',
        'is_active' => 'boolean',
        'min_order_qty' => 'integer',
        'loyalty_points' => 'integer',
        'low_stock_threshold' => 'integer',
        'expiry_date' => 'date',
        'deleted_at' => 'datetime',
    ];

    protected $appends = ['image_url', 'available_stock'];

    protected $saleBranchId = null;

    /**
     * Serialized "effectively unlimited" availability for a non-inventory
     * service. `availableAt()` returns PHP_INT_MAX so validation never refuses a
     * service; this smaller sentinel is what actually reaches clients, so it is
     * a safe JS number (Number.MAX_SAFE_INTEGER ~ 9e15) and can never render as
     * a precision-mangled huge digit string in the catalog.
     */
    public const UNLIMITED_AVAILABLE_STOCK = 999999;

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The kitchen station a menu item is routed to (per-item KOT station).
     */
    public function kitchenStation(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    /**
     * The store this product is assigned to (null = shared / warehouse).
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Store-wise inventory balances for this product.
     */
    public function inventory(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * The generic / molecule group this medicine belongs to (pharmacy).
     */
    public function genericMedicine(): BelongsTo
    {
        return $this->belongsTo(GenericMedicine::class, 'generic_medicine_id');
    }

    /**
     * The active ingredient / salt (pharmacy; used by interaction reference data).
     */
    public function activeIngredient(): BelongsTo
    {
        return $this->belongsTo(ActiveIngredient::class, 'active_ingredient_id');
    }

    /**
     * The dosage form (tablet / capsule / syrup / injection ...).
     */
    public function dosageForm(): BelongsTo
    {
        return $this->belongsTo(DosageForm::class, 'dosage_form_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Additional selling units for this product (multi-unit grocery packaging).
     */
    public function productUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Sale lines for this product (for dead-stock and sales reports).
     */
    public function items(): HasMany
    {
        return $this->hasMany(PosOrderItem::class);
    }

    /**
     * Menu modifier groups attached to this product (restaurant add-ons).
     */
    public function modifierGroups()
    {
        return $this->belongsToMany(ModifierGroup::class, 'product_modifier_group')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    /**
     * The recipe (bill of materials) that defines this product's food cost.
     */
    public function recipe()
    {
        return $this->hasOne(Recipe::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ProductBatch::class);
    }

    public function priceTiers(): HasMany
    {
        return $this->hasMany(ProductPriceTier::class);
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(PosOrderItem::class);
    }

    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function branchStock(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }

    /**
     * Cost used for COGS / valuation: the weighted-average cost when tracked,
     * otherwise the product's purchase price.
     */
    public function costPrice(): float
    {
        $avg = (float) $this->avg_cost;

        return $avg > 0 ? $avg : (float) $this->purchase_price;
    }

    public function isLowStock(): bool
    {
        return $this->stock_quantity <= $this->low_stock_threshold;
    }

    /**
     * Dispatch a real expiry alert whenever a product is saved with an
     * expiry_date inside the alert window (and stock on hand). The subscriber
     * dedupes by product so the alert fires once until it is read.
     */
    protected static function booted(): void
    {
        static::saved(function (Product $product) {
            $product->dispatchExpiryAlertIfNeeded();
        });
    }

    /**
     * True when the product has stock on hand and its expiry falls within
     * EXPIRY_ALERT_DAYS (including already-expired items).
     */
    public function isExpiringSoon(int $days = self::EXPIRY_ALERT_DAYS): bool
    {
        $daysLeft = $this->expiryDaysLeft();

        return $daysLeft !== null && (int) $this->stock_quantity > 0 && $daysLeft <= $days;
    }

    /**
     * Signed days until expiry (negative once past the date), or null when the
     * product has no expiry date.
     */
    public function expiryDaysLeft(): ?int
    {
        if (! $this->expiry_date) {
            return null;
        }

        $expiry = $this->expiry_date instanceof \Carbon\Carbon
            ? $this->expiry_date
            : \Carbon\Carbon::parse($this->expiry_date);

        return (int) \Carbon\Carbon::now()->startOfDay()->diffInDays($expiry->startOfDay(), false);
    }

    protected function dispatchExpiryAlertIfNeeded(): void
    {
        if ($this->isExpiringSoon()) {
            \App\Events\ProductExpiringDetected::dispatch($this);
        }
    }

    /**
     * How many units are available to a sale at the given branch.
     *
     * When a branch manages its own inventory (a branch_stock row exists) that
     * allocation is authoritative. Otherwise the sale draws from the shared /
     * warehouse pool (the global stock_quantity), preserving legacy behaviour.
     */
    /**
     * True when this product is a non-inventory service (per-head catering
     * package/menu/staff, general consultation/setup, ...) whose on-hand stock
     * is meaningless. A service is always sellable, is never stock-validated or
     * decremented on sale, and never surfaces low/out-of-stock UI.
     */
    public function tracksStock(): bool
    {
        return (bool) $this->tracks_stock;
    }

    /**
     * The quantity a sale at this branch may draw on. A non-inventory service
     * reports an effectively-unlimited availability so it is never refused for
     * "insufficient stock".
     */
    public function availableAt(?int $branchId): float
    {
        if (! $this->tracksStock()) {
            // A service has no countable on-hand stock; report a large-but-safe
            // number so validation never refuses it yet the value survives JSON
            // round-trips and JS parsing without precision loss.
            return self::UNLIMITED_AVAILABLE_STOCK;
        }

        if (! $branchId) {
            return (float) $this->stock_quantity;
        }

        if ($this->relationLoaded('branchStock')) {
            $row = $this->branchStock->firstWhere('branch_id', $branchId);
        } else {
            $row = BranchStock::where('branch_id', $branchId)->where('product_id', $this->id)->first();
        }

        if ($row) {
            // Round to the 3-decimal storage precision: a float subtraction such
            // as 2.3 - 0.3 must not reject an exact fractional sale.
            return round(max(0, (float) $row->quantity - (float) $row->reserved_quantity), 3);
        }

        // The branch has no allocation of its own: it may only draw on the
        // warehouse pool (global stock minus what is allocated to other
        // branches), never on stock already allocated to another branch.
        // When nothing is allocated anywhere, warehouseAt() equals the global
        // stock, so the legacy behaviour is preserved.
        return $this->warehouseAt();
    }

    /**
     * Set the branch that should drive the serialized `available_stock` value
     * (the quantity a sale at that branch may draw on). Callers set this before
     * returning a product to the POS so the frontend and backend agree.
     */
    public function setSaleBranch(?int $branchId): self
    {
        $this->saleBranchId = $branchId;

        return $this;
    }

    /**
     * Branch-aware sellable quantity (defaults to the global stock).
     */
    public function getAvailableStockAttribute(): float
    {
        return $this->availableAt($this->saleBranchId);
    }

    /**
     * Stock held in the warehouse pool: the global total minus everything that
     * has been distributed to branches.
     */
    public function warehouseAt(): float
    {
        // Use the already-eager-loaded branch allocations when available — this
        // method is reached from the `available_stock` accessor for every product
        // in a catalog response, so a per-product SUM query would be an N+1.
        if ($this->relationLoaded('branchStock')) {
            $allocated = (float) $this->branchStock->sum('quantity');
        } else {
            $allocated = (float) BranchStock::where('product_id', $this->id)->sum('quantity');
        }

        return round(max(0, (float) $this->stock_quantity - $allocated), 3);
    }

    /**
     * Public URL for the product image (or null if none).
     */
    public function getImageUrlAttribute(): ?string
    {
        return $this->image ? asset('storage/'.$this->image) : null;
    }

    /**
     * Apply a stock change and record a stock-adjustment history row.
     *
     * When a $branchId is supplied the change is also mirrored onto that
     * branch's inventory (branch_stock). Inbound changes create the branch
     * allocation if it does not exist; outbound changes only touch an existing
     * allocation so an unmanaged branch keeps drawing from the shared pool.
     */
    public function adjustStock(float $change, string $type, ?string $reason = null, ?int $userId = null, ?int $branchId = null): void
    {
        $before = (float) $this->stock_quantity;
        $after = round($before + $change, 3);

        // Refuse to silently clamp stock below zero: doing so would record a
        // quantity_change that disagrees with the requested change and corrupt
        // the stock history (and, for a sale, let the same units be sold twice).
        if ($after < 0) {
            throw ValidationException::withMessages([
                'stock' => "Cannot reduce stock below zero for \"{$this->name}\" (only {$before} left).",
            ]);
        }

        $this->stock_quantity = $after;
        $this->save();

        StockAdjustment::create([
            'product_id' => $this->id,
            'user_id' => $userId,
            'branch_id' => $branchId,
            'type' => $type,
            'quantity_change' => round($after - $before, 3),
            'stock_before' => $before,
            'stock_after' => $after,
            'reason' => $reason,
        ]);

        if ($branchId) {
            $this->adjustBranchStock($branchId, $change);
        }

        // Real low-stock alert when stock drops to/under the threshold.
        // (Deduped in the subscriber so it fires once until the alert is read.)
        if ($change < 0 && $after <= $this->low_stock_threshold) {
            $this->refresh();
            \App\Events\LowStockDetected::dispatch($this);
        }
    }

    /**
     * Mirror a stock change onto a branch's allocation (see adjustStock).
     */
    public function adjustBranchStock(?int $branchId, float $change): void
    {
        // A branch-less user (HQ admin / super owner) moves only the global
        // stock; there is no branch allocation to mirror the change onto.
        if (! $branchId) {
            return;
        }

        $row = BranchStock::where('branch_id', $branchId)->where('product_id', $this->id)->first();

        if ($row) {
            $row->quantity = max(0, round((float) $row->quantity + $change, 3));
            $row->save();
        } elseif ($change > 0) {
            BranchStock::create([
                'branch_id' => $branchId,
                'product_id' => $this->id,
                'quantity' => round($change, 3),
            ]);
        }
    }

    /**
     * Add stock to a branch's allocation (used by stock transfers).
     */
    public function addToBranchStock(int $branchId, float $quantity): void
    {
        $quantity = round($quantity, 3);
        $row = BranchStock::where('branch_id', $branchId)->where('product_id', $this->id)->first();

        if ($row) {
            $row->quantity = round((float) $row->quantity + $quantity, 3);
            $row->save();
        } else {
            BranchStock::create([
                'branch_id' => $branchId,
                'product_id' => $this->id,
                'quantity' => $quantity,
            ]);
        }
    }

    /**
     * Remove stock from a branch's allocation. Returns false if the branch
     * does not hold enough stock to satisfy the request.
     */
    public function removeFromBranchStock(int $branchId, float $quantity): bool
    {
        $quantity = round($quantity, 3);
        $row = BranchStock::where('branch_id', $branchId)->where('product_id', $this->id)->first();

        if (! $row) {
            return false;
        }

        $available = round(max(0, (float) $row->quantity - (float) $row->reserved_quantity), 3);

        if ($available + 0.000001 < $quantity) {
            return false;
        }

        // Only the on-hand quantity moves; reserved_quantity is untouched.
        // (Subtracting `available` here would silently remove the reserved
        // units from the allocation as well.)
        $row->quantity = max(0, round((float) $row->quantity - $quantity, 3));
        $row->save();

        return true;
    }
}
