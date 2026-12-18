@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
        <h2 class="text-2xl font-bold">Edit Court Decision</h2>
        <a href="{{ route('court_decisions.database') }}" class="text-sm text-blue-600 hover:underline">&larr; Back to Court Database</a>
    </div>
    <p class="text-sm text-gray-600 mb-6">{{ $decision->case_name }}</p>

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm">{{ session('error') }}</p>
        </div>
    @endif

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

    <form method="POST" action="{{ route('court_decisions.update', $decision) }}" class="bg-white p-6 rounded shadow mb-6 grid gap-4">
        @csrf
        @method('PUT')
        <input type="hidden" name="return_q" value="{{ $returnQ }}">
        <input type="hidden" name="return_jurisdiction" value="{{ $returnJurisdiction }}">

        <label class="block">
            <span class="block text-xs font-medium text-gray-500 mb-1">Case name *</span>
            <input type="text" name="case_name" value="{{ old('case_name', $decision->case_name) }}" required maxlength="500" class="w-full px-3 py-2 border rounded">
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Citation</span>
                <input type="text" name="citation" value="{{ old('citation', $decision->citation) }}" maxlength="200" class="w-full px-3 py-2 border rounded">
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Court *</span>
                <input type="text" name="court" value="{{ old('court', $decision->court) }}" required maxlength="200" class="w-full px-3 py-2 border rounded">
            </label>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Jurisdiction *</span>
                <select name="jurisdiction" required class="w-full px-3 py-2 border rounded">
                    @foreach(['EC261', 'UK261', 'Both'] as $j)
                        <option value="{{ $j }}" {{ old('jurisdiction', $decision->jurisdiction) === $j ? 'selected' : '' }}>{{ $j === 'Both' ? 'EC261 + UK261' : $j }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Decision date *</span>
                <input type="date" name="decision_date" value="{{ old('decision_date', $decision->decision_date?->format('Y-m-d')) }}" required class="w-full px-3 py-2 border rounded">
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Country</span>
                <select name="country_id" class="w-full px-3 py-2 border rounded">
                    <option value="">— none —</option>
                    @foreach($countries as $country)
                        <option value="{{ $country->id }}" {{ (int) old('country_id', $decision->country_id) === $country->id ? 'selected' : '' }}>{{ $country->name }} ({{ $country->code }})</option>
                    @endforeach
                </select>
            </label>
        </div>

        <label class="block">
            <span class="block text-xs font-medium text-gray-500 mb-1">Principle *</span>
            <textarea name="principle" rows="4" required class="w-full px-3 py-2 border rounded">{{ old('principle', $decision->principle) }}</textarea>
        </label>

        <label class="block">
            <span class="block text-xs font-medium text-gray-500 mb-1">Summary</span>
            <textarea name="summary" rows="3" class="w-full px-3 py-2 border rounded">{{ old('summary', $decision->summary) }}</textarea>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Source URL</span>
                <input type="url" name="source_url" value="{{ old('source_url', $decision->source_url) }}" maxlength="1000" class="w-full px-3 py-2 border rounded">
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-gray-500 mb-1">Source name</span>
                <input type="text" name="source_name" value="{{ old('source_name', $decision->source_name) }}" maxlength="255" class="w-full px-3 py-2 border rounded">
            </label>
        </div>

        <label class="block">
            <span class="block text-xs font-medium text-gray-500 mb-1">Judgment document URL (PDF)</span>
            <input type="url" name="document_url" value="{{ old('document_url', $decision->document_url) }}" maxlength="1000" class="w-full px-3 py-2 border rounded">
        </label>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="is_verified" value="1" @checked(old('is_verified', $decision->is_verified))>
            Verified decision
        </label>

        <div class="flex items-center gap-3">
            <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded">Save changes</button>
            <a href="{{ route('court_decisions.database') }}" class="text-sm text-gray-500 hover:underline">Cancel</a>
        </div>
    </form>

    <div class="bg-white p-6 rounded shadow border border-red-200">
        <h3 class="font-semibold text-red-700 mb-1">Delete this decision</h3>
        <p class="text-sm text-gray-600 mb-3">Permanently removes “{{ $decision->case_name }}” from the database. This cannot be undone.</p>
        <form method="POST" action="{{ route('court_decisions.destroy', $decision) }}" onsubmit="return confirm('Delete this court decision permanently? This cannot be undone.');">
            @csrf
            @method('DELETE')
            <input type="hidden" name="return_q" value="{{ $returnQ }}">
            <input type="hidden" name="return_jurisdiction" value="{{ $returnJurisdiction }}">
            <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-5 py-2 rounded text-sm">Delete decision</button>
        </form>
    </div>
</div>
@endsection
