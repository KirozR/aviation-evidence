# Pending Tasks

Recorded 2026-12-15. Nothing below is approved to start until the user says "go".

## 1. Court website links in Court Decision search

**Status:** Pending — user said "not yet" (2026-12-15). Do not start until told.

**Requested behaviour:** User adds a court website link in the Court Decision
search (`/search/cases`). The AI search checks that site and results come up.
User then chooses per result whether to add it to the database or not.

**Scope (agreed Tier 1 MVP, est. 3–4 hours hands-on):**

1. Add-link form on the Court Decisions page + storage (e.g. `court_sources`
   table: court name, jurisdiction, website/domain, optional search-URL
   template, active flag).
2. AI search using added links: `site:<domain>` queries through the existing
   engines (Google News RSS / SearXNG / Google Search / Brave) + existing
   Perplexity decider classification ("genuine EC261/UK261 court decision vs
   news"), candidates capped (~10) for cost/time.
3. Results list with a per-result "Add" button: saves to `court_decisions`
   as unverified (`is_verified = false`), dedupes by `source_url`,
   audit-logged. Not clicking = nothing stored.
4. Tests (faked HTTP) + live verification against a real court site.

**Known current state to build on:**

- `/search/cases` currently searches only the local `court_decisions` table.
- `CourtDecisionSearchService` exists but is broken/invisible: it passes the
  user query as an airport code and the jurisdiction as a date into
  `LiveSearchService::search()`, and `liveResults` is never rendered in
  `resources/views/pages/search/cases.blade.php`. No tests cover it.
- `CourtDecision` already has `source_url`, `source_name`, `document_url`.
- `TrustedDomain` model/policy is a reusable pattern for the link registry.

**Out of scope (Tier 2, only if requested later):** exhaustive per-site
crawling/import of a court's full archive — est. 4–10h per site (BAILII,
National Archives Case Law, EUR-Lex/Curia, CourtListener differ), plus
scheduling and robots/ToS handling.

**Expectation set with user:** results come from search-engine indexes of the
added sites (top matches per search), not a full archive crawl.

## 2. Strix security scanning tool (https://github.com/usestrix/strix)

**Status:** Pending — user said "we will run it later" (2026-12-15). Do not
install or run until told. **SkillSpector was chosen and run first**
(2026-12-15): NVIDIA SkillSpector v2.14.0 static scan of all installed
skills in the personal archive `C:\D\Kiro\Project\My Skills\` — 9 SAFE,
5 CAUTION, 1 DO_NOT_INSTALL (`laravel-best-practices`, driven by
documentation examples; see archive `PROVENANCE.md` + reports under
`reports\skillspector-2026-12-15\`); reviewed findings accepted into
exact-fingerprint baselines in the archive's `baselines\` folder, all
skills kept installed. Strix itself remains pending,
ideally before any online deployment.

**Agreed facts:**

- Strix itself is free/open-source locally (Apache-2.0); cost is the user's
  LLM API usage (or ChatGPT subscription sign-in). Strix Cloud/Enterprise are
  the paid options.
- Prerequisites: Docker running + an LLM API key.
- Checked on this PC 2026-12-15: Docker NOT installed, WSL NOT installed,
  Python 3.14 present, `uv`/`pipx` not installed. Realistic local route:
  install WSL2 + Docker Desktop (possible reboot), then Strix via
  `curl -sSL https://strix.ai/install | bash` in WSL; first run pulls the
  sandbox image. Alternative: Strix Cloud (skip Docker, uploads source,
  paid platform).
