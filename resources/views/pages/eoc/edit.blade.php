@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
        <h2 class="text-2xl font-bold">Edit EoC Event</h2>
        <a href="{{ route('eoc.index') }}" class="text-sm text-blue-600 hover:underline">&larr; Back to EOC Database</a>
    </div>
    <p class="text-sm text-gray-600 mb-6">{{ $event->start_date->format('d/m/Y') }} · {{ $event->event_type }}</p>

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm font-medium mb-1">Please fix the following:</p>
            <ul class="list-disc list-inside text-red-700 text-sm">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('eoc.update', $event) }}" class="bg-white p-6 rounded shadow mb-6 grid gap-4">
        @csrf
        @method('PUT')

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Event type *</span>
                <input type="text" name="event_type" value="{{ old('event_type', $event->event_type) }}" required maxlength="100" list="eoc-types" class="w-full px-3 py-2 border rounded">
                <datalist id="eoc-types">
                    @foreach($types as $type)
                        <option value="{{ $type }}">
                    @endforeach
                </datalist>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Grade *</span>
                <select name="grade" required class="w-full px-3 py-2 border rounded">
                    @foreach(['official_record', 'reputable_reporting', 'unverified_lead'] as $g)
                        <option value="{{ $g }}" {{ old('grade', $event->grade) === $g ? 'selected' : '' }}>{{ ucfirst(str_replace('_', ' ', $g)) }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        <label class="block">
            <span class="block text-xs font-medium text-gray-500 mb-1">Description *</span>
            <textarea name="description" rows="4" required class="w-full px-3 py-2 border rounded">{{ old('description', $event->description) }}</textarea>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Start date *</span>
                <input type="date" name="start_date" value="{{ old('start_date', $event->start_date?->format('Y-m-d')) }}" required class="w-full px-3 py-2 border rounded">
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">End date</span>
                <input type="date" name="end_date" value="{{ old('end_date', $event->end_date?->format('Y-m-d')) }}" class="w-full px-3 py-2 border rounded">
            </label>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Airport</span>
                <select name="airport_id" class="w-full px-3 py-2 border rounded">
                    <option value="">— none —</option>
                    @foreach($airports as $airport)
                        <option value="{{ $airport->id }}" {{ (int) old('airport_id', $event->airport_id) === $airport->id ? 'selected' : '' }}>{{ $airport->iata_code }} — {{ $airport->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Airline</span>
                <select name="airline_id" class="w-full px-3 py-2 border rounded">
                    <option value="">— none —</option>
                    @foreach($airlines as $airline)
                        <option value="{{ $airline->id }}" {{ (int) old('airline_id', $event->airline_id) === $airline->id ? 'selected' : '' }}>{{ $airline->iata_code }} — {{ $airline->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Country</span>
                <select name="country_id" class="w-full px-3 py-2 border rounded">
                    <option value="">— none —</option>
                    @foreach($countries as $country)
                        <option value="{{ $country->id }}" {{ (int) old('country_id', $event->country_id) === $country->id ? 'selected' : '' }}>{{ $country->name }} ({{ $country->code }})</option>
                    @endforeach
                </select>
            </label>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Scope *</span>
                <select name="scope" required class="w-full px-3 py-2 border rounded">
                    @foreach($scopes as $scope)
                        <option value="{{ $scope }}" {{ old('scope', $event->scope) === $scope ? 'selected' : '' }}>{{ $scope }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Affected airport codes (comma-separated)</span>
                <input type="text" name="affected_airports" value="{{ old('affected_airports', implode(', ', $event->affected_airports ?? [])) }}" placeholder="e.g. LHR, LGW, STN" maxlength="500" class="w-full px-3 py-2 border rounded uppercase">
            </label>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Source URL</span>
                <input type="url" name="source_url" value="{{ old('source_url', $event->source_url) }}" maxlength="1000" class="w-full px-3 py-2 border rounded">
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Source name</span>
                <input type="text" name="source_name" value="{{ old('source_name', $event->source_name) }}" maxlength="255" class="w-full px-3 py-2 border rounded">
            </label>
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="is_verified" value="1" @checked(old('is_verified', $event->is_verified))>
            Verified event
        </label>

        <div class="flex items-center gap-3">
            <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded">Save changes</button>
            <a href="{{ route('eoc.index') }}" class="text-sm text-gray-500 hover:underline">Cancel</a>
        </div>
    </form>

    <div class="bg-white p-6 rounded shadow border border-red-200">
        <h3 class="font-semibold text-red-700 mb-1">Delete this event</h3>
        <p class="text-sm text-gray-600 mb-3">Permanently removes this EoC event from the database. This cannot be undone.</p>
        <form method="POST" action="{{ route('eoc.destroy', $event) }}" onsubmit="return confirm('Delete this EoC event permanently? This cannot be undone.');">
            @csrf
            @method('DELETE')
            <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-5 py-2 rounded text-sm">Delete event</button>
        </form>
    </div>
</div>
@endsection
