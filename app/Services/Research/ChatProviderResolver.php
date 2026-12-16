<?php

namespace App\Services\Research;

/**
 * Resolves chat-completions provider settings for one feature module.
 *
 * Provider selection, in order:
 *   1. services.{feature}.provider   (per-feature env, e.g. BOARDING_PASS_PROVIDER)
 *   2. services.ai.provider          (global env AI_PROVIDER, default "nvidia")
 *   3. "nvidia"
 *
 * Supported providers: "nvidia" (services.nvidia.*) and "freellmapi"
 * (services.freellmapi.*, the local OpenAI-compatible gateway). Unknown
 * provider names fall back to "nvidia".
 *
 * Model resolution:
 *   - nvidia:     feature model/vision_model config, else the caller's default.
 *   - freellmapi: feature freellmapi_model/freellmapi_vision_model config, else
 *                 the caller's FreeLLMAPI default (specialized features pass
 *                 their own model label so the gateway serves the same model),
 *                 else services.freellmapi.vision_model (vision features),
 *                 else services.freellmapi.model (default "auto").
 *
 * Timeout resolution: per-feature timeout first; FreeLLMAPI additionally
 * honours services.freellmapi.timeout. The "fusion" gateway model is an
 * ensemble that routinely takes minutes (measured >90s for a trivial
 * prompt), so its timeout is floored at {@see self::FUSION_MIN_TIMEOUT}.
 *
 * Fallback: when $allowFallback is true and the selected provider has no
 * API key, the other provider is tried (generic prompts only — specialized
 * protocols such as the Safety Guard verdict format must not silently
 * switch to a generic model).
 */
class ChatProviderResolver
{
    public const PROVIDER_NVIDIA = 'nvidia';

    public const PROVIDER_FREELLMAPI = 'freellmapi';

    public const FUSION_MODEL = 'fusion';

    public const FUSION_MIN_TIMEOUT = 240;

    private const DEFAULT_NVIDIA_BASE_URL = 'https://integrate.api.nvidia.com/v1';

    private const DEFAULT_FREELLMAPI_BASE_URL = 'http://127.0.0.1:31415/v1';

