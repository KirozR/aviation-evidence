<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Airline extends Model
{
    protected $fillable = [
        'name',
        'iata_code',
        'country_id',
        'is_active',
    ];

    protected $casts = ['is_active' => 'boolean'];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function eocEvents(): HasMany
    {
        return $this->hasMany(EocEvent::class);
    }

    public function submissionProfiles(): HasMany
    {
        return $this->hasMany(AirlineSubmissionProfile::class);
    }
}
