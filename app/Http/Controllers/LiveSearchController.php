<?php

namespace App\Http\Controllers;

use App\Services\Search\LiveSearchService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class LiveSearchController extends Controller
{
    public function index(Request $request, LiveSearchService $liveSearch)
    {
        $airportRaw = trim((string) $request->query('airport', ''));
        $dateRaw = trim((string) $request->query('date', ''));
        $formError = null;
        $date = null;
        $result = null;

        if ($airportRaw !== '' && ! preg_match('/^[A-Za-z]{3}$/', $airportRaw)) {
            $formError = 'Enter a 3-letter airport code (e.g. LHR).';
        }

        if ($dateRaw !== '') {
            $date = $this->parseDate($dateRaw);
            if ($date === null) {
                $formError = trim($formError.' Enter the date as DD/MM/YYYY (e.g. 14/05/2026).');
            }
        }

        if ($formError === null && $airportRaw !== '') {
            $result = $liveSearch->search(
                strtoupper($airportRaw),
                $date,
                $request->boolean('refresh')
            );
        }

        return view('pages.search.live', [
            'result' => $result,
            'airportInput' => $airportRaw,
            'dateDisplay' => $date ? Carbon::parse($date)->format('d/m/Y') : $dateRaw,
            'formError' => $formError,
        ]);
    }

    /**
     * Accepts European DD/MM/YYYY (and ISO YYYY-MM-DD for shared links).
     * Returns a Y-m-d string, or null when the value is not a real date.
     */
    private function parseDate(string $value): ?string
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3])
                ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1])
                : null;
        }

        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                ? sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3])
                : null;
        }

        return null;
    }
}
