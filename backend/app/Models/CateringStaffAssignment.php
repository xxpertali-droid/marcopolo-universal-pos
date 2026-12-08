<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cook / waiter / helper assigned to a catering event, with the agreed
 * charge and what has been paid out so far.
 */
class CateringStaffAssignment extends Model
{
    use HasFactory;

    public const ROLES = ['cook', 'waiter', 'helper'];

    protected $fillable = [
        'catering_event_id', 'user_id', 'staff_role', 'charge', 'paid', 'notes',
    ];

    protected $casts = [
        'charge' => 'decimal:2',
        'paid' => 'decimal:2',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
