<?php

namespace App\Services\Search\Engines;

/**
 * Marker for engines whose current terms prohibit retaining fetched results
 * (caching, reports, AI synthesis input, logs or database rows).
 *
 * Results from these engines are shown in the live response only, tagged
 * displayOnly/saveable=false and never counted as evidence or learned as
 * trusted domains.
 */
interface DisplayOnlySearchEngineInterface {}
