<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A controlled / narcotic drug dispensed to a patient.
 *
 * Snapshots the patient + prescriber identity at the moment of sale so the
 * register is a self-contained, printable audit trail. One row per controlled
 * line; written by OrderController when a controlled product is rung up.
 */
class ControlledDrugEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'pos_order_id', 'product_id', 'product_batch_id', 'batch_number', 'prescription_id', 'prescription_no',
        'patient_name', 'patient_phone', 'patient_age', 'patient_id_no', 'doctor_name',
        'quantity', 'unit_price', 'line_total', 'dispensed_at', 'created_by', 'pharmacist_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'patient_age' => 'integer',
        'dispensed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }
}
