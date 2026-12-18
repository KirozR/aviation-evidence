<?php

namespace App\Services\Search\Engines\Concerns;

/**
 * Shared HTTP timeout clamping for Live Search engine adapters.
 *
 * LiveSearchService passes its remaining wall-clock budget as an optional
 * timeout cap so optional engines cannot push a search past the hard
 * deadline. Adapters keep their own default when no cap is supplied.
 */
trait BoundsHttpTimeout
{
    private function boundedHttpTimeout(?int $timeoutSeconds, int $defaultSeconds): int
    {
        if ($timeoutSeconds === null) {
            return $defaultSeconds;
        }

        return max(1, min($defaultSeconds, $timeoutSeconds));
    }
}
