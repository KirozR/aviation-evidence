@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto mt-8 px-6">
    <h2 class="text-2xl font-bold mb-6">Import Claims from CSV</h2>

    <div class="bg-white rounded-lg shadow p-6">
        <form method="POST" action="{{ route('claims.import') }}" enctype="multipart/form-data">
            @csrf
            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-2">CSV File</label>
                <input type="file" name="csv_file" accept=".csv,.txt" required
                       class="w-full px-3 py-2 border border-gray-300 rounded-md">
                <p class="text-xs text-gray-500 mt-1">Max 10MB. Expected columns: internal_id, booking_ref, flight_number, airline, dep_airport, arr_airport, dep_date, dep_time, arr_time, delay_minutes, status, refusal_reason, jurisdiction, claim_type, assigned_to, assessor_notes</p>
            </div>
            <button type="submit" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 font-medium">
                Import
            </button>
        </form>
    </div>

    <div class="mt-6 bg-gray-50 rounded-lg p-4 text-sm text-gray-600">
        <h4 class="font-medium mb-2">Notes:</h4>
        <ul class="list-disc list-inside space-y-1">
            <li>Multiple rows with the same <code>booking_ref</code> are grouped as legs of one booking.</li>
            <li>Import is idempotent — re-importing the same file won't create duplicates.</li>
            <li>Errors are reported per row, not the entire batch.</li>
        </ul>
    </div>
</div>
@endsection
