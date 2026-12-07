<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hotel guest profile with identity (CNIC / national ID / passport) and an
 * optional ID image. Stay history is the guest's reservations.
 */
class HotelGuest extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'phone', 'email', 'id_type', 'id_number', 'id_image',
        'address', 'notes', 'business_type', 'created_by',
    ];

    public function reservations(): HasMany
    {
        return $this->hasMany(HotelReservation::class, 'guest_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
