<?php

namespace App\Services\Search;

use App\Services\Search\Engines\DisplayOnlySearchEngineInterface;
use App\Services\Search\Engines\SearchEngineInterface;

/**
 * Brave Search terms compliance.
 *
 * Brave's official help says retaining any data received through the Brave
 * Search API is prohibited without storage rights. Until storage rights are
 * confirmed for a plan, Brave results are display-only in the live response:
 * they are never cached, stored in reports/tokens, sent to AI synthesis,
 * logged, learned into trusted_domains or saved to any database table.
 */
final class DisplayOnlySources
{
    public const BraveEngine = 'Brave Search';

    public const BraveNotice = 'Brave result — display only, cannot save as EoC yet.';

    public const BraveLimitation = 'Brave Search results are display only until storage rights are confirmed: they are not counted as evidence, cached, sent to AI synthesis, or saved to EoC.';

    public const BraveSaveRejection = 'Brave Search results are display only and cannot be saved to the EoC database until storage rights are confirmed.';

    public static function isDisplayOnlyEngine(SearchEngineInterface $engine): bool
    {
        return $engine instanceof DisplayOnlySearchEngineInterface
            || self::isDisplayOnlyEngineName($engine->getName());
    }

    public static function isDisplayOnlyEngineName(?string $name): bool
    {
        $normalized = strtolower(trim((string) $name));

        return $normalized !== '' && str_starts_with($normalized, strtolower(self::BraveEngine));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function isDisplayOnlyRow(array $row): bool
    {
        return ! empty($row['displayOnly'])
            || (array_key_exists('saveable', $row) && $row['saveable'] === false)
            || self::isDisplayOnlyEngineName((string) ($row['engine'] ?? ''));
    }

    /**
     * Tag every result with its engine origin and whether it may be stored.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function tagRow(array $row, string $engineName, bool $displayOnly): array
    {
        $row['engine'] = $engineName;
        $row['displayOnly'] = $displayOnly;
        $row['saveable'] = ! $displayOnly;
        if ($displayOnly) {
            $row['displayOnlyNotice'] = self::BraveNotice;
        } else {
            unset($row['displayOnlyNotice']);
        }

        return $row;
    }
}
