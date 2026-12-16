<?php

namespace App\Services\Research;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Base client for NVIDIA NIM API calls.
 *
 * Provides common HTTP client setup with authentication and timeout
 * configuration for all NVIDIA API services.
 */
class NvidiaApiClient
{
    private const DEFAULT_TIMEOUT_SECONDS = 120;
    private const DEFAULT_BASE_URL = 'https://integrate.api.nvidia.com/v1';

    protected string $baseUrl;
    protected string $key;
    protected int $timeout;
    protected ?string $configKey;

    public function __construct(
        ?string $baseUrl = null,
        ?string $key = null,
        ?int $timeout = null,
        ?string $configKey = null
    ) {
        $this->configKey = $configKey;

        if ($configKey !== null) {
            $config = (array) config('services.'.$configKey, []);
            // Honour a per-service timeout from config when set.
            $this->timeout = $timeout ?? (isset($config['timeout']) ? max(1, (int) $config['timeout']) : self::DEFAULT_TIMEOUT_SECONDS);
            // A full "endpoint" URL (e.g. the reranker) wins over "base_url":
            // those services POST to '' and expect the complete URL.
            $base = $config['endpoint'] ?? $config['base_url'] ?? self::DEFAULT_BASE_URL;
            $this->baseUrl = $baseUrl ?? trim((string) $base);
            $this->key = $key ?? trim((string) ($config['key'] ?? ''));
        } else {
            $this->timeout = $timeout ?? self::DEFAULT_TIMEOUT_SECONDS;
            $this->baseUrl = $baseUrl ?? self::DEFAULT_BASE_URL;
            $this->key = $key ?? '';
        }
    }

    /**
     * Make a POST request to the NVIDIA API.
     */
    public function post(string $endpoint, array $data = []): Response
    {
        if ($endpoint === '') {
            $url = rtrim($this->baseUrl, '/');
        } else {
            $url = rtrim($this->baseUrl, '/').($endpoint[0] === '/' ? $endpoint : '/'.$endpoint);
        }

        return Http::timeout($this->timeout)
            ->withHeaders([
                'Authorization' => 'Bearer '.$this->key,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post($url, $data);
    }

    /**
     * Extract error detail from a response.
     */
    public function errorDetail(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $detail = $json['detail'] ?? $json['error'] ?? null;
            if (is_string($detail)) {
                return $detail;
            }
            if (is_array($detail)) {
                return (string) ($detail['message'] ?? json_encode($detail));
            }
            return (string) json_encode($json);
        }

        $body = trim($response->body());
        return $body !== '' ? substr($body, 0, 300) : 'Unknown error.';
    }

    /**
     * Check if API key is configured.
     */
    public function hasApiKey(): bool
    {
        return $this->key !== '';
    }

    /**
     * Get the configured API key.
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * Get the configured base URL.
     */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }
}