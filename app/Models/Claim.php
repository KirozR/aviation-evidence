<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Claim extends Model
{
    protected $fillable = [
        'internal_id',
        'booking_ref',
        'passenger_name',
        'e_ticket_number',
        'assigned_to',
        'status',
        'refusal_reason',
        'assessor_notes',
        'jurisdiction',
        'claim_type',
        'compensation_amount',
        'currency',
        'eoc_status',
        'eoc_recommendation',
        'assessed_at',
        'assessed_by',
        'ai_triage',
        'ai_triaged_at',
        'ai_research',
        'ai_researched_at',
    ];

    protected $casts = [
        'assessed_at' => 'datetime',
        'compensation_amount' => 'integer',
        'ai_triage' => 'array',
        'ai_triaged_at' => 'datetime',
        'ai_research' => 'array',
        'ai_researched_at' => 'datetime',
    ];

    public function legs(): HasMany
    {
        return $this->hasMany(ClaimLeg::class)->orderBy('leg_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ClaimAttachment::class)->orderByDesc('created_at');
    }

    public function submissionDrafts(): HasMany
    {
        return $this->hasMany(ClaimSubmissionDraft::class)->orderByDesc('created_at');
    }

    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function scopeForAgent($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('assigned_to', $userId)
              ->orWhereNull('assigned_to');
        });
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function isEscalated(): bool
    {
        return $this->status === 'escalated_to_lawyer';
    }

    public function hasEoc(): bool
    {
        return $this->eoc_status === 'eoc_confirmed';
    }
}
