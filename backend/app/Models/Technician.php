<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Technician extends Model
{
    protected $table = 'technicians';

    protected $fillable = [
        'name', 'phone', 'email', 'specialization', 'service_center_id',
        'is_active', 'business_type',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function serviceCenter(): BelongsTo
    {
        return $this->belongsTo(ServiceCenter::class);
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(RepairJob::class);
    }
}
