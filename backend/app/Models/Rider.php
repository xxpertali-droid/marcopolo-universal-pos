<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Rider extends Model
{
    use HasFactory;

    public const STATUSES = ['available', 'busy', 'offline'];

    protected $fillable = [
        'name',
        'business_type',
        'user_id',
        'phone',
        'status',
        'vehicle_type',
        'vehicle_number',
        'is_active',
        'current_latitude',
        'current_longitude',
    ];

    protected $casts = [
        'current_latitude' => 'decimal:8',
        'current_longitude' => 'decimal:8',
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }
}
