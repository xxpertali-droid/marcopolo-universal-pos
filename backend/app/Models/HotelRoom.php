<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotelRoom extends Model
{
    use HasFactory;

    public const STATUSES = ['available', 'occupied', 'cleaning', 'maintenance', 'reserved'];

    protected $fillable = [
        'number', 'floor', 'type', 'rate_per_night', 'extra_bed_charge',
        'extra_person_charge', 'tax_rate', 'description', 'status', 'is_active',
    ];

    protected $casts = [
        'rate_per_night' => 'decimal:2',
        'extra_bed_charge' => 'decimal:2',
        'extra_person_charge' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function reservations(): HasMany
    {
        return $this->hasMany(HotelReservation::class, 'room_id');
    }

    public function housekeepingTasks(): HasMany
    {
        return $this->hasMany(HotelHousekeepingTask::class, 'room_id');
    }
}
