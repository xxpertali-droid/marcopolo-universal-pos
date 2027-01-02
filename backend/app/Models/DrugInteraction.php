<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Drug–drug interaction reference pair (ingredient A vs ingredient B) with a
 * severity and a source citation. This is reference information surfaced as a
 * WARNING at dispensing time — it is never an autonomous clinical decision and
 * never blocks a sale on its own.
 */
class DrugInteraction extends Model
{
    use HasFactory;

    protected $fillable = [
        'ingredient_a', 'ingredient_b', 'severity', 'description', 'management',
        'source', 'business_type',
    ];

    public const SEVERITIES = ['minor', 'moderate', 'major', 'contraindicated'];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }
}
