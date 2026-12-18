<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NemotronEmbedding extends Model
{
    protected $fillable = [
        'entity_type',
        'entity_id',
        'content_hash',
        'model',
        'dimensions',
        'vector',
    ];

    protected $casts = [
        'entity_id' => 'integer',
        'dimensions' => 'integer',
    ];
}
