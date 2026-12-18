---
name: aviation-nvidia-modules
description: Registry of NVIDIA AI modules installed in the Aviation Evidence project and their status. Use when the user asks which NVIDIA modules are active, what is next to add, to activate/install a module, or to check module status. Triggers include "what modules are active", "what's next", "add the next module", "module list", and named NVIDIA models (Embed, Rerank, OCR, ASR, Decider, cuOpt, MSA Search, GLiNER).
---

# Aviation Evidence — NVIDIA module registry

Keep this list current whenever a module is installed or activated. Keys live only in `.env` (gitignored); never print key values in chat or logs.

Master switch: `NVIDIA_AI_ENABLED=true` in `.env` / `config/services.php` (`nvidia_ai_enabled`). Keep it enabled — modules stay active.

## Active modules

| Module | Model / endpoint | Where it works | Status |
|---|---|---|---|
| Embeddings | `nvidia/nemotron-3.5-embed-8b` (`NEMOTRON_EMBED_*`) | `NemotronEmbedService`; 1185 EoC + 3 court records indexed; semantic matches in Live Search | Active |
| Reranking | `nvidia/nemotron-3.5-rerank-1b` (`NEMOTRON_RERANK_*`) | `NemotronRerankService`; relevance ranking section in Live Search | Active |
| OCR | `nvidia/nemotron-ocr-v2` (`NEMOTRON_OCR_V2_*`) | `NemotronOcrService` on claim image uploads; extracted text shown per attachment | Active for images. PDFs preserved, PDF-to-image conversion still pending. OCR v1 endpoint retired 2026-05-18 — do not call it |
| ASR | `nvidia/nemotron-asr-streaming` via Riva gRPC (`grpc.nvcf.nvidia.com:443`, function `bb0837de-8c7b-481f-9ec8-ef5663e9c1fa`) | `NemotronAsrService` → `scripts/nemotron_asr_riva.py` sidecar on audio uploads; transcript shown per attachment | Active. Requires `pip install nvidia-riva-client`. WAV 16 kHz mono works best; other containers need conversion |
| PII redaction | `fastino/gliner2-pii` (`GLINER_PII_*`, chat-completions with `labels` + `threshold`) | `GlinerPiiService` redacts OCR text and transcripts on upload; redacted copies + entity list stored per attachment | Active. Original text preserved for authorized users; redacted copy is the share-safe version |
| Safety Guard | `nvidia/llama-3.1-nemotron-safety-guard-8b-v3` (`NEMOTRON_SAFETY_GUARD_*`) | `SafetyGuardService` screens Claim AI prompts/responses (blocks unsafe, fail-open on guard errors) and attachment OCR/transcript text with stored verdict + categories | Active. `nemotron-3.5-content-safety` (multimodal/image moderation) is a possible later add-on |
| Translation | `nvidia/riva-translate-4b-instruct-v2` (`RIVA_TRANSLATE_*`, system message = language pair e.g. `de-en`) | `RivaTranslateService` translates non-English OCR/transcript text on upload (English skipped by stopword detection); stored per attachment, then PII-redacted | Active. The downloadable `riva-translate-1.6b` NIM is not used |
| Structured decisions | Perplexity Decider v1.3 (`NVIDIA_DECISION_MODEL`) | Live Search structured review + affected-airport list via `AnalysisGenerator` (wraps `PerplexityDecider`); Claim AI triage/research | Active |
| Chat research | `services.nvidia.model` (`NVIDIA_MODEL`) | `NvidiaResearcher` service | Active |
| Live Search AI synthesis | `services.nvidia.model` (`NVIDIA_MODEL`; optional `LIVE_SEARCH_AI_*` overrides) via `ChatProviderResolver` | Optional advisory `AiReportSynthesizer` fills `report['ai_synthesis']` above the deterministic report; sends parsed intent, grouped `source_groups` (`primary`/`alternates`, each row minimal id/publisher/date/snippet) with stable report `source_id`s, and `date_anchors` (asked dates plus real dated source publication dates inside the date window); prompt states alternates are duplicate/syndicated copies, not independent confirmation, forbids inferring/inventing dates, and tells the model a `null` source date is undated; validates citations/scope/airports/dates server-side (fake ids dropped, AI `dates` and scope dates must match `date_anchors` only, and with zero anchors AI dates are forced empty with null scope dates); never mutates tiers, verification, approval defaults or EoC | Active (opt-in: `LIVE_SEARCH_AI_ANALYSIS=true`, default off) |
| Route optimization | NVIDIA cuOpt (`CUOPT_*`) | `CuOptRouting` service + `php artisan cuopt:test` | Active, live test passed |
| Protein MSA | ColabFold MSA Search (`COLABFOLD_MSA_SEARCH_*`) | `ColabFoldMsaSearch` + `php artisan colabfold:test` | Active (non-aviation utility) |
| Web search engines | Google News RSS (default); SearXNG, Google Programmable Search, Brave Search (env-gated) | `App\Services\Search\Engines\*` adapters behind `SearchEngineInterface`, orchestrated by `LiveSearchService`, then `SourceTierEvaluator`/`ResultFilterer` verification (incl. metro-cluster + Turkish-name normalization). Self-hosted SearXNG instance ships with the repo: `docker-compose.searxng.yml` + `deploy/searxng/settings.yml` (JSON API enabled), docs in `docs/searxng.md` | Active |

## Next module to add

**Synthetic Video Detector** — flag AI-generated/fake incident videos among uploaded evidence. Add env placeholders when the user approves, following the same pattern as the other modules.

After that, in order: Kumo Tabular (advisory claim prediction), Nemotron 3.5 Content Safety (image moderation for uploads).

## Rules for adding a module

1. Add env placeholders to `.env` and `.env.example`; never paste or echo key values.
2. Add config block in `config/services.php` with dedicated-key fallback to `NVIDIA_API_KEY`.
3. Implement service in `app/Services/Research/` (or fitting namespace), returning plain arrays with `error` instead of throwing.
4. Wire into the relevant flow (upload processing, Live Search, Claim AI) and surface a labelled UI section.
5. Add unit tests with faked HTTP/sidecar output, run the relevant feature tests, then one real endpoint smoke test.
6. Update this registry: move the module to Active and set the next module.
