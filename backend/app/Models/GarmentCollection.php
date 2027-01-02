<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentCollection extends Model
{
    protected $fillable = [
        'business_type', 'name', 'season', 'year', 'launch_date',
        'end_date', 'status', 'description',
    ];

    protected $casts = [
        'launch_date' => 'date',
        'end_date' => 'date',
        'year' => 'integer',
    ];
}
