<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourtSource extends Model
{
    protected $fillable = [
        'court_name',
        'jurisdiction',
        'domain',
        'search_url_template',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get active court sources, optionally filtered by jurisdiction.
     */
    public static function activeForJurisdiction(?string $jurisdiction = null): \Illuminate\Support\Collection
    {
        $query = static::query()->where('is_active', true);

        if ($jurisdiction !== null && $jurisdiction !== '') {
            $query->where(function ($q) use ($jurisdiction) {
                $q->where('jurisdiction', $jurisdiction)
                    ->orWhere('jurisdiction', 'Both');
            });
        }

        return $query->get();
    }

    /**
     * Get the domain without protocol/subdomain for site: search.
     */
    public function getDomainForSearch(): string
    {
        $domain = $this->domain;
        // Remove protocol if present
        $domain = preg_replace('/^https?:\/\//', '', $domain);
        // Remove www. prefix
        $domain = preg_replace('/^www\./', '', $domain);
        return $domain;
    }
}