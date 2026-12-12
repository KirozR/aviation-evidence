<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Country extends Model
{
    protected $fillable = ['name', 'code', 'region', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function airports(): HasMany
    {
        return $this->hasMany(Airport::class);
    }

    public function airlines(): HasMany
    {
        return $this->hasMany(Airline::class);
    }

    public function eocEvents(): HasMany
    {
        return $this->hasMany(EocEvent::class);
    }
}
