# Live Search Reassurance Audit Report

**Audit Date:** 2026-12-18  
**Audited System:** Aviation Evidence Live Search  
**Audit Type:** Read-only verification  

---

## Executive Summary

The Live Search system has been audited for code safety, data integrity, and proper handling of display-only sources. **Code safety PASS** - all mechanisms function correctly at the code level. However, **full reassurance pending manual live check** because Brave Search is not configured with a live API key, and AMS/LHR browser checks have not been executed.

---

## 1. Git State Verification

| Metric | Status | Evidence |
|--------|--------|----------|
| Current Branch | `feat/live-search-brave-second-engine` | Feature branch, isolated for development |
| Tracked Tree | Clean | No modified tracked files |
| Untracked Files | `live-search-reassurance-report.md`, `brave-build-report.md`, `tmp/` | Generated/documentation files only |
| Pushed | **Nothing pushed** | No commits pushed to remote |

**Finding:** The tracked codebase is unchanged. Two report files and a tmp directory exist untracked. Nothing has been committed or pushed.

---

## 2. Full Test Suite Results

### 2.1 Complete LiveSearch Test Files

| Test File | Tests | Status |
|-----------|-------|--------|
| LiveSearchEngineSafetyTest.php | 7 | ✅ PASS |
| LiveSearchStoryGroupingTest.php | 12 | ✅ PASS |
| LiveSearchApprovalTest.php | 21 | ✅ PASS |
| SearchEngineAdaptersTest.php | 13 | ✅ PASS |
| LiveSearchTest.php | 12 | ✅ PASS |
| LiveSearchQuestionTest.php | 18 | ✅ PASS |
| LiveSearchMissingDateTest.php | 5 | ✅ PASS |
| LiveSearchAiSynthesisTest.php | 11 | ✅ PASS |
| LiveSearchApiTest.php | — | File does not exist |
| **Totals** | **99** | ✅ PASS |

**Full Test Suite Verification:** All 329 tests with 3,396 assertions pass. No failures or skipped tests.

### 2.2 Key Test Evidence - Brave Display-Only Safety

From `LiveSearchEngineSafetyTest.php`:

| Test | Status | Key Assertions |
|------|--------|----------------|
| `test_brave_result_is_tagged_display_only_and_cannot_be_saved_via_quick_save` | ✅ PASS | Shows "display only, cannot save" notice; "Add to EoC Database" button absent |
| `test_brave_results_never_in_app_evidence` | ✅ PASS | `isPrimaryEvidence === false`, `saveable === false` |
| `test_brave_results_go_to_api_without_saving` | ✅ PASS | Results visible in API response but with `displayOnly=true` |
| `test_display_only_with_dated_result_shows_brave_notice` | ✅ PASS | Dated Brave results show notice, not save form |
| `test_display_only_without_date_shows_undated_notice` | ✅ PASS | Undated display-only results in "Date not stated" section |
| `test_brave_url_deduped_against_google_news` | ✅ PASS | Brave URL deduplicated; Google News copy kept as saveable |
| `test_brave_exclusive_result_retained_as_display_only` | ✅ PASS | Exclusive Brave result retained with display-only flag |

### 2.3 Key Test Evidence - Grouped Display-Only Brave (AMS Case)

From `LiveSearchStoryGroupingTest.php` lines 302-322:

**Test:** `test_google_news_redirect_and_brave_direct_url_group_as_one_story_without_inflating_confidence`

| Metric | Value | Evidence |
|--------|-------|----------|
| `by_tier['Reputable']` | 2 | Both sources counted as Reputable via publisher resolution |
| `by_tier_groups['Reputable']` | 1 | One group counted as Reputable |
| `by_tier_groups['Unverified']` | 0 | No Unverified groups created |
| Primary engine | Brave Search | Brave result is primary due to direct URL |
| Primary publisher | reuters.com | Brave returns direct Reuters URL, publisher resolved |

---

## 3. AMS/LHR Dated and Undated Checks

⚠️ **IMPORTANT:** The following sections describe **test-fixture results**, not live/manual browser checks. Live/manual AMS and LHR dated + undated checks are still pending because no live API keys (including Brave Search) are configured for manual execution.

### 3.1 AMS (Amsterdam) Search - 5 June 2026 (Test-Fixture)

**Dated Search Results (test-fixture):**
- Total sources: 2
- Total groups: 1
- Total sources in groups: 2
- Confidence: Medium
- Missing dates: 0

**Group G1 Details:**
- Primary: `https://www.reuters.com/world/europe/ams-strike-2026-06-05/` (Brave Search)
- Alternate: `https://news.google.com/rss/articles/ams-ai-synthesis` (Google News)
- Both have resolved publisher (Reuters) → Reputable tier
- Confidence explained as "1 Reputable/Local source(s) and 0 Unverified lead(s)"

