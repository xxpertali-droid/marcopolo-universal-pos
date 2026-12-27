<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Prescription extends Model
{
    use HasFactory;

    protected $fillable = [
        'patient_name', 'patient_phone', 'patient_age', 'doctor_name', 'doctor_id',
        'note', 'items', 'total', 'user_id', 'pos_order_id', 'status', 'business_type',
    ];

    protected $casts = [
        'items' => 'array',
        'total' => 'decimal:2',
        'patient_age' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
