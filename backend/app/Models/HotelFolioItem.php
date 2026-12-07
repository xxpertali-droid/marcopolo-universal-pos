<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line posted to a hotel folio (room service, restaurant, laundry, minibar,
 * extra service). A restaurant "charge to room" creates one of these linked to
 * the POS order that was charged.
 */
class HotelFolioItem extends Model
{
    use HasFactory;

    public const CATEGORIES = ['room_service', 'restaurant', 'laundry', 'minibar', 'extra'];

    protected $fillable = [
        'folio_id', 'category', 'description', 'quantity', 'rate', 'amount',
        'source_order_id', 'posted_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'rate' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function folio(): BelongsTo
    {
        return $this->belongsTo(HotelFolio::class, 'folio_id');
    }

    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'source_order_id');
    }
}
