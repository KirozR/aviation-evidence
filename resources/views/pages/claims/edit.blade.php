@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <h2 class="text-2xl font-bold">Edit Claim #{{ $claim->internal_id }}</h2>
        <a href="{{ route('claims.show', $claim) }}" class="text-gray-600 hover:text-gray-800 text-sm">← Back to Claim</a>
    </div>

    <form method="POST" action="{{ route('claims.update', $claim) }}" class="bg-white rounded-lg shadow p-6">
        @csrf
        @method('PUT')

        @if($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
                <ul class="text-red-700 text-sm">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="mb-6">
            <h3 class="font-semibold text-lg mb-4 border-b pb-2">Claim Details</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Status *</label>
                    <select name="status" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        @foreach(['open','in_progress','escalated_to_lawyer','closed','on_hold','pending'] as $s)
                            <option value="{{ $s }}" {{ old('status', $claim->status) === $s ? 'selected' : '' }}>{{ ucfirst(str_replace('_',' ',$s)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Assigned Agent</label>
                    <select name="assigned_to" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <option value="">Unassigned</option>
                        @foreach($agents as $agent)
                            <option value="{{ $agent->id }}" {{ old('assigned_to', $claim->assigned_to) == $agent->id ? 'selected' : '' }}>{{ $agent->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Refusal Reason</label>
                    <input type="text" name="refusal_reason" value="{{ old('refusal_reason', $claim->refusal_reason) }}"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Assessor Notes</label>
                    <textarea name="assessor_notes" rows="4" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">{{ old('assessor_notes', $claim->assessor_notes) }}</textarea>
                </div>
            </div>
        </div>

        <!-- Current legs (read-only display) -->
        <div class="mb-6">
            <h3 class="font-semibold text-lg mb-4 border-b pb-2">Flight Legs</h3>
            @foreach($claim->legs as $leg)
                <div class="border rounded-lg p-4 mb-3 bg-gray-50">
                    <div class="flex items-center justify-between">
                        <span class="font-medium text-sm">Leg {{ $leg->leg_order }}: {{ $leg->flight_number }}</span>
                        <span class="text-sm text-gray-500">{{ $leg->dep_airport }} → {{ $leg->arr_airport }} on {{ $leg->dep_date->format('Y-m-d') }}</span>
                    </div>
                </div>
            @endforeach
            <p class="text-xs text-gray-500">Flight legs cannot be edited after creation. To change legs, create a new claim or re-import via CSV.</p>
        </div>

        <div class="flex justify-end gap-3">
            <a href="{{ route('claims.show', $claim) }}" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</a>
            <button type="submit" class="bg-blue-600 text-white px-6 py-2 rounded-md hover:bg-blue-700 font-medium">Update Claim</button>
        </div>
    </form>
</div>
@endsection