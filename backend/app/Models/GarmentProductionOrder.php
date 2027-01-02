<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentProductionOrder extends Model
{
    public const STATUSES = ['planned', 'cutting', 'sewing', 'finishing', 'quality', 'completed', 'cancelled'];

    protected $fillable = [
        'business_type', 'order_number', 'product_id', 'collection_id',
        'fabric_id', 'style_id', 'quantity_planned', 'quantity_completed',
        'start_date', 'due_date', 'status', 'notes', 'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'due_date' => 'date',
        'quantity_planned' => 'integer',
        'quantity_completed' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function fabric(): BelongsTo
    {
        return $this->belongsTo(GarmentFabric::class, 'fabric_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GarmentProductionItem::class, 'production_order_id');
    }
}
