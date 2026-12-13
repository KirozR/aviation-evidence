<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourtDecision extends Model
{
    protected $fillable = [
        'case_name',
        'citation',
        'court',
        'jurisdiction',
        'decision_date',
        'country_id',
        'principle',
        'summary',
        'source_url',
        'source_name',
        'document_url',
        'is_verified',
    ];

    protected $casts = [
        'decision_date' => 'date',
        'is_verified' => 'boolean',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }
}
