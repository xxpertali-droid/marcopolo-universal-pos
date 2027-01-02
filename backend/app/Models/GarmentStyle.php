<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentStyle extends Model
{
    protected $fillable = ['business_type', 'name', 'code', 'description', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
