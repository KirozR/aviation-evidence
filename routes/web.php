<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ClaimController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\CourtDecisionController;
use App\Http\Controllers\LiveSearchController;
use App\Http\Controllers\EocEventController;
use App\Http\Controllers\EocExportController;
use App\Http\Controllers\ClaimAttachmentController;
use App\Http\Controllers\ClaimSubmissionDraftController;
use App\Http\Controllers\EocImportController;
use App\Http\Controllers\DataController;
use App\Models\Claim;
use App\Models\CourtDecision;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureAgent;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return view('pages.home');
})->name('home');

// Authentication
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Shared routes (both roles)
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        $openClaims = Claim::query()->where('status', 'open');
        if (auth()->user()->isAgent()) {
            $openClaims->forAgent(auth()->id());
        }

        return view('pages.dashboard', [
            'latestEocEvents' => EocEvent::with(['airport', 'airline', 'country'])->orderByDesc('start_date')->limit(5)->get(),
            'eocTotal' => EocEvent::count(),
            'openClaims' => $openClaims->count(),
            'trustedDomains' => TrustedDomain::count(),
            'courtDecisions' => CourtDecision::count(),
            'topSources' => EocEvent::whereNotNull('source_url')->where('source_url', '!=', '')
                ->pluck('source_url')
                ->map(fn ($url) => preg_replace('/^www\./', '', parse_url($url, PHP_URL_HOST) ?? ''))
                ->filter()
                ->countBy()
                ->sortDesc()
                ->take(14),
        ]);
    })->name('dashboard');

    // Search (both roles can search)
    Route::get('/search/airport', [SearchController::class, 'airport'])->name('search.airport');
    Route::get('/search/airline', [SearchController::class, 'airline'])->name('search.airline');
    Route::post('/search/airline', [SearchController::class, 'storeAirlineStrike'])->name('airline_strike.store');
    Route::get('/search/cases', [CourtDecisionController::class, 'index'])->name('search.cases');
    Route::post('/search/cases', [CourtDecisionController::class, 'store'])->name('court_decision.store');
    Route::post('/search/cases/source', [CourtDecisionController::class, 'storeSource'])->name('court_source.store');
    Route::post('/search/cases/quick-add', [CourtDecisionController::class, 'quickAddSource'])->name('court_source.quick_add');

    // Court decision / court source database management (list, edit, delete)
    Route::get('/search/cases/database', [CourtDecisionController::class, 'database'])->name('court_decisions.database');
    Route::get('/search/cases/database/{courtDecision}/edit', [CourtDecisionController::class, 'editDecision'])->name('court_decisions.edit');
    Route::put('/search/cases/database/{courtDecision}', [CourtDecisionController::class, 'updateDecision'])->name('court_decisions.update');
    Route::delete('/search/cases/database/{courtDecision}', [CourtDecisionController::class, 'destroyDecision'])->name('court_decisions.destroy');
    Route::put('/search/cases/sources/{courtSource}', [CourtDecisionController::class, 'updateSource'])->name('court_sources.update');
    Route::delete('/search/cases/sources/{courtSource}', [CourtDecisionController::class, 'destroySource'])->name('court_sources.destroy');

    Route::get('/search/live', [LiveSearchController::class, 'index'])->name('search.live');
    Route::post('/search/live/save', [LiveSearchController::class, 'saveEoc'])->name('search.live.save');
    Route::post('/search/live/approve', [LiveSearchController::class, 'approveEoc'])->name('search.live.approve');
    Route::get('/eoc', [EocEventController::class, 'index'])->name('eoc.index');
    Route::get('/eoc/export', EocExportController::class)->name('eoc.export');

    // EOC event management (edit, delete)
    Route::get('/eoc/{eocEvent}/edit', [EocEventController::class, 'edit'])->name('eoc.edit');
    Route::put('/eoc/{eocEvent}', [EocEventController::class, 'update'])->name('eoc.update');
    Route::delete('/eoc/{eocEvent}', [EocEventController::class, 'destroy'])->name('eoc.destroy');

    // Claims import must come before the resource so `claims/import`
    // is not captured by `claims/{claim}`.
    Route::get('claims/import', [ClaimController::class, 'importForm'])->name('claims.import');
    Route::post('claims/import', [ClaimController::class, 'import'])->name('claims.import.store');

    // Claims (both roles, scoped by policy)
    Route::resource('claims', ClaimController::class);
    Route::post('claims/{claim}/assess', [ClaimController::class, 'assess'])->name('claims.assess');
    Route::post('claims/{claim}/override', [ClaimController::class, 'override'])->name('claims.override');
    Route::get('claims/{claim}/report', [ClaimController::class, 'downloadReport'])->name('claims.report');
    Route::post('claims/{claim}/ai-triage', [ClaimController::class, 'aiTriage'])->name('claims.ai-triage');
    Route::post('claims/{claim}/ai-research', [ClaimController::class, 'aiResearch'])->name('claims.ai-research');
    Route::get('claims/{claim}/live-search', [ClaimController::class, 'liveSearchBothAirports'])->name('claims.live-search');

    // Flight verification: check real-time flight status from external APIs
    Route::get('claims/{claim}/verify-flight', [ClaimController::class, 'verifyFlightStatus'])->name('claims.verify-flight');

    // Claim evidence attachments (PDFs and screenshots)
    Route::post('claims/{claim}/attachments', [ClaimAttachmentController::class, 'store'])->name('claims.attachments.store');
    Route::post('claims/{claim}/attachments/{attachment}/process-ocr', [ClaimAttachmentController::class, 'processOcr'])->name('claims.attachments.process-ocr');
    Route::post('claims/{claim}/attachments/{attachment}/extract-boarding-pass', [ClaimAttachmentController::class, 'extractBoardingPass'])->name('claims.attachments.extract-boarding-pass');
    Route::post('claims/{claim}/attachments/{attachment}/apply-boarding-pass', [ClaimAttachmentController::class, 'applyBoardingPass'])->name('claims.attachments.apply-boarding-pass');
    Route::get('claims/{claim}/attachments/{attachment}/download', [ClaimAttachmentController::class, 'download'])->name('claims.attachments.download');
    Route::delete('claims/{claim}/attachments/{attachment}', [ClaimAttachmentController::class, 'destroy'])->name('claims.attachments.destroy');

    // Airline submission drafts: prepared by the tool, approved and sent
    // manually by a human — the tool never contacts airlines.
    Route::post('claims/{claim}/submission-draft', [ClaimSubmissionDraftController::class, 'store'])->name('claims.submission-draft.store');
    Route::post('claims/{claim}/submission-drafts/{draft}/approve', [ClaimSubmissionDraftController::class, 'approve'])->name('claims.submission-draft.approve');

    // Data Coverage
    Route::get('data/coverage', [DataController::class, 'coverage'])->name('data.coverage');
});

// Admin only
Route::middleware(['auth', EnsureAdmin::class])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [AdminController::class, 'users'])->name('users');
    Route::post('/users', [AdminController::class, 'createUser'])->name('users.create');
    Route::get('/settings', [AdminController::class, 'settings'])->name('settings');
    Route::get('/audit-log', [AuditController::class, 'index'])->name('audit');
    Route::get('/eoc/import', [EocImportController::class, 'form'])->name('eoc.import');
    Route::post('/eoc/import', [EocImportController::class, 'import'])->name('eoc.import.store');
});

// Agent only
Route::middleware(['auth', EnsureAgent::class])->prefix('agent')->name('agent.')->group(function () {
    Route::get('/queue', [ClaimController::class, 'agentQueue'])->name('queue');
});
