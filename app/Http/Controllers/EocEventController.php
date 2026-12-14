<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\EocEvent;
use Carbon\Carbon;
use Illuminate\Http\Request;

class EocEventController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $airportCode = strtoupper(trim((string) $request->query('airport', '')));
        $airlineCode = strtoupper(trim((string) $request->query('airline', '')));
        $countryCode = strtoupper(trim((string) $request->query('country', '')));
        $type = trim((string) $request->query('type', ''));
        $grade = trim((string) $request->query('grade', ''));
        $verifiedOnly = $request->boolean('verified');
        $dateFromRaw = trim((string) $request->query('date_from', ''));
        $dateToRaw = trim((string) $request->query('date_to', ''));

        $dateError = null;
        $dateFrom = $dateFromRaw !== '' ? $this->parseFlexDate($dateFromRaw) : null;
        $dateTo = $dateToRaw !== '' ? $this->parseFlexDate($dateToRaw) : null;
        if (($dateFromRaw !== '' && $dateFrom === null) || ($dateToRaw !== '' && $dateTo === null)) {
            $dateError = 'Enter dates as DD/MM/YYYY or DD-MM-YYYY (e.g. 14/05/2026).';
        }

        $events = EocEvent::with(['airport', 'airline', 'country'])
            ->when($q !== '', fn ($query) => $query->where(function ($qq) use ($q) {
                $qq->where('description', 'like', "%{$q}%")
                    ->orWhere('event_type', 'like', "%{$q}%")
                    ->orWhere('source_name', 'like', "%{$q}%")
                    ->orWhere('source_url', 'like', "%{$q}%");
            }))
            ->when($airportCode !== '', fn ($query) => $query->whereHas('airport', fn ($qq) => $qq->where('iata_code', $airportCode)))
            ->when($airlineCode !== '', fn ($query) => $query->whereHas('airline', fn ($qq) => $qq->where('iata_code', $airlineCode)))
            ->when($countryCode !== '', fn ($query) => $query->whereHas('country', fn ($qq) => $qq->where('code', $countryCode)))
            ->when($type !== '', fn ($query) => $query->where('event_type', $type))
            ->when($grade !== '', fn ($query) => $query->where('grade', $grade))
            ->when($verifiedOnly, fn ($query) => $query->where('is_verified', true))
            ->when($dateFrom !== null, fn ($query) => $query->whereRaw('(end_date IS NULL OR DATE(end_date) >= ?)', [$dateFrom]))
            ->when($dateTo !== null, fn ($query) => $query->whereRaw('DATE(start_date) <= ?', [$dateTo]))
            ->orderByDesc('start_date')
            ->paginate(25);

        return view('pages.eoc.index', [
            'events' => $events,
            'filters' => [
                'q' => $q,
                'airport' => $airportCode,
                'airline' => $airlineCode,
                'country' => $countryCode,
                'type' => $type,
                'grade' => $grade,
                'verified' => $verifiedOnly,
                'dateFromDisplay' => $dateFrom ? Carbon::parse($dateFrom)->format('d/m/Y') : $dateFromRaw,
                'dateToDisplay' => $dateTo ? Carbon::parse($dateTo)->format('d/m/Y') : $dateToRaw,
            ],
            'dateError' => $dateError,
            'types' => EocEvent::query()->distinct()->orderBy('event_type')->pluck('event_type'),
            'countries' => Country::orderBy('name')->get(['id', 'code', 'name']),
            'totalEvents' => EocEvent::count(),
        ]);
    }

    private function parseFlexDate(string $value): ?string
    {
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $value, $m)) {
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
