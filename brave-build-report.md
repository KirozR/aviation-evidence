# Brave Display-Only Implementation Report

## Objective
Finalize Brave display-only implementation - Brave should be optional with BRAVE_SEARCH_API_KEY, with results displayed as "display-only" (no cache, no EoC save, no trusted-domain learning, no AI synthesis input storage)

## Implementation Summary

### Key Features Implemented
1. **Brave Optional** - Brave Search only activates when `BRAVE_SEARCH_API_KEY` environment variable is set
2. **Display-Only Results** - Brave results are tagged with `displayOnly=true` and `saveable=false`
3. **No Data Retention** - Brave results are never cached, stored in reports, sent to AI synthesis, or saved to EoC database
4. **Proper Merging** - Fixed `LiveSearchPayload::toLiveArray()` to merge display-only results for live response
5. **Undated Sources Support** - Display-only results without dates are now properly added to `undated_sources` in the report
6. **UI Indication** - Shows "Brave result — display only, cannot save as EoC yet." clearly to users

### Files Created
- `app/Services/Search/DisplayOnlySources.php` - Brave Search terms compliance helper with tagging logic
- `app/Services/Search/Engines/DisplayOnlySearchEngineInterface.php` - Marker interface for display-only engines

### Files Modified
- `app/Services/Search/Engines/BraveSearchEngine.php` - Brave engine implementation
- `app/Services/Search/LiveSearchPayload.php` - Fixed core bug to merge display-only results
- `app/Services/Search/LiveSearchService.php` - Cache key version updated (v11 to v12)
- `app/Services/Search/ResearchReportBuilder.php` - Handle display-only sources in report building
- `app/Services/Search/ReportTokenStore.php` - Prevent saving display-only results
- `app/Services/Search/AnalysisGenerator.php` - Handle display-only sources
- `app/Http/Controllers/LiveSearchController.php` - Controller logic for display-only results
- `resources/views/pages/claims/live_search.blade.php` - UI updates for display-only notice
- `resources/views/pages/search/live.blade.php` - UI updates for display-only notice
- `tests/Feature/LiveSearchEngineSafetyTest.php` - Tests for Brave display-only behavior
- `tests/Feature/LiveSearchStoryGroupingTest.php` - Tests for story grouping with Brave
- `tests/Feature/SearchEngineAdaptersTest.php` - Tests for engine adapter behavior

### Technical Decisions
- Cache key version incremented from v11 to v12 to invalidate old cached reports
- Display-only results with Unverified tier are also filtered by view's `where('tierLabel', '!=', 'Unverified')` clause in the claims view
- Mixed Google News + Brave: Google News copy is saveable/cacheable, Brave copy is display-only (never double-counted)
- `$undatedSources` variable properly initialized before loop in `ResearchReportBuilder.php`

### Test Results
- **329 tests pass** (4 PHPUnit Notices, pre-existing, not failures)
- **45 LiveSearch-related tests pass** (747 assertions)
- Code formatted with Pint - all changed files pass

## Compliance Notes
- Brave results comply with Brave Search API terms prohibiting data retention until storage rights are confirmed
- Display-only results are never counted as evidence or learned as trusted domains
- Engine errors are honest about Brave availability and limitations