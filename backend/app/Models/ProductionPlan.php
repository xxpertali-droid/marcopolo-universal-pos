<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductionPlan extends Model
{
    use HasFactory;

    public const STATUSES = ['draft', 'approved', 'completed', 'cancelled'];

    protected $fillable = [
        'plan_date', 'status', 'notes', 'business_type', 'created_by',
    ];

    protected $casts = [
        'plan_date' => 'date',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionPlanItem::class);
    }

    /**
     * Whether the plan has been fully produced.
     */
    public function isComplete(): bool
    {
        return $this->items->every(fn ($i) => (float) $i->produced_qty >= (float) $i->planned_qty);
    }
}
