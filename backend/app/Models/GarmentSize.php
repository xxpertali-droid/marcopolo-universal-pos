<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentSize extends Model
{
    protected $fillable = ['business_type', 'name', 'code', 'sort_order', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer'];
}
