<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotelFolio extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_id', 'room_id', 'guest_name', 'check_in', 'check_out',
        'nights', 'rate', 'amount', 'status',
    ];

    protected $casts = [
        'check_in' => 'date',
        'check_out' => 'date',
        'nights' => 'integer',
        'rate' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(HotelReservation::class, 'reservation_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(HotelFolioItem::class, 'folio_id');
    }

    /**
     * The posted extras total (room service, laundry, minibar, …).
     */
    public function extrasTotal(): float
    {
        return round((float) $this->items()->sum('amount'), 2);
    }

    /**
     * The grand total: room charge + posted extras.
     */
    public function grandTotal(): float
    {
        return round((float) $this->amount + $this->extrasTotal(), 2);
    }
}