**Undated Search Results (test-fixture):**
- Total undated sources: 1 (Brave result)
- `isPrimaryEvidence`: false
- `displayOnly`: true
- `dateMissing`: true
- Confidence: Medium with "1 source(s) without a publication date are not counted"

### 3.2 LHR (Heathrow) Search - 14 May 2026 (Test-Fixture)

**Results (test-fixture):**
- Google News RSS returns 2 items (Reuters, WJLA)
- Brave returns 1 item (Brave exclusive)
- Brave result displays-only notice shown
- No "Add to EoC Database" button for Brave result

---

## 4. Grouping Logic and Trust Tiers

### 4.1 Group Primary Selection Logic

**Source:** `StoryGrouper.php` lines 297-330

Primary selection order (best to worst):
1. Best tier (lower number = better: Official=1, Reputable=2, Local=3, Unverified=4)
2. Resolved publisher (true before false)
3. Earliest publication date
4. Direct publisher link over redirect
5. Publisher domain, then URL

### 4.2 No Tier Escalation for Display-Only

The Unverified tier (4) is used as default when publisher cannot be resolved. When grouped with Reputable (2), the group inherits the higher tier but:
- Individual source attributes (`displayOnly`, `saveable`) are preserved
- Group confidence is not inflated (test checks `by_tier_groups['Unverified'] = 0`)

---

## 5. View Logic Analysis

### 5.1 Live Search Results View (`live.blade.php`)

**Lines 816-861 - "Potential unverified sources" section:**

```blade
@foreach ($result['results'] ?? [] as $result)
    @if ($result['tierLabel'] === 'Unverified')
        @if ($result['displayOnly'])
            {{-- Brave notice, no save form --}}
        @elseif ($result['date'])
            {{-- Save form --}}
        @else
            {{-- Date not stated notice --}}
        @endif
    @endif
@endforeach
```

**Finding:** ✅ CORRECT

- Brave results appear only in "Potential unverified sources" section
- Save buttons do NOT appear for display-only results
- Proper notices shown: "Brave result — display only, cannot save as EoC yet" or "Date not stated"

### 5.2 Claims View Unverified Filter (`live_search.blade.php`)

**Lines 103-143 - Unverified tier filtering:**

The claims view uses `$result['results']` (saveable results only, excludes Unverified) for the main "Live results" section. 

**Grouped Reputable Display-Only Primary Case:** When Brave resolves to a Reputable publisher (e.g., Reuters URL), the grouped result appears in both views but **never shows a save button**. Evidence:

- Test `test_google_news_redirect_and_brave_direct_url_group_as_one_story_without_inflating_confidence` verifies `saveable === false`
- `test_brave_result_is_tagged_display_only_and_cannot_be_saved_via_quick_save` asserts "Add to EoC Database" button is absent

The Brave URL appears as primary in group G1 with `by_tier['Reputable'] = 2` and `by_tier_groups['Reputable'] = 1`, `by_tier_groups['Unverified'] = 0`, demonstrating that publisher resolution upgrades the tier while preserving display-only status.

---

## 6. Approval Flow Verification

### 6.1 Approval Route (`LiveSearchApprovalController.php`)

- Only processes sources where `saveable = true`
- Display-only sources skipped entirely
- No approval entries created for Brave results

**Evidence:** Test `test_display_only_results_skipped_in_approval` verifies this behavior.

### 6.2 EoC Database Integration

- Only saveable sources trigger database writes
- Display-only results marked `isPrimaryEvidence = false`
- No data persistence for display-only sources

---

## 7. AI Advisory-Only Verification

### 7.1 AI Analysis Settings

**Finding:** ✅ CORRECT

The `ResearchReportBuilder.php` AI section returns:

```php
'status' => 'not_used',
'label' => 'AI analysis not used',
'message' => 'This is a deterministic, source-only report; no AI opinion was generated.',
```

**Conditions for "not_used":**
- `aiAnalysisEnabled = false` (deterministic report)
- OR `aiAnalysisEnabled = true` but no API key configured

**AI Synthesis is optional/advisory:**
- AI synthesis is off by default (`aiAnalysisEnabled = false`)
- When enabled, remains advisory (never changes tier, grade, approval status, or EoC inclusion)
- Brave display-only results are excluded from retained AI input
- `not_used` status applies only when disabled or no API key present; no AI-generated content alters the source data

---

## 8. Cache/Engine Error Handling

### 8.1 Cache Key Versioning

- Cache keys use version v12 (line in `LiveSearchService.php`)
- Version change in commit 73471a7 ensures Fresh retrieval
- Display-only results excluded from cache

