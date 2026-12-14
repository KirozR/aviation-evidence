<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AirlineSubmissionProfile extends Model
{
    protected $fillable = [
        'airline_id',
        'airline_name_raw',
        'airline_name_bare',
        'iata_code',
        'submission_method',
        'submission_raw',
        'main_email',
        'webform_url',
        'submission_link',
        'requires_pnr',
        'requires_ticket',
        'pnr_ticket_note',
        'requirements',
        'other_links',
        'source_note',
        'is_active',
    ];

    protected $casts = [
        'requires_pnr' => 'boolean',
        'requires_ticket' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function submissionDrafts(): HasMany
    {
        return $this->hasMany(ClaimSubmissionDraft::class, 'airline_submission_profile_id');
    }

    public function methodLabel(): string
    {
        return match ($this->submission_method) {
            'email' => 'E-mail',
            'webform_with_attachment' => 'Webform (with attachment)',
            'webform_without_attachment' => 'Webform (without attachment)',
            'webform' => 'Webform',
            'post' => 'Post',
            'other' => 'Other channel (see notes)',
            default => 'Not recorded',
        };
    }

    /** Human-readable channel instruction for a person to send through. */
    public function channelInstruction(): string
    {
        $parts = [$this->methodLabel()];

        if ($this->submission_method === 'email' && $this->main_email) {
            $parts[] = 'to '.$this->main_email;
        } elseif ($this->webform_url) {
            $parts[] = $this->webform_url;
        } elseif ($this->submission_link) {
            $parts[] = $this->submission_link;
        }

        return implode(' — ', $parts);
    }
}
