<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hotel package — a pre-defined stay bundle (room + meals + amenities) sold
 * at a package price. A reservation linked via `package_id` is priced from the
 * package instead of the resolved room rate.
 */
class HotelPackage extends Model
{
    use HasFactory;

    public const RATE_TYPES = ['per_night', 'per_stay'];

    protected $fillable = [
        'name', 'description', 'includes', 'room_type', 'rate_type',
        'price', 'valid_from', 'valid_to', 'is_active', 'notes', 'created_by',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'valid_from' => 'date',
        'valid_to' => 'date',
        'is_active' => 'boolean',
    ];

    public function reservations(): HasMany
    {
        return $this->hasMany(HotelReservation::class, 'package_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The per-night rate this package applies to a stay of $nights nights.
     * A per-stay package amortizes its price across the stay; a per-night
     * package prices each night at the package price.
     */
    public function nightlyRate(int $nights): float
    {
        if ($this->rate_type === 'per_stay') {
            return round((float) $this->price / max(1, $nights), 2);
        }
        return (float) $this->price;
    }
}
