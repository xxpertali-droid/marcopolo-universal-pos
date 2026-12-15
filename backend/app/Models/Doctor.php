<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Doctor extends Model
{
    protected $fillable = [
        'name', 'registration_no', 'specialization', 'hospital', 'phone',
        'email', 'address', 'status', 'business_type',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    /**
     * Prescriptions written by this doctor.
     */
    public function prescriptions()
    {
        return $this->hasMany(Prescription::class, 'doctor_id');
    }

    /**
     * Scope to the currently active business (or untagged/legacy records).
     */
    public function scopeActiveBusiness($query)
    {
        $active = \App\Models\Setting::activeBusinessType();
        if (Schema::hasColumn($this->getTable(), 'business_type')) {
            return $query->where(fn ($q) => $q->where('business_type', $active)->orWhereNull('business_type'));
        }

        return $query;
    }
}
