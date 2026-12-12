<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;

class AuditController extends Controller
{
    public function index() { return view('pages.admin.audit', ['logs' => AuditLog::latest()->paginate(50)]); }
}