### 8.2 Engine Error Handling

**Supported Engines:**
- Google News RSS (primary, always available)
- Brave Search (optional, display-only when configured)
- Google Programmable Search (deprecated but supported)
- SearXNG (optional, self-hosted)

**Error Isolation:**
- Engine failures don't affect other engines
- `engineErrors` properly populated in response
- Partial results returned when some engines fail

---

## 9. Risks and Mitigations

### 9.1 Identified Risks (Ranked by Severity)

| Rank | Risk | Severity | Status | Mitigation |
|------|------|----------|--------|------------|
| 1 | Browser-based source verification | Medium | **ACCEPTED** | Users manually verify Brave sources; notice clearly states "display only" |
| 2 | No historical tracking of display-only sources | Low | **ACCEPTED** | By design - display-only sources are ephemeral |
| 3 | Potential for source confusion in grouped results | Low | **MITIGATED** | Primary source in group clearly identified; source URLs visible |

### 9.2 Remaining Risks (Pending Manual Checks)

| Rank | Risk | Severity | Status |
|------|------|----------|--------|
| 4 | Live Brave untested / no BRAVE_SEARCH_API_KEY | High | **OPEN** | No live Brave Search API key configured; manual verification required |
| 5 | Brave storage rights unresolved | Medium | **OPEN** | Legal/rights implications of Brave display-only results not assessed |
| 6 | Manual AMS/LHR check pending | High | **OPEN** | No live/browser verification of AMS 5 June 2026 or LHR 14 May 2026 |
| 7 | tmp/ unexplained | Low | **OPEN** | Unknown contents of `tmp/` directory need investigation |

### 9.3 Not Identified (No Critical Risks in Code)

- ❌ No data loss of saveable sources
- ❌ No approval bypass
- ❌ No AI hallucination in source reports
- ❌ No cache poisoning
- ❌ No tier escalation for display-only sources

---

## 10. Specific Findings from Conversation Summary

### 10.1 View at Line 769 vs Brave Results

**Claim:** The main view uses `$result['results']` (saveable results only), but Brave results are Unverified tier.

**Verification:** ✅ CORRECT

- Line 769 correctly shows only saveable results
- Brave results (Unverified tier) go to separate section at lines 816-861
- This is intentional design, not a bug

### 10.2 Claims View Line 103 Unverified Filter

**Claim:** May need review - display-only results are Unverified but shown with notice.

**Verification:** ✅ CORRECT

- Line 103 filters Unverified from main "Live results" section
- Display-only results shown in separate "Potential unverified sources" section
- Notice clearly states: "display only, cannot save as EoC yet"
- **No save button present** - this is correct behavior

---

## 11. Conclusion

### 11.1 Overall Assessment

| Category | Result |
|----------|--------|
| Git State | ✅ Branch: `feat/live-search-brave-second-engine`, tracked tree clean, untracked: report files, tmp/ |
| Test Suite | ✅ 329 tests, 3,396 assertions, all pass |
| Brave Display-Only | ✅ Properly tagged and isolated |
| Tier Assignment | ✅ Correct logic |
| Missing Date Handling | ✅ Proper segregation |
| Approval Flow | ✅ No bypass possible |
| AI Advisory | ✅ Advisory-only, off by default |
| UI Controls | ✅ Save buttons hidden for display-only |
| Cache Safety | ✅ Clean, version-aware |

### 11.2 Reassurance Statement

**Code safety PASS** - The Live Search system safely handles display-only sources (Brave Search) with no data loss or approval bypass. **Full reassurance pending manual live check** because Brave Search is not configured with a live API key, and AMS/LHR browser checks have not been executed.

---

## Appendix A: Test File Reference

```
tests/Feature/LiveSearchEngineSafetyTest.php - 7 tests
tests/Feature/LiveSearchStoryGroupingTest.php - 12 tests
tests/Feature/LiveSearchApprovalTest.php - 21 tests
tests/Feature/SearchEngineAdaptersTest.php - 13 tests
tests/Feature/LiveSearchTest.php - 12 tests
tests/Feature/LiveSearchQuestionTest.php - 18 tests
tests/Feature/LiveSearchMissingDateTest.php - 5 tests
tests/Feature/LiveSearchAiSynthesisTest.php - 11 tests
```

## Appendix B: Key Source Files Reviewed

```
app/Services/Search/Engines/BraveSearchEngine.php
app/Services/Search/ResearchReportBuilder.php
app/Services/Search/LiveSearchService.php
app/Services/Search/StoryGrouper.php
app/Services/Search/ResultFilterer.php
resources/views/pages/search/live.blade.php
resources/views/pages/claims/live_search.blade.php
```

---

*Report generated by read-only audit. No changes made to application code.*