<?php

namespace App\Models;

use App\Services\Search\PlatformDomainGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class TrustedDomain extends Model
{
    protected $fillable = [
        'domain',
        'tier',
        'source_note',
    ];

    private const TIER_RANK = [
        'Official' => 1,
        'Reputable' => 2,
        'Local news' => 3,
    ];

    /**
     * Register (or upgrade) a trusted source domain. Used when verified
     * EoC data is imported or a live-search result is human-confirmed,
     * so Live Event Search learns which publishers to trust.
     */
    public static function register(string $domain, string $tier, ?string $note = null): void
    {
        $domain = strtolower(preg_replace('/^www\./', '', trim($domain)) ?? '');
        if ($domain === '' || ! isset(self::TIER_RANK[$tier]) || PlatformDomainGuard::blocks($domain)) {
            return;
        }

        $existing = static::where('domain', $domain)->first();
        if ($existing && self::TIER_RANK[$existing->tier] <= self::TIER_RANK[$tier]) {
            return;
        }

        static::updateOrCreate(
            ['domain' => $domain],
            ['tier' => $tier, 'source_note' => $note]
        );

        Cache::forget('trusted-domains-map');
    }
}
