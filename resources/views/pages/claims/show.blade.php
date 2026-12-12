@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <div>
            <h2 class="text-2xl font-bold">Claim #{{ $claim->internal_id }}</h2>
            <p class="text-gray-500 text-sm mt-1">
                {{ $claim->jurisdiction }} · {{ ucfirst($claim->claim_type) }} ·
                Status: <span class="font-medium">{{ ucfirst(str_replace('_',' ',$claim->status)) }}</span>
            </p>
        </div>
        <div class="flex gap-3">
            <a href="{{ route('claims.report', $claim) }}" class="bg-indigo-600 text-white py-2 px-4 rounded-md hover:bg-indigo-700 text-sm font-medium">
                📄 Download Report
            </a>
            <form method="POST" action="{{ route('claims.assess', $claim) }}">
                @csrf
                <button type="submit" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 text-sm font-medium">
                    Run EoC Assessment
                </button>
            </form>
            <a href="{{ route('claims.edit', $claim) }}" class="bg-gray-600 text-white py-2 px-4 rounded-md hover:bg-gray-700 text-sm font-medium">
                Edit
            </a>
        </div>
    </div>

    @if(session('assessment_result'))
        @php $r = session('assessment_result'); @endphp
        <div class="bg-blue-50 border border-blue-200 rounded-md p-4 mb-6">
            <p class="font-medium text-blue-800">Assessment complete: {{ $r['booking_status'] }} — {{ $r['recommendation'] }}</p>
            <p class="text-sm text-blue-600 mt-1">Affected legs: {{ implode(', ', $r['affected_legs']) ?: 'None' }}</p>
        </div>
    @endif

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800">{{ session('success') }}</p>
        </div>
    @endif

    <!-- Booking info -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">Booking Details</h3>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
            <div>
                <span class="text-gray-500">Booking Ref</span>
                <p class="font-medium">{{ $claim->booking_ref ?? '—' }}</p>
            </div>
            <div>
                <span class="text-gray-500">Refusal Reason</span>
                <p class="font-medium">{{ $claim->refusal_reason ?? '—' }}</p>
            </div>
            <div>
                <span class="text-gray-500">Assigned To</span>
                <p class="font-medium">{{ $claim->assignedAgent?->name ?? 'Unassigned' }}</p>
            </div>
            <div>
                <span class="text-gray-500">Assessed At</span>
                <p class="font-medium">{{ $claim->assessed_at?->format('Y-m-d H:i') ?? 'Not yet' }}</p>
            </div>
        </div>
        @if($claim->assessor_notes)
            <div class="mt-4">
                <span class="text-gray-500 text-sm">Notes</span>
                <p class="text-sm mt-1 whitespace-pre-line">{{ $claim->assessor_notes }}</p>
            </div>
        @endif
    </div>

    <!-- Legs -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">Flight Legs ({{ $claim->legs->count() }})</h3>
        @foreach($claim->legs as $leg)
            <div class="border rounded-lg p-4 mb-4 {{ $leg->eoc_status === 'eoc_confirmed' ? 'border-red-300 bg-red-50' : 'border-gray-200' }}">
                <div class="flex items-center justify-between mb-2">
                    <span class="font-medium">Leg {{ $leg->leg_order }}: {{ $leg->flight_number }}</span>
                    <span class="text-sm text-gray-500">{{ $leg->airline_name ?? '—' }}</span>
                </div>
                <div class="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                    <div>
                        <span class="text-gray-500">Route</span>
                        <p class="font-medium">{{ $leg->dep_airport }} → {{ $leg->arr_airport }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Date</span>
                        <p class="font-medium">{{ $leg->dep_date->format('Y-m-d') }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Dep Time</span>
                        <p class="font-medium">{{ $leg->dep_time ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Arr Time</span>
                        <p class="font-medium">{{ $leg->arr_time ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Delay</span>
                        <p class="font-medium">{{ $leg->delay_minutes !== null ? $leg->delay_minutes . ' min' : '—' }}</p>
                    </div>
                </div>
                @if($leg->eoc_status)
                    <div class="mt-3 pt-3 border-t border-gray-200">
                        <span class="text-sm font-medium {{ $leg->eoc_status === 'eoc_confirmed' ? 'text-red-600' : 'text-green-600' }}">
                            {{ $leg->eoc_status === 'eoc_confirmed' ? '🔴 EoC Confirmed' : '🟢 No EoC' }}
                        </span>
                        <p class="text-sm text-gray-600 mt-1">{{ $leg->eoc_message }}</p>
                        @if($leg->eocEvent)
                            <p class="text-xs text-gray-400 mt-1">
                                Source: <a href="{{ $leg->eocEvent->source_url }}" target="_blank" class="text-blue-500 hover:underline">{{ $leg->eocEvent->source_name ?? 'Link' }}</a>
                                ({{ ucfirst(str_replace('_',' ',$leg->eocEvent->grade)) }})
                            </p>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    <!-- EoC Summary -->
    @if($claim->eoc_status)
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h3 class="font-semibold text-lg mb-4">EoC Assessment Summary</h3>
            <div class="grid grid-cols-2 gap-4 text-sm">
                <div>
                    <span class="text-gray-500">Booking Status</span>
                    <p class="font-medium {{ $claim->eoc_status === 'eoc_confirmed' ? 'text-red-600' : 'text-green-600' }}">
                        {{ $claim->eoc_status === 'eoc_confirmed' ? 'EoC Confirmed' : 'No EoC' }}
                    </p>
                </div>
                <div>
                    <span class="text-gray-500">Recommendation</span>
                    <p class="font-medium">{{ $claim->eoc_recommendation ?? '—' }}</p>
                </div>
            </div>

            <!-- Override form (Admin only) -->
            @if(auth()->user()->isAdmin())
                <div class="mt-4 pt-4 border-t border-gray-200">
                    <form method="POST" action="{{ route('claims.override', $claim) }}" class="flex gap-3 items-end">
                        @csrf
                        <div>
                            <label class="block text-sm text-gray-500 mb-1">Override Recommendation</label>
                            <select name="new_recommendation" class="px-3 py-2 border border-gray-300 rounded-md text-sm">
                                <option value="Pursue">Pursue</option>
                                <option value="Hold for Review">Hold for Review</option>
                                <option value="Recommend Closure">Recommend Closure</option>
                                <option value="Insufficient Evidence">Insufficient Evidence</option>
                            </select>
                        </div>
                        <div class="flex-1">
                            <label class="block text-sm text-gray-500 mb-1">Reason (min 10 chars)</label>
                            <input type="text" name="reason" required minlength="10" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <button type="submit" class="bg-yellow-600 text-white py-2 px-4 rounded-md hover:bg-yellow-700 text-sm font-medium">
                            Override
                        </button>
                    </form>
                </div>
            @endif
        </div>
    @endif
</div>
@endsection
