<?php

namespace App\Services\Research;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * NVIDIA NIM — ColabFold MSA Search.
 *
 * Submits a protein sequence to the ColabFold MSA Search NIM
 * (POST https://health.api.nvidia.com/v1/biology/colabfold/msa-search/predict)
 * and returns Multiple Sequence Alignment results as plain arrays.
 *
 * Requires COLABFOLD_MSA_SEARCH_API_KEY in .env (read from
 * config('services.colabfold_msa_search.key')).
 *
 * Engine failures are reported, not hidden — callers get a plain array with
 * an 'error' key when the API is unreachable or misconfigured.
 *
 * @see https://build.nvidia.com/colabfold/msa-search/apireference
 */
class ColabFoldMsaSearch
{
    private const TIMEOUT_SECONDS = 120;

    private const DEFAULT_ENDPOINT = 'https://health.api.nvidia.com/v1/biology/colabfold/msa-search/predict';

    private const MAX_SEQUENCE_LENGTH = 4096;

    /**
     * Run an MSA search for a protein sequence and return alignments as plain arrays.
     *
     * @param  string  $sequence  Amino acid sequence (single-letter codes) or FASTA.
     * @param  array{databases?: array<string>, e_value?: float, iterations?: int, output_alignment_formats?: array<string>, search_type?: string}  $options
     * @return array{results: array<array<string, mixed>>, metrics: array<string, mixed>|null, error: string|null, model: string|null, endpoint: string|null}
     */
    public function search(string $sequence, array $options = []): array
    {
        if (! (bool) config('services.colabfold_msa_search.enabled', false)) {
            return $this->failure('ColabFold MSA Search disabled (COLABFOLD_MSA_SEARCH_ENABLED=false).', null, 'disabled');
        }

        $key = trim((string) config('services.colabfold_msa_search.key', ''));
        $configuredEndpoint = (string) config('services.colabfold_msa_search.base_url', self::DEFAULT_ENDPOINT);

        if ($key === '') {
            return $this->failure('COLABFOLD_MSA_SEARCH_API_KEY not configured — set it in .env', null, 'unavailable');
        }

        [$sequence, $error] = $this->prepareSequence($sequence);
        if ($error !== null) {
            return $this->failure($error);
        }

        $payload = array_filter([
            'sequence' => $sequence,
            'databases' => $options['databases'] ?? null,
            'e_value' => $options['e_value'] ?? 0.0001,
            'iterations' => $options['iterations'] ?? 1,
            'output_alignment_formats' => $options['output_alignment_formats'] ?? ['a3m', 'fasta'],
            'search_type' => $options['search_type'] ?? 'colabfold',
        ], fn ($value) => $value !== null);

        $endpoints = $this->endpointCandidates($configuredEndpoint);
        $lastError = 'No endpoint could be reached.';
        $lastEndpoint = $endpoints[0] ?? self::DEFAULT_ENDPOINT;

        foreach ($endpoints as $index => $endpoint) {
            $lastEndpoint = $endpoint;

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$key,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])
                    ->post($endpoint, $payload);
            } catch (\Throwable $e) {
                $lastError = 'ColabFold MSA Search error: '.$e->getMessage();

                // Connection problems: try the next known-good endpoint.
                continue;
            }

            if ($response->failed()) {
                $lastError = 'ColabFold MSA Search error (HTTP '.$response->status().'): '.$this->errorDetail($response->json(), $response->body());

                // 404 usually means the host/path is wrong — fall back to the
                // official endpoint before giving up.
                if ($response->status() === 404 && $index < count($endpoints) - 1) {
                    continue;
                }

                return $this->failure($lastError, $endpoint);
            }

            $data = $response->json();
            if (! is_array($data)) {
                return $this->failure('ColabFold MSA Search error: unexpected non-JSON response.', $endpoint);
            }

            return [
                'status' => 'completed',
                'results' => $this->normaliseResults($data),
                'metrics' => is_array($data['metrics'] ?? null) ? $data['metrics'] : null,
                'error' => null,
                'model' => 'colabfold-msa-search',
                'endpoint' => $endpoint,
            ];
        }

        return $this->failure($lastError, $lastEndpoint);
    }

    /**
     * @return array{0: string, 1: string|null} [clean sequence, error]
     */
    private function prepareSequence(string $sequence): array
    {
        $sequence = trim($sequence);
        if ($sequence === '') {
            return ['', 'No protein sequence provided.'];
        }

        // Accept FASTA: drop the header line(s), join the residues.
        if (str_starts_with($sequence, '>')) {
            $lines = preg_split('/\R/', $sequence) ?: [];
            $sequence = implode('', array_filter(
                $lines,
                fn ($line) => ! str_starts_with(trim($line), '>')
            ));
        }

        $sequence = strtoupper((string) preg_replace('/\s+/', '', $sequence));

        if ($sequence === '' || ! preg_match('/^[ARNDCQEGHILKMFPSTWYV]+$/', $sequence)) {
            return ['', 'Invalid protein sequence: use single-letter amino acid codes only (ARNDCQEGHILKMFPSTWYV).'];
        }

        if (strlen($sequence) > self::MAX_SEQUENCE_LENGTH) {
            return ['', 'Protein sequence too long: maximum '.self::MAX_SEQUENCE_LENGTH.' residues.'];
        }

        return [$sequence, null];
    }

    /**
     * Configured URL first, then the official NVIDIA endpoint. A configured
     * base ending in /msa-search is upgraded to its /predict path.
     *
     * @return array<string>
     */
    private function endpointCandidates(string $configured): array
    {
        $candidates = [];

        $add = function (string $url) use (&$candidates): void {
            $url = rtrim(trim($url), '/');
            if ($url === '') {
                return;
            }
            if (str_ends_with($url, '/msa-search')) {
                $url .= '/predict';
            }
            if (! in_array($url, $candidates, true)) {
                $candidates[] = $url;
            }
        };

        $add($configured);
        $add(self::DEFAULT_ENDPOINT);

        return $candidates;
    }

    /**
     * Flatten the NIM response into one row per database/format alignment.
     *
     * Response shape: { alignments: { <database>: { <format>: { alignment, format } } }, metrics: {...} }
     *
     * @return array<array<string, mixed>>
     */
    private function normaliseResults(array $data): array
    {
        $alignments = $data['alignments'] ?? [];
        if (! is_array($alignments)) {
            return [];
        }

        $results = [];

        foreach ($alignments as $database => $formats) {
            if (! is_array($formats)) {
                continue;
            }

            foreach ($formats as $format => $record) {
                $alignment = is_array($record)
                    ? (string) ($record['alignment'] ?? '')
                    : (string) $record;

                if ($alignment === '') {
                    continue;
                }

                $results[] = [
                    'title' => 'ColabFold MSA — '.$database.' ('.$format.')',
                    'database' => (string) $database,
                    'format' => is_array($record) ? (string) ($record['format'] ?? $format) : (string) $format,
                    'content' => $alignment,
                    'snippet' => substr($alignment, 0, 300),
                    'sequences' => substr_count($alignment, '>'),
                    'source' => 'ColabFold MSA Search',
                    'engine' => 'colabfold_msa_search',
                    'date' => Carbon::now()->toDateString(),
                ];
            }
        }

        return $results;
    }

    private function errorDetail(?array $json, string $body): string
    {
        if (is_array($json)) {
            $error = $json['error'] ?? null;
            if (is_array($error)) {
                return (string) ($error['message'] ?? $error['detail'] ?? json_encode($error));
            }
            if (is_string($error)) {
                return $error;
            }
            if (isset($json['detail'])) {
                return is_string($json['detail']) ? $json['detail'] : json_encode($json['detail']);
            }
        }

        $body = trim($body);

        return $body !== '' ? substr($body, 0, 300) : 'Unknown error.';
    }

    /**
     * @return array{results: array, metrics: null, error: string, model: string, endpoint: string|null}
     */
    private function failure(string $error, ?string $endpoint = null, string $status = 'error'): array
    {
        return [
            'status' => $status,
            'results' => [],
            'metrics' => null,
            'error' => $error,
            'model' => 'colabfold-msa-search',
            'endpoint' => $endpoint,
        ];
    }
}
