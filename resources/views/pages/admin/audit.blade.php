@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Audit Log</h2>
    <div class="bg-white rounded shadow p-6">
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="border-b">
                    <th class="py-2">Timestamp</th>
                    <th class="py-2">User</th>
                    <th class="py-2">Action</th>
                    <th class="py-2">Resource</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                    <tr class="border-b">
                        <td class="py-2 text-sm text-gray-500">{{ $log->created_at }}</td>
                        <td class="py-2">{{ $log->user->name ?? 'System' }}</td>
                        <td class="py-2"><span class="font-semibold">{{ $log->action }}</span></td>
                        <td class="py-2">{{ $log->resource_type }} #{{ $log->resource_id }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="py-4 text-center text-gray-500">No audit log entries recorded.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $logs->links() }}</div>
    </div>
</div>
@endsection
