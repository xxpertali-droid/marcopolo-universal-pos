<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A verified reference alternative: another medicine with the same active
 * ingredient / generic, linked to a product. Reference data only — the POS
 * surfaces it as a suggestion and never switches a prescription automatically.
 */
class MedicineAlternative extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id', 'alternative_product_id', 'note', 'source', 'business_type',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function alternative(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'alternative_product_id');
    }
}
