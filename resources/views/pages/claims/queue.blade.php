@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Agent Queue</h2>
    <div class="bg-white rounded shadow p-6">
        <p class="text-gray-600 mb-4">Assigned open claims requiring action.</p>
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="border-b">
                    <th class="py-2">Internal ID</th>
                    <th class="py-2">Booking Ref</th>
                    <th class="py-2">Status</th>
                    <th class="py-2">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($claims as $claim)
                    <tr class="border-b">
                        <td class="py-2 font-medium">{{ $claim->internal_id }}</td>
                        <td class="py-2">{{ $claim->booking_ref }}</td>
                        <td class="py-2">{{ $claim->status }}</td>
                        <td class="py-2">
                            <a href="{{ route('claims.show', $claim) }}" class="text-blue-600 hover:underline">View Claim</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="py-4 text-center text-gray-500">No claims assigned to your queue.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
