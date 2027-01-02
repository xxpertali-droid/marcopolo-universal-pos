<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceCenter extends Model
{
    protected $table = 'service_centers';

    protected $fillable = [
        'name', 'contact_person', 'phone', 'email', 'address',
        'is_authorized', 'is_active', 'business_type',
    ];

    protected $casts = [
        'is_authorized' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function technicians(): HasMany
    {
        return $this->hasMany(Technician::class);
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(RepairJob::class);
    }
}
