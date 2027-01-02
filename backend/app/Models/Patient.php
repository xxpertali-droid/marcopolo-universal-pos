<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Pharmacy patient profile. Sensitive PII (phone, allergies, notes) — reads and
 * writes are restricted to authorised staff roles (see PatientController).
 * A patient is business-scoped so one vertical never sees another's records.
 */
class Patient extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'phone', 'email', 'dob', 'age', 'gender', 'address',
        'allergies', 'medical_notes', 'blood_group', 'emergency_contact', 'business_type',
    ];

    protected $casts = [
        'dob' => 'date',
        'age' => 'integer',
    ];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(MedicineReturn::class);
    }
}
