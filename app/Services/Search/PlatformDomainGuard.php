<?php

namespace App\Services\Search;

/**
 * Platform / search-engine / portal / social / CDN hosts that are never
 * publishers. They may still be clickable links, but they must never
 * confer trust on a result — even if an old trusted_domains row exists
 * for them. Rows are not deleted; the guard simply refuses to derive a
 * tier from a platform host.
 */
class PlatformDomainGuard
{
    /**
     * Registrable domains (matched by exact domain or subdomain suffix).
     * Keeping the registrable domain (google.com) covers news.google.com,
     * www.google.com, etc. via the same suffix matching the tier evaluator
     * uses, so a lookalike (notgoogle.com) is not blocked.
     *
     * @var list<string>
     */
    private const Platforms = [
        // Search engines / news aggregators / portals
        'google.com', 'google.co.uk', 'google.de', 'google.fr', 'google.nl',
        'google.es', 'google.it', 'google.ca', 'google.com.au', 'google.ie',
        'googleusercontent.com', 'gstatic.com', 'googleapis.com',
        'news.google.com', 'googlenews.com',
        'perplexity.ai', 'aol.com', 'yahoo.com', 'bing.com', 'msn.com',
        'duckduckgo.com', 'ecosia.org', 'flipboard.com', 'feedly.com',
        'newsnow.co.uk', 'ground.news', 'smartnews.com', 'newsbreak.com',
        'apple.news', 'feedburner.com',
        // Zendesk and other helpdesk / CDN hosting used as proof links
        'zendesk.com', 'zdassets.com', 'zendeskusercontent.com', 'zopim.com',
        'cloudflare.com', 'cloudfront.net', 'akamaihd.net', 'fastly.net',
        'amazonaws.com', 'jsdelivr.net', 'unpkg.com', 'cdnjs.cloudflare.com',
        // Social / video platforms
        'facebook.com', 'fb.com', 'twitter.com', 'x.com', 'instagram.com',
        'linkedin.com', 'reddit.com', 'youtube.com', 'youtu.be', 'tiktok.com',
        'telegram.org', 't.me', 'whatsapp.com', 'threads.net', 'mastodon.social',
    ];

    public static function blocks(string $domain): bool
    {
        $d = strtolower(trim($domain));
        $d = preg_replace('/^www\./', '', $d) ?? $d;
        $d = rtrim($d, '.');
        if ($d === '') {
            return false;
        }

        $candidate = $d;
        while ($candidate !== '') {
            if (in_array($candidate, self::Platforms, true)) {
                return true;
            }
            $dot = strpos($candidate, '.');
            if ($dot === false) {
                return false;
            }
            $candidate = substr($candidate, $dot + 1);
        }

        return false;
    }

    /**
     * @param  list<string>|null  $list
     */
    public static function blocksWith(string $domain, ?array $list = null): bool
    {
        if ($list === null) {
            return self::blocks($domain);
        }

        $d = strtolower(trim($domain));
        $d = preg_replace('/^www\./', '', $d) ?? $d;
        $d = rtrim($d, '.');
        if ($d === '') {
            return false;
        }

        $candidate = $d;
        while ($candidate !== '') {
            if (in_array($candidate, $list, true)) {
                return true;
            }
            $dot = strpos($candidate, '.');
            if ($dot === false) {
                return false;
            }
            $candidate = substr($candidate, $dot + 1);
        }

        return false;
    }
}
