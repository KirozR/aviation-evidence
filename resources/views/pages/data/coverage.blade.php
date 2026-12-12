@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto mt-8 px-6 pb-12">
    <div class="flex items-center justify-between mb-6">
        <h2 class="text-2xl font-bold">Data Coverage & Gaps</h2>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
        <div class="bg-white p-6 rounded-lg shadow">
            <h4 class="text-gray-500 text-sm font-medium uppercase">EOC Events Recorded</h4>
            <p class="text-3xl font-bold text-blue-600">{{ $stats['total_events'] }}</p>
        </div>
        <div class="bg-white p-6 rounded-lg shadow">
            <h4 class="text-gray-500 text-sm font-medium uppercase">Airport Coverage</h4>
            <p class="text-3xl font-bold text-green-600">
                {{ $stats['covered_airports'] }} / {{ $stats['total_airports'] }}
                <span class="text-sm font-normal text-gray-400">({{ number_format($stats['total_airports'] > 0 ? ($stats['covered_airports'] / $stats['total_airports'] * 100) : 0, 1) }}%)</span>
            </p>
        </div>
        <div class="bg-white p-6 rounded-lg shadow">
            <h4 class="text-gray-500 text-sm font-medium uppercase">Country Coverage</h4>
            <p class="text-3xl font-bold text-purple-600">
                {{ $stats['covered_countries'] }} / {{ $stats['total_countries'] }}
                <span class="text-sm font-normal text-gray-400">({{ number_format($stats['total_countries'] > 0 ? ($stats['covered_countries'] / $stats['total_countries'] * 100) : 0, 1) }}%)</span>
            </p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
        <!-- Uncovered Countries -->
        <div class="bg-white rounded-lg shadow overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
                <h3 class="font-bold text-gray-700">Countries with Zero Evidence Records</h3>
                <p class="text-xs text-gray-500">No country-wide or airport-specific events found in these territories.</p>
            </div>
            <div class="p-6">
                <div class="flex flex-wrap gap-2">
                    @forelse($uncoveredCountries as $country)
                        <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs border border-gray-200">
                            {{ $country->name }} ({{ $country->iso_code }})
                        </span>
                    @empty
                        <p class="text-sm text-gray-500">All countries have at least one evidence record. Excellent!</p>
                    @endforelse
                </div>
            </div>
        </div>

        <!-- Uncovered Airports -->
        <div class="bg-white rounded-lg shadow overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
                <h3 class="font-bold text-gray-700">Airports with Zero Evidence Records</h3>
                <p class="text-xs text-gray-500">High-priority targets for manual monitoring or source expansion.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">IATA</th>
                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Name</th>
                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Country</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse($uncoveredAirports as $airport)
                            <tr>
                                <td class="px-4 py-2 text-sm font-bold text-red-600">{{ $airport->iata_code }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ $airport->name }}</td>
                                <td class="px-4 py-2 text-sm text-gray-500">{{ $airport->country?->name }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="px-4 py-8 text-center text-gray-500 text-sm">No uncovered airports found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3 border-t border-gray-200">
                {{ $uncoveredAirports->links() }}
            </div>
        </div>
    </div>

    <div class="mt-8 bg-yellow-50 border border-yellow-200 rounded-md p-4">
        <div class="flex">
            <div class="flex-shrink-0">
                <svg class="h-5 w-5 text-yellow-400" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
                </svg>
            </div>
            <div class="ml-3">
                <h3 class="text-sm font-medium text-yellow-800">Coverage Gap Warning</h3>
                <p class="mt-2 text-sm text-yellow-700">
                    Gaps indicate where the system is "blind." If a claim is rejected by an airline due to EoC at one of these locations, our search will return "No EoC" by default because we lack data, not necessarily because the EoC didn't happen.
                </p>
            </div>
        </div>
    </div>
</div>
@endsection
