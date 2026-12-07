<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CateringEvent extends Model
{
    use HasFactory;

    public const STATUSES = ['inquiry', 'booked', 'confirmed', 'completed', 'cancelled'];

    protected $fillable = ['title', 'client_name', 'client_phone', 'event_date', 'venue', 'guests', 'menu', 'total', 'advance_paid', 'status'];

    protected $casts = [
        'event_date' => 'date',
        'guests' => 'integer',
        'menu' => 'array',
        'total' => 'decimal:2',
        'advance_paid' => 'decimal:2',
    ];
}
