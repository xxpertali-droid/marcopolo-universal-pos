<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentColor extends Model
{
    protected $fillable = ['business_type', 'name', 'code', 'hex', 'family', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
