<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\EocEvent;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    /**
     * Edit form for a single EoC event.
     */
    public function edit(EocEvent $eocEvent)
    {
        return view('pages.eoc.edit', [
            'event' => $eocEvent,
            'countries' => Country::orderBy('name')->get(['id', 'code', 'name']),
            'airports' => \App\Models\Airport::orderBy('iata_code')->get(['id', 'iata_code', 'name']),
            'airlines' => \App\Models\Airline::orderBy('iata_code')->get(['id', 'iata_code', 'name']),
            'types' => EocEvent::query()->distinct()->orderBy('event_type')->pluck('event_type'),
            'scopes' => $this->knownScopes(),
        ]);
    }

    /**
     * Update an EoC event.
     */
    public function update(Request $request, EocEvent $eocEvent)
    {
        $validated = $request->validate([
            'event_type' => 'required|string|max:100',
            'description' => 'required|string',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'country_id' => 'nullable|exists:countries,id',
            'airport_id' => 'nullable|exists:airports,id',
            'airline_id' => 'nullable|exists:airlines,id',
            'scope' => ['required', Rule::in($this->knownScopes())],
            'source_url' => 'nullable|url|max:1000',
            'source_name' => 'nullable|string|max:255',
            'grade' => 'required|in:official_record,reputable_reporting,unverified_lead',
            'affected_airports' => 'nullable|string|max:500',
        ]);

        // Comma/space-separated IATA codes -> normalized unique list.
        $codes = collect(preg_split('/[\s,;]+/', strtoupper((string) ($validated['affected_airports'] ?? ''))) ?: [])
            ->map(fn ($c) => trim($c))
            ->filter(fn ($c) => preg_match('/^[A-Z]{3}$/', $c) === 1)
            ->unique()
            ->values();

        $eocEvent->update([
            'event_type' => $validated['event_type'],
            'description' => $validated['description'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'country_id' => $validated['country_id'] ?? null,
            'airport_id' => $validated['airport_id'] ?? null,
            'airline_id' => $validated['airline_id'] ?? null,
            'scope' => $validated['scope'],
            'source_url' => $validated['source_url'] ?? null,
            'source_name' => $validated['source_name'] ?? null,
            'grade' => $validated['grade'],
            'affected_airports' => $codes->isNotEmpty() ? $codes->all() : null,
            'is_verified' => $request->boolean('is_verified'),
        ]);

        \App\Models\AuditLog::record('update_eoc_event', 'EocEvent', $eocEvent->id, [
            'event_type' => $eocEvent->event_type,
            'is_verified' => $eocEvent->is_verified,
        ]);

        return redirect()->route('eoc.index')->with('success', 'EoC event updated.');
    }

    /**
     * Delete an EoC event.
     */
    public function destroy(EocEvent $eocEvent)
    {
        $description = $eocEvent->description;
        $id = $eocEvent->id;
        $eocEvent->delete();

        \App\Models\AuditLog::record('delete_eoc_event', 'EocEvent', $id, [
            'description' => $description,
        ]);

        return redirect()->route('eoc.index')->with('success', 'EoC event deleted.');
    }

    /**
     * @return list<string>
     */
    private function knownScopes(): array
    {
        return collect(['airport', 'country', 'global', 'airline'])
            ->merge(EocEvent::query()->distinct()->pluck('scope'))
            ->filter()
            ->unique()
            ->values()
            ->all();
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
