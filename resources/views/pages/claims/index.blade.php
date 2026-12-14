@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <h2 class="text-2xl font-bold">Claims</h2>
        <div class="flex gap-3">
            <a href="{{ route('claims.create') }}" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 text-sm font-medium">
                + New Claim
            </a>
            <a href="{{ route('claims.import') ?? '#' }}" class="bg-gray-600 text-white py-2 px-4 rounded-md hover:bg-gray-700 text-sm font-medium">
                Import CSV
            </a>
        </div>
    </div>

    @if(session('import_result'))
        @php $r = session('import_result'); @endphp
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800">Imported: {{ $r['imported'] }} | Skipped (already exists): {{ $r['skipped'] }} | Errors: {{ count($r['errors']) }}</p>
            @if(!empty($r['errors']))
                <ul class="mt-2 text-sm text-red-600">
                    @foreach($r['errors'] as $e)
                        <li>{{ $e }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <!-- Filters -->
    <form method="GET" class="mb-6 flex gap-3">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search by internal ID..."
               class="px-3 py-2 border border-gray-300 rounded-md text-sm w-64">
        <select name="status" class="px-3 py-2 border border-gray-300 rounded-md text-sm">
            <option value="">All statuses</option>
            @foreach(['open','in_progress','escalated_to_lawyer','closed','on_hold','pending'] as $s)
                <option value="{{ $s }}" {{ request('status') === $s ? 'selected' : '' }}>{{ ucfirst(str_replace('_',' ',$s)) }}</option>
            @endforeach
        </select>
        <button type="submit" class="bg-gray-200 px-4 py-2 rounded-md text-sm hover:bg-gray-300">Filter</button>
    </form>

    <div class="bg-white rounded-lg shadow overflow-x-auto">
        <table class="min-w-[760px] w-full divide-y divide-gray-200">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Internal ID</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Route</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">EoC</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Recommendation</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Assigned</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($claims as $claim)
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3 text-sm font-medium whitespace-nowrap">
                            <a href="{{ route('claims.show', $claim) }}" class="text-blue-600 hover:text-blue-800 hover:underline" title="Open claim details">{{ $claim->internal_id }}</a>
                        </td>
                        <td class="px-4 py-3 text-sm whitespace-nowrap">
                            @foreach($claim->legs as $leg)
                                {{ $leg->dep_airport }}→{{ $leg->arr_airport }}@if(!$loop->last), @endif
                            @endforeach
                        </td>
                        <td class="px-4 py-3 text-sm">
                            <span class="px-2 py-1 rounded text-xs font-medium
                                @if($claim->status === 'closed') bg-gray-200 text-gray-700
                                @elseif($claim->status === 'escalated_to_lawyer') bg-red-100 text-red-700
                                @elseif($claim->status === 'open') bg-blue-100 text-blue-700
                                @else bg-yellow-100 text-yellow-700
                                @endif">
                                {{ ucfirst(str_replace('_',' ',$claim->status)) }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-sm">
                            @if($claim->eoc_status === 'eoc_confirmed')
                                <span class="text-red-600 font-medium">EoC Confirmed</span>
                            @elseif($claim->eoc_status === 'no_eoc')
                                <span class="text-green-600">No EoC</span>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm whitespace-nowrap">{{ $claim->eoc_recommendation ?? '—' }}</td>
                        <td class="px-4 py-3 text-sm whitespace-nowrap">{{ $claim->assignedAgent?->name ?? 'Unassigned' }}</td>
                        <td class="px-4 py-3 text-sm">
                            <a href="{{ route('claims.show', $claim) }}" class="text-blue-600 hover:text-blue-800">View</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-gray-500">No claims found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $claims->links() }}
    </div>
</div>
@endsection
