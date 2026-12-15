<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CateringEnquiry extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Catering enquiry lifecycle. `follow_up` means a follow-up is scheduled;
     * `quotation_sent` feeds the quotation stage; `confirmed` marks the point a
     * booking can be created from this enquiry.
     */
    public const STATUSES = ['new', 'contacted', 'follow_up', 'quotation_sent', 'confirmed', 'lost', 'cancelled'];

    protected $fillable = [
        'business_type', 'customer_name', 'contact_number', 'whatsapp_number',
        'event_type', 'event_date', 'expected_guests', 'venue', 'location',
        'required_menu', 'estimated_budget', 'special_requirements',
        'follow_up_date', 'notes', 'status', 'assigned_user_id', 'converted_event_id',
    ];

    protected $casts = [
        'event_date' => 'date',
        'follow_up_date' => 'date',
        'expected_guests' => 'integer',
        'estimated_budget' => 'decimal:2',
        'assigned_user_id' => 'integer',
        'converted_event_id' => 'integer',
    ];

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * The catering booking created from this enquiry, if any.
     */
    public function convertedEvent(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'converted_event_id');
    }

    /**
     * Whether this enquiry has already been converted into a booking.
     */
    public function isConverted(): bool
    {
        return $this->converted_event_id !== null;
    }
}
