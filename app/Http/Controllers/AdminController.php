<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function users() { return view('pages.admin.users', ['users' => User::all()]); }
    public function createUser(Request $request) { /* ... */ return redirect()->route('admin.users'); }
    public function settings() { return view('pages.admin.settings'); }
}
