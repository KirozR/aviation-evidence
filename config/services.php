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

    // Optional self-hosted SearXNG metasearch (free/open-source, no API key).
    // Empty by default: Live Search then uses Google News only. Set
    // SEARXNG_URL (e.g. http://searxng:8080) to also query your instance,
    // which widens retrieval across its engines; results still pass the
    // same trusted-source verification below.
    'searxng' => [
        'url' => env('SEARXNG_URL'),
    ],

    // Optional Google Programmable Search (official Google web results).
    // Free tier: 100 queries/day. Needs an API key (Google Cloud) and a
    // Programmable Search Engine ID (CX). Both must be set to enable.
    'google_search' => [
        'key' => env('GOOGLE_SEARCH_API_KEY'),
        'cx' => env('GOOGLE_SEARCH_CX'),
    ],

    // Optional Brave Search API (independent index). Free tier: 2,000
    // queries/month. Set BRAVE_SEARCH_API_KEY to enable.
    'brave_search' => [
        'key' => env('BRAVE_SEARCH_API_KEY'),
    ],

    // NVIDIA API (NIM / Perplexity Decider). Set NVIDIA_API_KEY in .env.
    'nvidia' => [
        'key' => env('NVIDIA_API_KEY'),
        'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
    ],

    'nemotron_embed' => [
        'key' => env('NVIDIA_API_KEY'),
        'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
        'model' => env('NEMOTRON_EMBED_MODEL', 'nvidia/nemotron-3.5-embed-8b'),
    ],

    'nemotron_rerank' => [
        'key' => env('NVIDIA_API_KEY'),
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

];
