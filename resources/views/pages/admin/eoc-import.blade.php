@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto mt-8 px-6">
    <h2 class="text-2xl font-bold mb-6">Import EoC Events (CSV)</h2>

    @if(session('import_result'))
        @php $r = session('import_result'); @endphp
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800">Imported: {{ $r['imported'] }} | Updated (link/verification): {{ $r['updated'] ?? 0 }} | Skipped (already exists): {{ $r['skipped'] }} | Errors: {{ count($r['errors']) }}</p>
            @if(!empty($r['errors']))
                <ul class="mt-2 text-sm text-red-600">
                    @foreach($r['errors'] as $e)
                        <li>{{ $e }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <form method="POST" action="{{ route('admin.eoc.import.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-2">CSV File</label>
                <input type="file" name="csv_file" accept=".csv,.txt" required
                       class="w-full px-3 py-2 border border-gray-300 rounded-md">
                <p class="text-xs text-gray-500 mt-2">Max 10MB. Header row required with these columns (in any order):</p>
                <p class="text-xs font-mono bg-gray-50 border border-gray-200 rounded p-2 mt-2 overflow-x-auto whitespace-nowrap">event_type,description,start_date,end_date,airport_code,airline_code,country_code,scope,source_url,source_name,grade,is_verified</p>
                <p class="text-xs text-gray-500 mt-2">
                    Required: <code>event_type</code>, <code>start_date</code>. Dates as <code>YYYY-MM-DD</code> or <code>DD/MM/YYYY</code>.
                    Codes must exist in the reference data (airports/airlines/countries are pre-seeded).
                    <code>grade</code>: official_record | reputable_reporting | unverified_lead.
                    <code>scope</code>: airport | country | airline | global (auto-derived if blank).
                    Always include <code>source_url</code> for the checked resource behind each event.
                </p>
                <p class="text-xs font-mono bg-gray-50 border border-gray-200 rounded p-2 mt-2 overflow-x-auto whitespace-nowrap">airline_strike,"Ryanair pilots strike",2018-07-25,2018-07-25,,FR,,airline,https://example.com/source,Ryanair news,reputable_reporting,1</p>
            </div>
            <button type="submit" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 font-medium">
                Import Events
            </button>
        </form>
    </div>

    <div class="bg-gray-50 rounded-lg p-4 text-sm text-gray-600">
        <h4 class="font-medium mb-2">Notes:</h4>
        <ul class="list-disc inside ml-4 space-y-1">
            <li>Import is idempotent — re-importing the same file won't create duplicates. Re-importing an existing event with a new source link, higher grade or verified flag <strong>updates</strong> that event instead of skipping it (see the Updated count above).</li>
            <li>Need a copy of the current database first? <a href="{{ route('eoc.index') }}" class="text-blue-600 hover:underline">Open the EoC Events page</a>, choose a period, and click <strong>Export CSV</strong> — the downloaded file uses the same columns and re-imports cleanly.</li>
            <li>Errors are reported per row (unknown airport/airline/country codes, bad dates), not the whole batch.</li>
            <li>Only import events you have verified against the linked source; set <code>is_verified=1</code> only for checked rows.</li>
        </ul>
    </div>
</div>
@endsection
