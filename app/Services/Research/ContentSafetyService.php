<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * NVIDIA Nemotron 3.5 Content Safety — multimodal (text + image) moderation
 * for uploaded evidence. Complements the text-only Safety Guard: this model
 * can inspect the evidence image itself.
 *
 * Hosted endpoint: POST {base_url}/chat/completions with
 * chat_template_kwargs.request_categories=/categories.
 * Verdict text looks like: "User Safety: unsafe" (+ category labels).
 * Fail-open: errors are recorded, never thrown to callers.
 */
class ContentSafetyService
{
    private const MODEL_LABEL = 'nvidia/nemotron-3.5-content-safety';

    /**
     * @return array{status: string, verdict: string|null, categories: array<string>, error: string|null}
     */
    public function classify(string $text, ?string $imageDataUrl = null): array
    {
        if (trim($text) === '' && $imageDataUrl === null) {
            return ['status' => 'skipped', 'verdict' => null, 'categories' => [], 'error' => null];
        }

        if (! (bool) config('services.content_safety.enabled', false)) {
            return ['status' => 'disabled', 'verdict' => null, 'categories' => [], 'error' => 'Content safety moderation disabled locally (CONTENT_SAFETY_ENABLED=false); cloud moderation is optional.'];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return ['status' => 'error', 'verdict' => null, 'categories' => [], 'error' => 'NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).'];
        }

        $resolved = app(ChatProviderResolver::class)->resolve('content_safety', self::MODEL_LABEL, 120, false, self::MODEL_LABEL);
        $key = $resolved['key'];
        if ($key === '') {
            return ['status' => 'error', 'verdict' => null, 'categories' => [], 'error' => 'Content Safety API key not configured (CONTENT_SAFETY_API_KEY / NVIDIA_API_KEY / FREELLMAPI_API_KEY).'];
        }

        $baseUrl = $resolved['base_url'];
        $model = $resolved['model'];

        $parts = [];
        if (trim($text) !== '') {
            $parts[] = ['type' => 'text', 'text' => $text];
        }
        if ($imageDataUrl !== null && $imageDataUrl !== '') {
            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]];
        }

        try {
            $response = Http::timeout($resolved['timeout'])
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'messages' => [['role' => 'user', 'content' => $parts]],
                    'temperature' => 0,
                    'max_tokens' => 512,
                    'stream' => false,
                    'chat_template_kwargs' => [
                        'request_categories' => '/categories',
                        'enable_thinking' => false,
                    ],
                ]);

            if ($response->failed()) {
                return ['status' => 'error', 'verdict' => null, 'categories' => [], 'error' => 'Content Safety error (HTTP '.$response->status().'): '.$this->errorDetail($response)];
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');
            $parsed = $this->parseVerdict($content);

            if ($parsed['verdict'] === null) {
                return ['status' => 'error', 'verdict' => null, 'categories' => [], 'error' => 'Content Safety returned an unexpected verdict format.'];
            }

            return ['status' => 'completed', 'verdict' => $parsed['verdict'], 'categories' => $parsed['categories'], 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'verdict' => null, 'categories' => [], 'error' => 'Content Safety error: '.$e->getMessage()];
        }
    }

    /**
     * @return array{status: string, verdict: string|null, categories: array<string>, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $attachment->refresh();

        $mime = (string) $attachment->mime_type;
        $text = trim((string) ($attachment->ocr_text_translated ?: $attachment->ocr_text ?: $attachment->transcript_translated ?: $attachment->transcript));
        $imageDataUrl = null;

        if (str_starts_with($mime, 'image/')) {
            $path = Storage::disk('local')->path($attachment->file_path);
            $bytes = is_file($path) ? @file_get_contents($path) : false;
            if (is_string($bytes) && $bytes !== '') {
                $normalized = $mime === 'image/jpg' ? 'image/jpeg' : $mime;
                $imageDataUrl = 'data:'.$normalized.';base64,'.base64_encode($bytes);
            }
            $text = $text !== '' ? $text : 'Review this evidence image for unsafe or inappropriate content.';
        }

        if ($text === '' && $imageDataUrl === null) {
            return ['status' => 'skipped', 'verdict' => null, 'categories' => [], 'error' => null];
        }

        $result = $this->classify($text, $imageDataUrl);

        $attachment->update([
            'content_safety_verdict' => $result['verdict'],
            'content_safety_categories' => $result['categories'] !== [] ? $result['categories'] : null,
            'content_safety_error' => $result['error'],
            'content_safety_checked_at' => now(),
        ]);

        return $result;
    }

    /**
     * @return array{verdict: string|null, categories: array<string>}
     */
    private function parseVerdict(string $content): array
    {
        $verdict = null;
        if (preg_match('/Safety\s*:\s*(safe|unsafe)/i', $content, $m)) {
            $verdict = strtolower($m[1]);
        }

        $categories = [];
        if (preg_match('/(?:Safety\s+)?Categories?\s*:\s*(.+)/i', $content, $m)) {
            $raw = trim($m[1], " \t\r\n.\"'");
            $categories = array_values(array_filter(array_map('trim', explode(',', $raw))));
        }

        return ['verdict' => $verdict, 'categories' => $categories];
    }

    private function errorDetail($response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $error = $json['error']['message'] ?? $json['error'] ?? $json['detail'] ?? null;
            if (is_string($error)) {
                return $error;
            }

            return (string) json_encode($json);
        }

        $body = trim($response->body());

        return $body !== '' ? substr($body, 0, 300) : 'Unknown Content Safety error.';
    }
}
