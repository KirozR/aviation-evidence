<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EocEvent extends Model
{
    protected $fillable = [
        'event_type',
        'description',
        'start_date',
        'end_date',
        'country_id',
        'airport_id',
        'airline_id',
        'scope',
        'source_url',
        'source_name',
        'grade',
        'affected_airports',
        'is_verified',
    ];

    protected $casts = [
        'start_date'        => 'date',
        'end_date'          => 'date',
        'affected_airports' => 'array',
        'is_verified'       => 'boolean',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function airport(): BelongsTo
    {
        return $this->belongsTo(Airport::class);
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }
}
