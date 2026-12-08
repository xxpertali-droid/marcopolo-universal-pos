<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A reusable catering menu template — a named set of menu lines (deg /
 * platters / dishes) that drops into any event's menu in one click.
 */
class CateringMenuTemplate extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'business_type', 'items', 'is_active'];

    protected $casts = [
        'items' => 'array',
        'is_active' => 'boolean',
    ];
}
