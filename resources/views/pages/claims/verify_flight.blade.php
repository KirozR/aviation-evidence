@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <div>
            <h2 class="text-2xl font-bold">Flight Verification</h2>
            <p class="text-gray-500 text-sm mt-1">
                Leg {{ $leg->leg_order }}: {{ $leg->flight_number }}
            </p>
        </div>
        <a href="{{ route('claims.show', $claim) }}" class="bg-gray-600 text-white py-2 px-4 rounded-md hover:bg-gray-700 text-sm font-medium">
            Back to Claim
        </a>
    </div>

    @if($flightVerification)
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h3 class="font-semibold text-lg mb-4">Flight Status: {{ ucfirst($flightVerification['status']) }}</h3>

            @if(($flightVerification['status'] ?? null) === 'unavailable')
                <div class="border-l-4 border-yellow-500 bg-yellow-50 p-4 mb-4 rounded-lg">
                    <div class="flex items-center gap-3">
                        <span class="text-2xl">❓</span>
                        <div>
                            <p class="font-medium text-yellow-800">Flight Status Unavailable — Not Verified</p>
                            <p class="text-sm text-yellow-700">{{ $flightVerification['reason'] ?? 'Flight status could not be verified.' }}</p>
                            <p class="text-sm text-yellow-700">No delay, cancellation, or on-time status has been established. Use Live Search or the EoC database for evidence instead.</p>
                        </div>
                    </div>
                </div>
            @elseif($flightVerification['is_disrupted'])
                <div class="border-l-4 border-red-500 bg-red-50 p-4 mb-4 rounded-lg">
                    <div class="flex items-center gap-3">
                        <span class="text-2xl">⚠️</span>
                        <div>
                            <p class="font-medium text-red-800">Disruption Detected</p>
                            @if($flightVerification['delay_minutes'] > 0)
                                <p class="text-sm text-red-700">Delay: {{ $flightVerification['delay_minutes'] }} minutes</p>
                            @endif
                            @if($flightVerification['status'] === 'cancelled')
                                <p class="text-sm text-red-700">Flight was cancelled</p>
                            @endif
                        </div>
                    </div>
                </div>
            @else
                <div class="border-l-4 border-green-500 bg-green-50 p-4 mb-4 rounded-lg">
                    <div class="flex items-center gap-3">
                        <span class="text-2xl">✅</span>
                        <div>
                            <p class="font-medium text-green-800">No Disruption Detected</p>
                            <p class="text-sm text-green-700">No delay or cancellation issues found</p>
                        </div>
                    </div>
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                <div>
                    <span class="text-gray-500">Route</span>
                    <p class="font-medium">{{ $flightVerification['departure_airport'] }} → {{ $flightVerification['arrival_airport'] }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Delay</span>
                    <p class="font-medium">{{ is_null($flightVerification['delay_minutes'] ?? null) ? 'Not verified' : (($flightVerification['delay_minutes'] > 0) ? $flightVerification['delay_minutes'] . ' minutes' : 'None') }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Scheduled Departure</span>
                    <p class="font-medium">{{ !empty($flightVerification['scheduled_departure']) ? \Carbon\Carbon::parse($flightVerification['scheduled_departure'])->format('H:i') : '—' }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Actual Departure</span>
                    <p class="font-medium">{{ !empty($flightVerification['actual_departure']) ? \Carbon\Carbon::parse($flightVerification['actual_departure'])->format('H:i') : '—' }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Scheduled Arrival</span>
                    <p class="font-medium">{{ !empty($flightVerification['scheduled_arrival']) ? \Carbon\Carbon::parse($flightVerification['scheduled_arrival'])->format('H:i') : '—' }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Actual Arrival</span>
                    <p class="font-medium">{{ !empty($flightVerification['actual_arrival']) ? \Carbon\Carbon::parse($flightVerification['actual_arrival'])->format('H:i') : '—' }}</p>
                </div>
            </div>

            <div class="mt-4 pt-4 border-t border-gray-200">
                <p class="text-xs text-gray-500">
                    Data source: {{ $flightVerification['source'] ?? 'Live Search' }} ·
                    Verification time: {{ now()->format('H:i') }}
                </p>
            </div>
        </div>
    @else
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h3 class="font-semibold text-lg mb-4">Flight Status</h3>
            <div class="border-l-4 border-yellow-500 bg-yellow-50 p-4 rounded-lg">
                <p class="text-yellow-800">No flight data available.</p>
                <p class="text-sm text-yellow-700 mt-1">
                    Could not retrieve flight information. This may be because:
                </p>
                <ul class="text-sm text-yellow-700 list-disc list-inside mt-2">
                    <li>No API key configured (set AVIATIONSTACK_API_KEY in .env)</li>
                    <li>Flight not found in aviation databases</li>
                    <li>API request limit reached</li>
                </ul>
            </div>
        </div>
    @endif

    <!-- Action Buttons -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">Actions</h3>
        <div class="flex gap-3">
            <a href="{{ route('claims.live-search', $claim) }}" class="bg-emerald-600 text-white py-2 px-4 rounded-md hover:bg-emerald-700 text-sm font-medium">
                Live Search Both Airports
            </a>
            @if($flightVerification && $flightVerification['is_disrupted'])
                <form method="POST" action="{{ route('claims.override', $claim) }}">
                    @csrf
                    <input type="hidden" name="leg_id" value="{{ $leg->id }}">
                    <input type="hidden" name="delay_minutes" value="{{ $flightVerification['delay_minutes'] }}">
                    <button type="submit" class="bg-red-600 text-white py-2 px-4 rounded-md hover:bg-red-700 text-sm font-medium">
                        Use This Delay
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Flight Details -->
    <div class="bg-white rounded-lg shadow p-6">
        <h3 class="font-semibold text-lg mb-4">Flight Details</h3>
        <div class="space-y-3 text-sm">
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                <div>
                    <span class="text-gray-500">Flight Number</span>
                    <p class="font-medium">{{ $leg->flight_number }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Operation Date</span>
                    <p class="font-medium">{{ $leg->dep_date->format('d/m/Y') }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Departure</span>
                    <p class="font-medium">{{ $leg->dep_airport }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Arrival</span>
                    <p class="font-medium">{{ $leg->arr_airport }}</p>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-6">
        <a href="{{ route('claims.show', $claim) }}" class="text-gray-600 hover:text-gray-800 text-sm">← Back to Claim Overview</a>
    </div>
</div>
@endsection
