<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Optional self-hosted SearXNG metasearch (AGPL-3.0, no API key).
    // Empty by default: Live Search then uses Google News only. Opt in by
    // setting SEARXNG_URL (e.g. http://searxng:8080) to also query your
    // instance, which widens retrieval across its engines; results still
    // pass the same trusted-source verification below.
    'searxng' => [
        'url' => env('SEARXNG_URL'),
    ],

    // Deprecated: Google's Custom Search JSON API is closed to new customers
    // and existing customers can use it only until 1 January 2027. Kept for
    // existing deployments that already have a key + CX; do not configure
    // for new setups. Both values must be set to enable.
    'google_search' => [
        'key' => env('GOOGLE_SEARCH_API_KEY'),
        'cx' => env('GOOGLE_SEARCH_CX'),
    ],

    // Optional Brave Search API (independent index). Current pricing
    // (checked 2026-12-18): $5 per 1,000 requests with $5 in free credits
    // every month (~1,000 requests) and 50 queries/second capacity. Set
    // BRAVE_SEARCH_API_KEY to enable; empty keeps Google News only.
    'brave_search' => [
        'key' => env('BRAVE_SEARCH_API_KEY'),
    ],

    // Optional Tavily Search API (independent index). Current pricing
    // (checked 2026-12-18): Free tier 1,000 credits/month, paid plans
    // available. Set TAVILY_API_KEY to enable; empty keeps Google News only.
    'tavily' => [
        'key' => env('TAVILY_API_KEY'),
    ],

    // Master switch for hosted AI calls (see NVIDIA_AI_ENABLED in .env).
    'nvidia_ai_enabled' => env('NVIDIA_AI_ENABLED', true),

    // Live Search AI analysis is opt-in only: the deterministic report is the
    // default, and no hosted call is made unless this is explicitly enabled.
    // search_budget_seconds is the hard wall-clock cap across engines.
    'live_search' => [
        'ai_analysis' => env('LIVE_SEARCH_AI_ANALYSIS', false),
        'provider' => env('LIVE_SEARCH_AI_PROVIDER'),
        'model' => env('LIVE_SEARCH_AI_MODEL'),
        'freellmapi_model' => env('LIVE_SEARCH_AI_FREELLMAPI_MODEL'),
        'timeout' => env('LIVE_SEARCH_AI_TIMEOUT_SECONDS', 20),
        'search_budget_seconds' => env('LIVE_SEARCH_SEARCH_BUDGET_SECONDS', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat provider selection (OpenAI-compatible modules)
    |--------------------------------------------------------------------------
    | AI_PROVIDER picks the default gateway for chat features: "nvidia"
    | (default) or "freellmapi" (local FreeLLMAPI gateway). Individual
    | features can override it with their own *_PROVIDER env var (see the
    | per-feature sections below). Specialized non-chat endpoints
    | (Decider /decisions, rerank, OCR CV, ASR gRPC, Kumo, cuOpt) are
    | NVIDIA-only and ignore this setting.
    */
    'ai' => [
        'provider' => env('AI_PROVIDER', 'nvidia'),
        // When true, automatically selects models based on task complexity:
        // - simple: lightweight model for fast responses
        // - medium: balanced model for typical queries
        // - complex: powerful model for detailed analysis
        'optimize_by_complexity' => env('AI_OPTIMIZE_BY_COMPLEXITY', false),
    ],

    // NVIDIA API (NIM / Perplexity Decider). Set NVIDIA_API_KEY in .env.
    'nvidia' => [
        'key' => env('NVIDIA_API_KEY'),
        'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
        'model' => env('NVIDIA_MODEL', 'nvidia/nemotron-3-ultra-550b-a55b'),
    ],

    // FreeLLMAPI — local OpenAI-compatible gateway (fallback chain over free
    // providers). FREELLMAPI_MODEL "auto" lets the gateway pick a fast model;
    // "fusion" ensembles several models and routinely takes minutes, so the
    // resolver floors its timeout at 240s. Never commit the gateway key.
    // WARNING: Fusion model is SLOW by design - avoid in interactive features.
    // Use FREELLMAPI_MODEL=auto for fastest response times.
    // To enable Fusion (not recommended for interactive use), set FREELLMAPI_FUSION_ALLOWED=true in .env
    'freellmapi' => [
        'key' => env('FREELLMAPI_API_KEY'),
        'base_url' => env('FREELLMAPI_BASE_URL', 'http://127.0.0.1:31415/v1'),
        'model' => env('FREELLMAPI_MODEL', 'auto'),
        'vision_model' => env('FREELLMAPI_VISION_MODEL'),
        'timeout' => env('FREELLMAPI_TIMEOUT', 120),
        'fusion_allowed' => env('FREELLMAPI_FUSION_ALLOWED', false),
    ],

    'nemotron_embed' => [
        'key' => env('NEMOTRON_EMBED_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('NEMOTRON_EMBED_BASE_URL', env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1')),
        'model' => env('NEMOTRON_EMBED_MODEL', 'nvidia/nemotron-3.5-embed-8b'),
    ],

    'nemotron_rerank' => [
        'key' => env('NEMOTRON_RERANK_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('NEMOTRON_RERANK_BASE_URL', 'https://ai.api.nvidia.com/v1'),
        'endpoint' => env('NEMOTRON_RERANK_ENDPOINT', 'https://ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking'),
        'model' => env('NEMOTRON_RERANK_MODEL', 'nvidia/nemotron-3.5-rerank-1b'),
    ],

    // Perplexity Decider — structured decisions (noul, choice, score)
    // Uses NVIDIA_DECISION_MODEL from .env (perplexity-ai/pplx-decider-v1.3)
    'nemotron_decision' => [
        'key' => env('NVIDIA_API_KEY'),
        'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
        'model' => env('NVIDIA_DECISION_MODEL', 'perplexity-ai/pplx-decider-v1.3'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat features (switchable via ChatProviderResolver)
    |--------------------------------------------------------------------------
    | Each section may set "provider" (nvidia|freellmapi) to override the
    | global AI_PROVIDER for that feature only, plus "freellmapi_model" to
    | name the gateway model for that feature (default: the feature's own
    | model label, so specialized protocols keep their model on either
    | provider). Specific keys fall back to NVIDIA_API_KEY when blank.
    */
    'safety_guard' => [
        'provider' => env('SAFETY_GUARD_PROVIDER'),
        'key' => env('NEMOTRON_SAFETY_GUARD_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('NEMOTRON_SAFETY_GUARD_BASE_URL'),
        'model' => env('NEMOTRON_SAFETY_GUARD_MODEL', 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3'),
        'freellmapi_model' => env('SAFETY_GUARD_FREELLMAPI_MODEL'),
        'timeout' => env('NEMOTRON_SAFETY_GUARD_TIMEOUT_SECONDS', 120),
    ],

    'content_safety' => [
        // Image/text moderation is cloud-only and disabled by default.
        'enabled' => env('CONTENT_SAFETY_ENABLED', false),
        'provider' => env('CONTENT_SAFETY_PROVIDER'),
        'key' => env('CONTENT_SAFETY_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('CONTENT_SAFETY_BASE_URL'),
        'model' => env('CONTENT_SAFETY_MODEL', 'nvidia/nemotron-3.5-content-safety'),
        'freellmapi_model' => env('CONTENT_SAFETY_FREELLMAPI_MODEL'),
        'timeout' => env('CONTENT_SAFETY_TIMEOUT_SECONDS', 120),
    ],

    'gliner_pii' => [
        // Local regex redaction by default; cloud GLiNER is opt-in via
        // GLINER_PII_PROVIDER=freellmapi|nvidia. "disabled" fails closed.
        'provider' => env('GLINER_PII_PROVIDER', 'local'),
        'key' => env('GLINER_PII_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('GLINER_PII_BASE_URL'),
        'model' => env('GLINER_PII_MODEL', 'fastino/gliner2-pii'),
        'freellmapi_model' => env('GLINER_PII_FREELLMAPI_MODEL'),
        'labels' => array_values(array_filter(array_map('trim', explode(',', (string) env('GLINER_PII_LABELS', 'person,email,phone_number,passport_number,address,date_of_birth,account_id,sensitive_account_id,government_id'))))),
        'threshold' => env('GLINER_PII_THRESHOLD', 0.3),
        'timeout' => env('GLINER_PII_TIMEOUT_SECONDS', 120),
    ],

    'riva_translate' => [
        'provider' => env('RIVA_TRANSLATE_PROVIDER'),
        'key' => env('RIVA_TRANSLATE_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('RIVA_TRANSLATE_BASE_URL'),
        'model' => env('RIVA_TRANSLATE_MODEL', 'nvidia/riva-translate-4b-instruct-v2'),
        'freellmapi_model' => env('RIVA_TRANSLATE_FREELLMAPI_MODEL'),
        'target_language' => env('RIVA_TRANSLATE_TARGET_LANGUAGE', 'en'),
        'timeout' => env('RIVA_TRANSLATE_TIMEOUT_SECONDS', 120),
    ],

    // Boarding-pass extraction: BCBP barcode decode (local sidecar) plus a
    // multimodal vision fallback for printed fields (e.g. e-ticket number).
    // Vision is a generic chat prompt, so it may switch provider and falls
    // back to the other provider when the selected one has no key.
    'boarding_pass' => [
        // Local-only by default: BCBP barcode parsing runs locally and the
        // external vision fallback stays off unless explicitly enabled with
        // BOARDING_PASS_EXTERNAL_VISION_ENABLED=true plus a cloud provider.
        'provider' => env('BOARDING_PASS_PROVIDER', 'local'),
        'external_vision_enabled' => env('BOARDING_PASS_EXTERNAL_VISION_ENABLED', false),
        'key' => env('BOARDING_PASS_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('BOARDING_PASS_BASE_URL'),
        'vision_model' => env('BOARDING_PASS_VISION_MODEL', 'nvidia/nemotron-3.5-super-vl-120b-a12b'),
        'freellmapi_model' => env('BOARDING_PASS_FREELLMAPI_MODEL'),
        'python' => env('BOARDING_PASS_PYTHON', env('NEMOTRON_OCR_V2_PYTHON', 'python')),
        'barcode_script' => env('BOARDING_PASS_BARCODE_SCRIPT'),
        'timeout' => env('BOARDING_PASS_TIMEOUT', 240),
    ],

    // Attachment OCR pipeline: local Tesseract by default (no API key, no
    // document leaves the machine). OCR_PROVIDER=nvidia delegates to the
    // Nemotron OCR service below; OCR_PROVIDER=disabled turns it off.
    'ocr' => [
        'provider' => env('OCR_PROVIDER', 'local'),
        'tesseract_binary' => env('OCR_TESSERACT_BINARY', 'tesseract'),
        'tesseract_lang' => env('OCR_TESSERACT_LANG', 'eng'),
        'timeout' => env('OCR_TIMEOUT_SECONDS', 60),
        'max_file_mb' => env('OCR_MAX_FILE_MB', 10),
        'pdf_max_pages' => env('OCR_PDF_MAX_PAGES', 20),
        'pdf_python' => env('OCR_PDF_PYTHON', env('NEMOTRON_OCR_V2_PYTHON', 'python')),
        'pdf_script' => env('OCR_PDF_SCRIPT', base_path('scripts/pdf_to_images.py')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Specialized NVIDIA-only features (non-chat endpoints)
    |--------------------------------------------------------------------------
    | These keep their own env wiring below; FreeLLMAPI cannot serve them.
    */
    'nemotron_ocr_v2' => [
        'key' => env('NEMOTRON_OCR_V2_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('NEMOTRON_OCR_V2_BASE_URL', 'https://ai.api.nvidia.com/v1'),
        'endpoint' => env('NEMOTRON_OCR_V2_ENDPOINT'),
        'model' => env('NEMOTRON_OCR_V2_MODEL', 'nvidia/nemotron-ocr-v2'),
        'pdf_python' => env('NEMOTRON_OCR_V2_PYTHON', 'python'),
        'pdf_script' => env('NEMOTRON_OCR_V2_PDF_SCRIPT', base_path('scripts/pdf_to_images.py')),
        'pdf_dpi' => env('NEMOTRON_OCR_V2_PDF_DPI', 200),
        'pdf_max_pages' => env('NEMOTRON_OCR_V2_PDF_MAX_PAGES', 20),
        'timeout' => env('NEMOTRON_OCR_V2_TIMEOUT_SECONDS', 180),
    ],

    'nemotron_ocr_v1' => [
        'key' => env('NEMOTRON_OCR_V1_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('NEMOTRON_OCR_V1_BASE_URL', 'https://ai.api.nvidia.com/v1'),
        'endpoint' => env('NEMOTRON_OCR_V1_ENDPOINT', 'https://ai.api.nvidia.com/v1/cv/nvidia/nemoretriever-ocr-v1'),
        'model' => env('NEMOTRON_OCR_V1_MODEL', 'nvidia/nemoretriever-ocr-v1'),
    ],

    'nemotron_asr' => [
        'key' => env('NEMOTRON_ASR_API_KEY') ?: env('NVIDIA_API_KEY'),
        'python' => env('NEMOTRON_ASR_PYTHON', 'python'),
        'script' => env('NEMOTRON_ASR_SCRIPT', base_path('scripts/nemotron_asr_riva.py')),
        'language' => env('NEMOTRON_ASR_LANGUAGE', 'en-US'),
        'grpc_uri' => env('NEMOTRON_ASR_GRPC_URI', 'grpc.nvcf.nvidia.com:443'),
        'function_id' => env('NEMOTRON_ASR_FUNCTION_ID'),
        'timeout' => env('NEMOTRON_ASR_TIMEOUT_SECONDS', 300),
    ],

    'kumo_tabular' => [
        'enabled' => env('KUMO_TABULAR_ENABLED', false),
        'key' => env('KUMO_TABULAR_API_KEY') ?: env('NVIDIA_API_KEY'),
        'base_url' => env('KUMO_TABULAR_BASE_URL', 'https://ai.api.nvidia.com/v1'),
        'endpoint' => env('KUMO_TABULAR_ENDPOINT', 'https://ai.api.nvidia.com/v1/structured-data/nvidia/kumo-tabular/predictions'),
        'model' => env('KUMO_TABULAR_MODEL', 'kumo-tabular'),
        'timeout' => env('KUMO_TABULAR_TIMEOUT_SECONDS', 180),
    ],

    'cuopt' => [
        'enabled' => env('CUOPT_ENABLED', false),
        'key' => env('CUOPT_API_KEY') ?: env('NVIDIA_API_KEY'),
        'invoke_url' => env('CUOPT_INVOKE_URL', 'https://optimize.api.nvidia.com/v1/nvidia/cuopt'),
        'status_url' => env('CUOPT_STATUS_URL', 'https://optimize.api.nvidia.com/v1/status/'),
        'timeout' => env('CUOPT_TIMEOUT_SECONDS', 120),
        'poll_interval' => env('CUOPT_POLL_INTERVAL_SECONDS', 2),
        'poll_attempts' => env('CUOPT_POLL_ATTEMPTS', 30),
    ],

    'colabfold_msa_search' => [
        'enabled' => env('COLABFOLD_MSA_SEARCH_ENABLED', false),
        'key' => env('COLABFOLD_MSA_SEARCH_API_KEY'),
        'base_url' => env('COLABFOLD_MSA_SEARCH_BASE_URL', 'https://health.api.nvidia.com/v1/biology/colabfold/msa-search/predict'),
    ],

    // Flight status verification API (AviationStack - free tier available)
    // Get API key at https://aviationstack.com/
    // Free tier: 50 requests per month
    // For production, consider paid plans or alternative APIs like OpenFlights
    'aviationstack' => [
        'key' => env('AVIATIONSTACK_API_KEY'),
        'base_url' => env('AVIATIONSTACK_BASE_URL', 'http://api.aviationstack.com/v1'),
    ],

];
