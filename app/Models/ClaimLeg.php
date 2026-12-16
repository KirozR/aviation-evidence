<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClaimLeg extends Model
{
    protected $fillable = [
        'claim_id',
        'leg_order',
        'flight_number',
        'airline_name',
        'dep_airport',
        'arr_airport',
        'dep_date',
        'dep_time',
        'arr_time',
        'delay_minutes',
        'actual_status',
        'eoc_status',
        'eoc_message',
        'eoc_event_id',
        'arr_eoc_event_id',
    ];

    protected $casts = [
        'dep_date' => 'date',
    ];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function eocEvent(): BelongsTo
    {
        return $this->belongsTo(EocEvent::class);
    }

    public function arrEocEvent(): BelongsTo
    {
        return $this->belongsTo(EocEvent::class, 'arr_eoc_event_id');
    }
}
