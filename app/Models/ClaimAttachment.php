<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClaimAttachment extends Model
{
    protected $fillable = [
        'claim_id',
        'user_id',
        'title',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
        'sha256',
        'category',
        'ocr_text',
        'ocr_model',
        'ocr_payload',
        'ocr_error',
        'ocr_processed_at',
        'transcript',
        'transcript_model',
        'transcript_payload',
        'transcript_error',
        'transcript_processed_at',
        'pii_entities',
        'ocr_text_redacted',
        'transcript_redacted',
        'pii_error',
        'pii_processed_at',
        'safety_verdict',
        'safety_categories',
        'safety_error',
        'safety_checked_at',
        'ocr_text_translated',
        'transcript_translated',
        'translation_source_language',
        'translation_error',
        'translation_processed_at',
        'content_safety_verdict',
        'content_safety_categories',
        'content_safety_error',
        'content_safety_checked_at',
        'boarding_extracted_data',
        'boarding_status',
        'boarding_error',
        'boarding_processed_at',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'ocr_payload' => 'array',
        'transcript_payload' => 'array',
        'pii_entities' => 'array',
        'safety_categories' => 'array',
        'content_safety_categories' => 'array',
        'boarding_extracted_data' => 'array',
        'ocr_processed_at' => 'datetime',
        'transcript_processed_at' => 'datetime',
        'pii_processed_at' => 'datetime',
        'safety_checked_at' => 'datetime',
        'translation_processed_at' => 'datetime',
        'content_safety_checked_at' => 'datetime',
        'boarding_processed_at' => 'datetime',
    ];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
