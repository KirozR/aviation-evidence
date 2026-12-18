<?php

namespace App\Services\Optimization;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class CuOptRouting
{
    /**
     * Submit an optimized-routing job.
     *
     * @param  array<string, mixed>  $payload  NVIDIA cuOpt payload.
     * @return array{status: string, http_status: int|null, request_id: string|null, result: array<string, mixed>|null, error: string|null}
     */
    public function optimize(array $payload): array
    {
        if (! (bool) config('services.cuopt.enabled', false)) {
            return $this->failure('cuOpt disabled (CUOPT_ENABLED=false).', null, null, 'disabled');
        }

        $key = trim((string) config('services.cuopt.key', ''));
        $invokeUrl = rtrim((string) config('services.cuopt.invoke_url', 'https://optimize.api.nvidia.com/v1/nvidia/cuopt'), '/');

        if ($key === '') {
            return $this->failure('CUOPT_API_KEY not configured — set CUOPT_API_KEY or NVIDIA_API_KEY in .env.', null, null, 'unavailable');
        }

        try {
            $response = Http::timeout((int) config('services.cuopt.timeout', 120))
                ->withHeaders($this->headers($key))
                ->post($invokeUrl, $payload);
        } catch (\Throwable $e) {
            return $this->failure('cuOpt request error: '.$e->getMessage(), null, null);
        }

        $requestId = $this->requestId($response);

        if ($response->status() === 202 && $requestId !== null) {
            return $this->poll($key, $requestId);
        }

        if ($response->failed()) {
            return $this->failure($this->errorDetail($response), $response->status(), $requestId);
        }

        $json = $response->json();

        return [
            'status' => 'completed',
            'http_status' => $response->status(),
            'request_id' => $requestId,
            'result' => is_array($json) ? $json : null,
            'error' => null,
        ];
    }

    /**
     * Poll the NVIDIA status endpoint until the job completes or polling is exhausted.
     *
     * @return array{status: string, http_status: int|null, request_id: string|null, result: array<string, mixed>|null, error: string|null}
     */
    private function poll(string $key, string $requestId): array
    {
        $statusUrl = rtrim((string) config('services.cuopt.status_url', 'https://optimize.api.nvidia.com/v1/status/'), '/').'/'.$requestId;
        $attempts = max(1, (int) config('services.cuopt.poll_attempts', 30));
        $interval = max(0, (int) config('services.cuopt.poll_interval', 2));

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $response = Http::timeout((int) config('services.cuopt.timeout', 120))
                    ->withHeaders($this->headers($key))
                    ->get($statusUrl);
            } catch (\Throwable $e) {
                return $this->failure('cuOpt status request error: '.$e->getMessage(), null, $requestId);
            }

            $responseRequestId = $this->requestId($response);
            if ($responseRequestId !== null) {
                $requestId = $responseRequestId;
            }

            if ($response->failed()) {
                return $this->failure($this->errorDetail($response), $response->status(), $requestId);
            }

            $json = $response->json();
            if (! is_array($json)) {
                return $this->failure('cuOpt status returned a non-JSON response.', $response->status(), $requestId);
            }

            $status = strtolower((string) ($json['status'] ?? $json['state'] ?? ''));
            if ($status !== '' && in_array($status, ['202', 'accepted', 'pending', 'processing', 'in_progress', 'queued', 'running'], true)) {
                if ($interval > 0 && $attempt < $attempts - 1) {
                    sleep($interval);
                }

                continue;
            }

            if ($status !== '' && in_array($status, ['failed', 'error', 'cancelled', 'canceled'], true)) {
                return $this->failure('cuOpt job failed: '.$this->errorDetail($response), $response->status(), $requestId);
            }

            // NVIDIA may return the completed result directly even without a
            // status field, or use status="completed" / "succeeded".
            return [
                'status' => 'completed',
                'http_status' => $response->status(),
                'request_id' => $requestId,
                'result' => $json,
                'error' => null,
            ];
        }

        return $this->failure('cuOpt job still processing after polling timeout.', 202, $requestId);
    }

    private function headers(string $key): array
    {
        return [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
    }

    private function requestId(Response $response): ?string
    {
        $header = $response->header('nvcf-reqid')
            ?? $response->header('NVCF-REQID')
            ?? $response->header('x-nvcf-reqid');

        return is_string($header) && trim($header) !== '' ? trim($header) : null;
    }

    private function errorDetail(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $error = $json['error'] ?? $json['detail'] ?? null;
            if (is_string($error)) {
                return $error;
            }
            if (is_array($error)) {
                return (string) ($error['message'] ?? json_encode($error));
            }

            return (string) json_encode($json);
        }

        $body = trim($response->body());

        return $body !== '' ? substr($body, 0, 500) : 'Unknown cuOpt error.';
    }

    /**
     * @return array{status: string, http_status: int|null, request_id: string|null, result: null, error: string}
     */
    private function failure(string $error, ?int $httpStatus, ?string $requestId, string $status = 'error'): array
    {
        return [
            'status' => $status,
            'http_status' => $httpStatus,
            'request_id' => $requestId,
            'result' => null,
            'error' => $error,
        ];
    }
}
