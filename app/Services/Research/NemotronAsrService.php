<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Nemotron ASR Streaming via the Riva gRPC sidecar.
 *
 * The hosted model is served over Riva gRPC (grpc.nvcf.nvidia.com:443),
 * not REST, so PHP delegates to scripts/nemotron_asr_riva.py, which uses
 * the nvidia-riva-client Python package. The API key is passed through the
 * process environment only — never as a command-line argument.
 */
class NemotronAsrService
{
    private const MODEL_LABEL = 'nvidia/nemotron-asr-streaming';

    /**
     * @return array{status: string, model: string|null, transcript: string, payload: array<string, mixed>|null, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $absolutePath = Storage::disk('local')->path($attachment->file_path);
        if (! is_file($absolutePath)) {
            return $this->fail($attachment, 'Original audio attachment file is missing.');
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return $this->fail($attachment, 'NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).');
        }

        $key = trim((string) config('services.nemotron_asr.key', ''));
        if ($key === '') {
            return $this->fail($attachment, 'Nemotron ASR API key not configured (NEMOTRON_ASR_API_KEY / NVIDIA_API_KEY).');
        }

        $python = trim((string) config('services.nemotron_asr.python', 'python'));
        $script = (string) config('services.nemotron_asr.script', base_path('scripts/nemotron_asr_riva.py'));
        if (! is_file($script)) {
            return $this->fail($attachment, 'ASR sidecar script not found: '.$script);
        }

        $language = (string) config('services.nemotron_asr.language', 'en-US');

        $process = new Process([$python, $script, $absolutePath, '--language', $language]);
        $process->setTimeout((int) config('services.nemotron_asr.timeout', 300));
        $process->setEnv([
            'NVIDIA_ASR_API_KEY' => $key,
            'NEMOTRON_ASR_FUNCTION_ID' => (string) config('services.nemotron_asr.function_id', ''),
            'NEMOTRON_ASR_GRPC_URI' => (string) config('services.nemotron_asr.grpc_uri', ''),
            'NEMOTRON_ASR_LANGUAGE' => $language,
        ]);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return $this->fail($attachment, 'ASR sidecar could not start: '.$e->getMessage());
        }

        $output = trim($process->getOutput());
        $decoded = $output !== '' ? json_decode($output, true) : null;

        if (! is_array($decoded)) {
            $detail = trim($process->getErrorOutput());
            Log::warning('Nemotron ASR sidecar returned non-JSON output', ['detail' => substr($detail, 0, 300)]);

            return $this->fail($attachment, 'ASR sidecar returned no usable result.'.($detail !== '' ? ' '.$detail : ''));
        }

        $result = [
            'status' => (string) ($decoded['status'] ?? 'error'),
            'model' => self::MODEL_LABEL,
            'transcript' => trim((string) ($decoded['transcript'] ?? '')),
            'payload' => $decoded,
            'error' => isset($decoded['error']) && $decoded['error'] !== null ? (string) $decoded['error'] : null,
        ];

        if ($result['status'] !== 'completed') {
            $result['error'] ??= 'ASR completed without a usable transcript.';
        }

        $attachment->update([
            'transcript' => $result['transcript'] !== '' ? $result['transcript'] : null,
            'transcript_model' => $result['model'],
            'transcript_payload' => $result['payload'],
            'transcript_error' => $result['error'],
            'transcript_processed_at' => now(),
        ]);

        return $result;
    }

    /**
     * @return array{status: string, model: string|null, transcript: string, payload: array<string, mixed>|null, error: string}
     */
    private function fail(ClaimAttachment $attachment, string $error): array
    {
        $attachment->update([
            'transcript_model' => self::MODEL_LABEL,
            'transcript_error' => $error,
            'transcript_processed_at' => now(),
        ]);

        return [
            'status' => 'error',
            'model' => self::MODEL_LABEL,
            'transcript' => '',
            'payload' => null,
            'error' => $error,
        ];
    }
}
