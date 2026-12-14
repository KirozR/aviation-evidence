<?php

namespace App\Http\Controllers;

use App\Services\EoC\EocCsvImportService;
use Illuminate\Http\Request;

class EocImportController extends Controller
{
    public function form()
    {
        return view('pages.admin.eoc-import');
    }

    public function import(Request $request, EocCsvImportService $importService)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        $content = file_get_contents($request->file('csv_file')->getRealPath());
        $result = $importService->import($content);

        \App\Models\AuditLog::record('import_eoc_events', 'EocEvent', null, [
            'imported' => $result['imported'],
            'updated' => $result['updated'] ?? 0,
            'skipped' => $result['skipped'],
            'errors' => count($result['errors']),
        ]);

        return redirect()->route('admin.eoc.import')->with('import_result', $result);
    }
}