- Strix Cloud option (checked pricing 2026-12-15, https://strix.ai/pricing):
  dashboard at https://app.strix.ai opens anytime in a browser, scans run on
  Strix's servers — nothing runs on this PC. Cloud pentests are normally
  pay-per-test (~$100–400, price shown before launch; Pro platform
  $29/dev/month; 7-day trial excludes pentest charges), BUT Strix is free
  for public open-source repositories. This repo is PUBLIC
  (github.com/KirozR/aviation-evidence), so connecting it should qualify
  for the free OSS route — confirm the price shown at signup before
  launching any test. Caveats: cloud uploads the source (ensure no secrets
  are committed), and cloud live/dynamic tests cannot reach
  http://127.0.0.1:8001 — code scans via the connected repo still work.

**Estimate given to user (2026-12-15):** quick scan + report ~1.5–3h elapsed;
full autonomous pentest + report ~2.5–6h elapsed, including prerequisite
installation and review of findings. Fixing findings is extra.

**Before starting, user must decide:** quick vs full scan; local Docker route
vs Strix Cloud; which LLM provider/key; target (local code only vs also the
live app at http://127.0.0.1:8001, grey-box with test credentials).

## 3. Private (agents-only) online access via a free hyperlink

**Status:** Explored 2026-12-15 at user's request (free tools only). Not yet
approved to build/deploy.

**Requirement:** App reachable anytime from a link without this PC's server
running; private — only agents who receive the link (and log in) can use it,
not the general public.

**Research findings (official pages checked 2026-12-15; web search API was
unavailable, HTTP 402):**

- **Alwaysdata Free** (alwaysdata.com/en/pricing): €0/month lifetime, 1 GB
  SSD, 256 MB RAM, ¼ CPU, `alwaysdata.net` subdomain, free SSL. App vendor
  is ~65 MB / storage ~2 MB, so disk is sufficient. Best fit so far.
- **InfinityFree** (infinityfree.com): free forever, no card, 5 GB disk,
  PHP 8.4 (app requires PHP ^8.2, Laravel 13), MySQL, free subdomain
  (`*.rf.gd` / `*.great-site.net`). No SSH/Composer — vendor must be
  uploaded manually; stricter shared-host resource limits.
- **Render Free**: spins down after 15 min idle (~1 min wake); ephemeral
  filesystem loses local files incl. SQLite DB on every restart/spin-down;
  free Postgres expires after 30 days. **Unsuitable without rework.**
- **Fly.io**: pricing page lists paid machine plans only; no free-forever
  tier found.

**Privacy model (free-only):** the URL is on the public internet but the app
itself is login-gated (admin-created accounts only, no self-registration;
agents see only their assigned claims). Truly network-private access
(Cloudflare Zero Trust free tier in front of a custom domain, or a tunnel)
requires a custom domain and/or an always-on machine, so it is not
100% free/always-on.

**Risks to verify before deploying:** shared-host CPU/execution-time caps vs
Live Search's 40–90s requests (the 300s `set_time_limit` fix may be capped
by the host); outbound AI/engine calls from the host; SQLite → MySQL
migration; API keys in server `.env`; upload/storage permissions.

**Rough deployment effort:** ~1–2 hours including a live test of Live Search
and AI triage from the host.

## 4. Boarding-pass reader (extract passenger/date/booking ref/e-ticket/route)

**Status:** IMPLEMENTED 2026-12-15 after user said "go" (barcode + vision
version). Extraction runs from the claim page per attachment ("Extract
Boarding Pass"), results are reviewed inline with per-field sources
(barcode/vision), and an explicit Apply action writes booking ref /
passenger / e-ticket (new claim columns) and/or flight legs. Verified:
BCBP parser against reference test vectors, sidecar QR round-trip, and a
full extractor E2E on a generated BCBP QR (rolled back, no DB residue).
Vision model: `nvidia/nemotron-3.5-super-vl-120b-a12b` (present on the
project's Nvidia key; the earlier default `llama-3.2-90b-vision` returned
404). Known limits: BCBP parser reads the first leg per barcode (extra
legs come from vision/other barcodes); Julian/partial dates resolve the
year closest to the claim's flight date; vision extraction can be slow
(240s timeout, extraction request 600s).

**Existing state found (2026-12-15):**

- Attachment uploads (PDF/PNG/JPG/WebP, max 10 MB) are stored but nothing
  processes them: `ClaimAttachmentController@store` never calls the OCR
  pipeline.
- `NemotronOcrService` exists (Nvidia OCR v2; PDFs rendered to PNGs via the
  `scripts/pdf_to_images.py` PyMuPDF sidecar), plus ASR/translate/PII/safety
  services with `processAttachment()` methods — but no caller/command wires
  them up.
- Latent bug: `ClaimAttachment::$fillable` lacks the `ocr_*`/safety fields,
  so `saveResult()`'s `update()` silently discards OCR results.
- `Claim` has `booking_ref` but no passenger-name or e-ticket columns.

**Recommended approach (barcode-first, vision fallback):**

1. **BCBP barcode decode (primary, free/deterministic):** paper and
   electronic passes carry an Aztec/QR/PDF417 code in IATA Barcoded
   Boarding Pass format encoding passenger name, booking/PNR reference,
   flight number, date (day-of-year) and origin/destination. Decode with
   free `zxing-cpp` via a Python sidecar (same pattern as
   `scripts/pdf_to_images.py`).
2. **OCR/vision fallback (secondary):** the existing Nemotron OCR, or a
   multimodal vision call (pattern already used by
   `ContentSafetyService`) returning JSON fields — needed for the printed
   e-ticket number (usually NOT in the barcode) and for photos/screenshots
   where the barcode is unreadable.
3. **Human confirm step:** extracted fields shown editable before applying
   to the claim (booking ref + matching leg flight/route/date), because
   vision can misread digits. Store raw extraction + per-field source
   (barcode vs OCR/vision) on the attachment.

**Estimates given to user (2026-12-15):** vision-only MVP ~2–3h;
barcode+vision robust version ~4–6h including fixing the dormant OCR
wiring/fillable bug, BCBP parser, merge/confidence logic, confirm UI and
tests. Needs 2–3 sample boarding passes (one paper photo, one electronic
PDF/screenshot) as test fixtures when approved.

**Samples received 2026-12-15 (in chat only — not saved to disk/repo; this
repo is PUBLIC, so real pass images must never be committed. Keep fixtures
local-only/gitignored or use synthetic copies in CI):**

1. Paper photo, two Air India stubs in one image (multi-leg): printed
   e-ticket number visible, vertical barcodes at stub edges, wrinkled,
   left edge cropped. Best handled by vision/OCR; barcode decode may
   struggle with angle/crop.
2. easyJet mobile screenshot (expired pass): clean text (route, flight,
   passenger, seat, times) but faded low-contrast QR — barcode likely
   undecodable; year not shown on the pass. Vision/OCR path.
3. TUI wallet screenshot: sharp dark QR (BCBP decode likely), text layers
   clean; flight date only derivable from the gate-closes line; no booking
   ref or e-ticket printed visibly (barcode may carry the booking ref).

**Still needed when approved:** the original image files saved locally
(e.g. uploaded as attachments on a test claim or placed in a private local
folder) to use as fixtures.
