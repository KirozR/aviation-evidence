@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">User Management</h2>
    <div class="bg-white rounded shadow p-6">
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="border-b">
                    <th class="py-2">Name</th>
                    <th class="py-2">Email</th>
                    <th class="py-2">Role</th>
                </tr>
            </thead>
            <tbody>
                @foreach($users as $u)
                    <tr class="border-b">
                        <td class="py-2 font-medium">{{ $u->name }}</td>
                        <td class="py-2">{{ $u->email }}</td>
                        <td class="py-2"><span class="bg-gray-100 text-gray-800 text-xs px-2 py-1 rounded">{{ $u->role }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