    /**
     * @return array{provider: string, key: string, base_url: string, model: string, timeout: int, fallback_from: string|null}
     */
    public function resolve(
        string $feature,
        string $defaultModel,
        int $defaultTimeout = 120,
        bool $allowFallback = false,
        ?string $freellmapiModel = null,
        array $featureConfig = [],  // Optional override for query/context/complexity
    ): array {
        // Merge provided config with the feature config from config/services.php
        $baseConfig = (array) config('services.'.$feature, []);
        $featureConfig = array_merge($baseConfig, $featureConfig);

        $provider = $this->normaliseProvider(
            (string) ($featureConfig['provider'] ?? '') !== ''
                ? (string) $featureConfig['provider']
                : (string) config('services.ai.provider', self::PROVIDER_NVIDIA)
        );

        $resolved = $this->candidate($provider, $feature, $featureConfig, $defaultModel, $defaultTimeout, $freellmapiModel);

        if ($resolved['key'] === '' && $allowFallback) {
            $other = $provider === self::PROVIDER_FREELLMAPI ? self::PROVIDER_NVIDIA : self::PROVIDER_FREELLMAPI;
            $fallback = $this->candidate($other, $feature, $featureConfig, $defaultModel, $defaultTimeout, $freellmapiModel);
            if ($fallback['key'] !== '') {
                $fallback['fallback_from'] = $provider;

                return $fallback;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $featureConfig
     * @return array{provider: string, key: string, base_url: string, model: string, timeout: int, fallback_from: string|null}
     */
    private function candidate(
        string $provider,
        string $feature,
        array $featureConfig,
        string $defaultModel,
        int $defaultTimeout,
        ?string $freellmapiModel,
    ): array {
        // Extract query and context from feature config for complexity analysis
        $query = (string) ($featureConfig['query'] ?? '');
        $context = (string) ($featureConfig['context'] ?? '');
        
        // Check if complexity-based optimization is enabled
        $useComplexityOptimization = (bool) ($featureConfig['optimize_by_complexity'] ?? config('services.ai.optimize_by_complexity', false));

        if ($provider === self::PROVIDER_FREELLMAPI) {
            $model = $this->firstNonEmpty([
                $featureConfig['freellmapi_model'] ?? null,
                $featureConfig['freellmapi_vision_model'] ?? null,
                $freellmapiModel,
                ($featureConfig['vision_model'] ?? null) !== null ? config('services.freellmapi.vision_model') : null,
                $featureConfig['vision_model'] ?? null,
                config('services.freellmapi.model'),
            ]) ?? 'auto';

            $timeout = (int) ($featureConfig['freellmapi_timeout']
                ?? config('services.freellmapi.timeout')
                ?? $featureConfig['timeout']
                ?? $defaultTimeout);

            if ($model === self::FUSION_MODEL) {
                // WARNING: Fusion model is SLOW by design (ensembles multiple models).
                // Only allow when explicitly enabled via FREELLMAPI_FUSION_ALLOWED=true in .env
                // Otherwise, fall back to 'auto' for interactive features.
                if (config('services.freellmapi.fusion_allowed') !== true) {
                    $model = 'auto';
                    // Log a warning for debugging
                    \Log::warning("Fusion model blocked by safety guard; using 'auto' instead for feature: $feature");
                } else {
                    // Only apply the 240s timeout floor when Fusion is explicitly allowed
                    $timeout = max($timeout, self::FUSION_MIN_TIMEOUT);
                }
            }

            // Apply complexity optimization: replace with appropriate model based on task
            // For FreeLLMAPI, 'auto' means the gateway picks the best model
            if ($useComplexityOptimization && $model === 'auto') {
                $analyzer = app(TaskComplexityAnalyzer::class);
                $complexity = $analyzer->analyzeComplexity($query, $context);
                // FreeLLMAPI gateway handles model selection intelligently with 'auto'
                // But we can still set appropriate timeout based on complexity
                $timeout = max($timeout, $analyzer->getTimeoutForComplexity($complexity));
                \Log::info("FreeLLMAPI auto-selecting model for $feature: complexity=$complexity");
            }

            return [
                'provider' => self::PROVIDER_FREELLMAPI,
                'key' => $this->firstNonEmpty([
                    $featureConfig['freellmapi_key'] ?? null,
                    config('services.freellmapi.key'),
                ]) ?? '',
                'base_url' => rtrim($this->firstNonEmpty([
                    $featureConfig['freellmapi_base_url'] ?? null,
                    config('services.freellmapi.base_url'),
                ]) ?? self::DEFAULT_FREELLMAPI_BASE_URL, '/'),
                'model' => $model,
                'timeout' => $timeout,
                'fallback_from' => null,
            ];
        }

        // NVIDIA provider with complexity-based model selection
        $model = $this->firstNonEmpty([
            $featureConfig['model'] ?? null,
            $featureConfig['vision_model'] ?? null,
        ]) ?? $defaultModel;

        $timeout = (int) ($featureConfig['timeout'] ?? $defaultTimeout);

        // Apply complexity-based model selection when enabled and model is 'auto' or default
        if ($useComplexityOptimization) {
            $analyzer = app(TaskComplexityAnalyzer::class);
            $complexity = $analyzer->analyzeComplexity($query, $context);
            $model = $analyzer->getModelForComplexity($complexity, $provider, $featureConfig['vision_model'] ?? null);
            $timeout = max($timeout, $analyzer->getTimeoutForComplexity($complexity));

            \Log::info("Model auto-selected for $feature: complexity=$complexity, model=$model, timeout=$timeout");
        }

        return [
            'provider' => self::PROVIDER_NVIDIA,
            'key' => $this->firstNonEmpty([
                $featureConfig['key'] ?? null,
                config('services.nvidia.key'),
            ]) ?? '',
            'base_url' => rtrim($this->firstNonEmpty([
                $featureConfig['base_url'] ?? null,
                config('services.nvidia.base_url'),
            ]) ?? self::DEFAULT_NVIDIA_BASE_URL, '/'),
            'model' => $model,
            'timeout' => $timeout,
            'fallback_from' => null,
        ];
    }

    private function normaliseProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));

        return in_array($provider, [self::PROVIDER_NVIDIA, self::PROVIDER_FREELLMAPI], true)
            ? $provider
            : self::PROVIDER_NVIDIA;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
