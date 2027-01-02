<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductSerial extends Model
{
    use HasFactory;

    protected $table = 'product_serials';

    protected $fillable = [
        'product_id',
        'product_batch_id',
        'serial_number',
        'imei1',
        'imei2',
        'device_model_id',
        'supplier_id',
        'purchase_id',
        'customer_id',
        'status',
        'condition',
        'grade',
        'acquisition_type',
        'cost_price',
        'supplier_warranty_months',
        'supplier_warranty_end',
        'activated_at',
        'activation_code',
        'final_status',
        'notes',
        'pos_order_item_id',
    ];

    protected $casts = [
        'status' => 'string',
        'cost_price' => 'decimal:2',
        'supplier_warranty_months' => 'integer',
        'supplier_warranty_end' => 'date',
        'activated_at' => 'datetime',
    ];

    public const IN_STOCK = 'in_stock';
    public const SOLD = 'sold';
    public const RETURNED = 'returned';
    public const TRADED_IN = 'traded_in';
    public const IN_REPAIR = 'in_repair';
    public const IN_RMA = 'in_rma';
    public const SCRAPPED = 'scrapped';

    public const CONDITION_NEW = 'new';
    public const CONDITION_USED = 'used';
    public const CONDITION_REFURBISHED = 'refurbished';

    public const CONDITIONS = [self::CONDITION_NEW, self::CONDITION_USED, self::CONDITION_REFURBISHED];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function deviceModel(): BelongsTo
    {
        return $this->belongsTo(DeviceModel::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function posOrderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeviceLifecycleEvent::class, 'serial_id')->orderByDesc('created_at');
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(RepairJob::class, 'serial_id');
    }

    public function warranties(): HasMany
    {
        return $this->hasMany(Warranty::class, 'serial_id');
    }

    public function isUsed(): bool
    {
        return in_array($this->condition, [self::CONDITION_USED, self::CONDITION_REFURBISHED], true);
    }
}
