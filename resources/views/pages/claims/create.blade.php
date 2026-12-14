@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <h2 class="text-2xl font-bold">Create New Claim</h2>
        <a href="{{ route('claims.index') }}" class="text-gray-600 hover:text-gray-800 text-sm">← Back to Claims</a>
    </div>

    <form method="POST" action="{{ route('claims.store') }}" class="bg-white rounded-lg shadow p-6">
        @csrf

        @if($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
                <ul class="text-red-700 text-sm">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <!-- Booking Info -->
        <div class="mb-6">
            <h3 class="font-semibold text-lg mb-4 border-b pb-2">Booking Information</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Internal ID *</label>
                    <input type="text" name="internal_id" value="{{ old('internal_id') }}" required
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Booking Ref</label>
                    <input type="text" name="booking_ref" value="{{ old('booking_ref') }}"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Jurisdiction *</label>
                    <select name="jurisdiction" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <option value="EC261" {{ old('jurisdiction') === 'EC261' ? 'selected' : '' }}>EC261 (EU)</option>
                        <option value="UK261" {{ old('jurisdiction') === 'UK261' ? 'selected' : '' }}>UK261 (UK)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Claim Type *</label>
                    <select name="claim_type" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <option value="delay" {{ old('claim_type') === 'delay' ? 'selected' : '' }}>Delay</option>
                        <option value="cancellation" {{ old('claim_type') === 'cancellation' ? 'selected' : '' }}>Cancellation</option>
                        <option value="denied_boarding" {{ old('claim_type') === 'denied_boarding' ? 'selected' : '' }}>Denied Boarding</option>
                        <option value="missed_connection" {{ old('claim_type') === 'missed_connection' ? 'selected' : '' }}>Missed Connection</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Assigned Agent</label>
                    <select name="assigned_to" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <option value="">Unassigned</option>
                        @foreach($agents as $agent)
                            <option value="{{ $agent->id }}" {{ old('assigned_to') == $agent->id ? 'selected' : '' }}>{{ $agent->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Refusal Reason</label>
                    <input type="text" name="refusal_reason" value="{{ old('refusal_reason') }}"
                           placeholder="e.g. Airline strike, Weather, ATC..."
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
            </div>
            <div class="mt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Assessor Notes</label>
                <textarea name="assessor_notes" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">{{ old('assessor_notes') }}</textarea>
            </div>
        </div>

        <!-- Legs -->
        <div class="mb-6">
            <h3 class="font-semibold text-lg mb-4 border-b pb-2">Flight Legs (1–3)</h3>
            <p class="text-sm text-gray-500 mb-4">Add up to 3 legs for multi-flight bookings.</p>

            @for($i = 0; $i < 3; $i++)
                <div class="border rounded-lg p-4 mb-4 bg-gray-50">
                    <h4 class="font-medium text-sm text-gray-700 mb-3">Leg {{ $i + 1 }} @if($i > 0)<span class="text-gray-400">(optional)</span>@endif</h4>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Flight Number @if($i === 0)*@endif</label>
                            <input type="text" name="legs[{{ $i }}][flight_number]" value="{{ old("legs.$i.flight_number") }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Airline Name</label>
                            <input type="text" name="legs[{{ $i }}][airline_name]" value="{{ old("legs.$i.airline_name") }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Dep Date (DD/MM/YYYY or DD-MM-YYYY) @if($i === 0)*@endif</label>
                            <input type="text" inputmode="numeric" autocomplete="off" placeholder="DD/MM/YYYY" name="legs[{{ $i }}][dep_date]" value="{{ ($depDateValue = old("legs.$i.dep_date")) ? \Carbon\Carbon::parse($depDateValue)->format('d/m/Y') : '' }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Dep Airport (IATA) @if($i === 0)*@endif</label>
                            <input type="text" name="legs[{{ $i }}][dep_airport]" value="{{ old("legs.$i.dep_airport") }}" maxlength="3"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm uppercase">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Arr Airport (IATA) @if($i === 0)*@endif</label>
                            <input type="text" name="legs[{{ $i }}][arr_airport]" value="{{ old("legs.$i.arr_airport") }}" maxlength="3"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm uppercase">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Dep Time</label>
                            <input type="time" name="legs[{{ $i }}][dep_time]" value="{{ old("legs.$i.dep_time") }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Arr Time</label>
                            <input type="time" name="legs[{{ $i }}][arr_time]" value="{{ old("legs.$i.arr_time") }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-gray-500 mb-1">Delay (minutes)</label>
                            <input type="number" name="legs[{{ $i }}][delay_minutes]" value="{{ old("legs.$i.delay_minutes") }}"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                    </div>
                </div>
            @endfor
        </div>

        <div class="flex justify-end gap-3">
            <a href="{{ route('claims.index') }}" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</a>
            <button type="submit" class="bg-blue-600 text-white px-6 py-2 rounded-md hover:bg-blue-700 font-medium">Create Claim</button>
        </div>
    </form>
</div>
@endsection