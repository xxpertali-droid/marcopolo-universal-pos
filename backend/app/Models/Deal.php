<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Deal extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'description', 'price', 'business_type', 'is_active',
        'valid_from', 'valid_to', 'image', 'sort_order',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'is_active' => 'boolean',
        'valid_from' => 'date',
        'valid_to' => 'date',
        'sort_order' => 'integer',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(DealItem::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'deal_items')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /**
     * Whether the deal is currently within its validity window (and active).
     */
    public function isCurrentlyValid(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $today = now()->toDateString();
        if ($this->valid_from && $today < $this->valid_from->toDateString()) {
            return false;
        }
        if ($this->valid_to && $today > $this->valid_to->toDateString()) {
            return false;
        }

        return true;
    }
}
