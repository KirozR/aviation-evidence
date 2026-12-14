<?php

namespace App\Http\Controllers;

use App\Models\EocEvent;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads EoC events as CSV, honouring the same filters as the EoC
 * Events page (/eoc) — including a DD/MM/YYYY or DD-MM-YYYY period.
 * With no filters the whole database is exported.
 *
 * The format mirrors the team's EoC DB workbook sheet (DATEAirport =
 * Excel serial + location, EVENT = description, DECISION = REJECT for
 * verified events) while remaining round-trippable through the EoC CSV
 * importer (extra columns are ignored on import).
 */
class EocExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse|\Illuminate\Http\RedirectResponse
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

        $dateFrom = $dateFromRaw !== '' ? $this->parseFlexDate($dateFromRaw) : null;
        $dateTo = $dateToRaw !== '' ? $this->parseFlexDate($dateToRaw) : null;
        if (($dateFromRaw !== '' && $dateFrom === null) || ($dateToRaw !== '' && $dateTo === null)) {
            // Match the EoC page's friendly error instead of a broken file.
            return redirect()->route('eoc.index', $request->query())->with(
                'error',
                'Enter dates as DD/MM/YYYY or DD-MM-YYYY (e.g. 14/05/2026).'
            );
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
            ->orderBy('start_date')
            ->orderBy('id');

        $filename = 'eoc-events'
            .($dateFrom ? '-from-'.$dateFrom : '')
            .($dateTo ? '-to-'.$dateTo : '')
            .($airportCode !== '' ? '-'.$airportCode : '')
            .'-'.now()->format('Ymd-His').'.csv';

        $headers = [
            'DATEAirport', 'event_type', 'description', 'start_date', 'end_date',
            'airport_code', 'airline_code', 'country_code', 'scope',
            'source_url', 'source_name', 'grade', 'is_verified', 'decision',
            'airport', 'country', 'airline',
        ];

        return response()->streamDownload(function () use ($events, $headers) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);

            $events->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $event) {
                    fputcsv($out, $this->rowFor($event));
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function rowFor(EocEvent $event): array
    {
        $airportCode = $event->airport?->iata_code ?? '';
        $airlineCode = $event->airline?->iata_code ?? '';
        $countryName = $event->country?->name ?? '';

        // Mirrors the workbook's DATEAirport key: Excel serial + location
        // (airport code, else country name, else airline code).
        $serial = (int) floor((strtotime($event->start_date->format('Y-m-d')) - strtotime('1899-12-30')) / 86400);
        $suffix = $airportCode !== '' ? $airportCode : ($countryName !== '' ? $countryName : $airlineCode);

        return [
            $serial.$suffix,
            $event->event_type,
            $event->description,
            $event->start_date->format('Y-m-d'),
            $event->end_date?->format('Y-m-d') ?? '',
            $airportCode,
            $airlineCode,
            $event->country?->code ?? '',
            $event->scope,
            $event->source_url ?? '',
            $event->source_name ?? '',
            $event->grade,
            $event->is_verified ? '1' : '0',
            // Workbook DECISION semantics: verified EoC events reject claims.
            $event->is_verified ? 'REJECT' : '',
            $event->airport?->name ?? '',
            $countryName,
            $event->airline?->name ?? '',
        ];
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
