<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Http;

/**
 * NVIDIA Llama 3.1 Nemotron Safety Guard 8B v3.
 *
 * Hosted chat-completions guardrail: send user (and optionally assistant)
 * messages at temperature 0; the model replies with a JSON verdict string:
 *   {"User Safety": "safe"|"unsafe", "Response Safety": "...",
 *    "Safety Categories": "Category A, Category B"}
 *
 * All helpers fail open (status=error, caller decides) so a guard outage
 * never breaks claim handling; unsafe verdicts are recorded on the result
 * (callers may warn, block, or — as ClaimAiAssistant does — keep the
 * result with a caution note).
 */
class SafetyGuardService
{
    private const MODEL_LABEL = 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3';

    /**
     * @return array{status: string, user_safety: string|null, response_safety: string|null, categories: array<string>, error: string|null}
     */
    public function classify(string $userText, ?string $assistantText = null): array
    {
        if (trim($userText) === '' && trim((string) $assistantText) === '') {
            return $this->result('skipped');
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return $this->result('error', error: 'NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).');
        }

        $resolved = app(ChatProviderResolver::class)->resolve('safety_guard', self::MODEL_LABEL, 120, false, self::MODEL_LABEL);
        $key = $resolved['key'];
        if ($key === '') {
            return $this->result('error', error: 'Safety Guard API key not configured (NEMOTRON_SAFETY_GUARD_API_KEY / NVIDIA_API_KEY / FREELLMAPI_API_KEY).');
        }

        $baseUrl = $resolved['base_url'];
        $model = $resolved['model'];

        $messages = [['role' => 'user', 'content' => $userText]];
        if (trim((string) $assistantText) !== '') {
            $messages[] = ['role' => 'assistant', 'content' => $assistantText];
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
                    'messages' => $messages,
                    'temperature' => 0,
                    'stream' => false,
                ]);

            if ($response->failed()) {
                return $this->result('error', error: 'Safety Guard error (HTTP '.$response->status().'): '.$this->errorDetail($response));
            }

            $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
            $decoded = json_decode($content, true);

            if (! is_array($decoded) || (! isset($decoded['User Safety']) && ! isset($decoded['Response Safety']))) {
                return $this->result('error', error: 'Safety Guard returned an unexpected verdict format.');
            }

            $categories = [];
            if (! empty($decoded['Safety Categories'])) {
                $categories = array_values(array_filter(array_map('trim', explode(',', (string) $decoded['Safety Categories']))));
            }

            return $this->result(
                'completed',
                isset($decoded['User Safety']) ? strtolower((string) $decoded['User Safety']) : null,
                isset($decoded['Response Safety']) ? strtolower((string) $decoded['Response Safety']) : null,
                $categories
            );
        } catch (\Throwable $e) {
            return $this->result('error', error: 'Safety Guard error: '.$e->getMessage());
        }
    }

    public function isUnsafe(array $verdict): bool
    {
        return ($verdict['user_safety'] ?? null) === 'unsafe'
            || ($verdict['response_safety'] ?? null) === 'unsafe';
    }

    /**
     * Screen an attachment's extracted OCR/transcript text and persist the verdict.
     *
     * @return array{status: string, verdict: string|null, categories: array<string>, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $attachment->refresh();

        $texts = [];
        if (trim((string) $attachment->ocr_text) !== '') {
            $texts['ocr'] = (string) $attachment->ocr_text;
        }
        if (trim((string) $attachment->transcript) !== '') {
            $texts['transcript'] = (string) $attachment->transcript;
        }

        if ($texts === []) {
            return ['status' => 'skipped', 'verdict' => null, 'categories' => [], 'error' => null];
        }

        $verdictValue = 'safe';
        $categories = [];
        $firstError = null;

        foreach ($texts as $text) {
            $result = $this->classify($text);
            $firstError ??= $result['error'];

            if ($this->isUnsafe($result)) {
                $verdictValue = 'unsafe';
            }
            $categories = array_values(array_unique(array_merge($categories, $result['categories'])));
        }

        if ($firstError !== null && $verdictValue === 'safe' && $categories === []) {
            $verdictValue = null;
        }

        $attachment->update([
            'safety_verdict' => $verdictValue,
            'safety_categories' => $categories !== [] ? $categories : null,
            'safety_error' => $firstError,
            'safety_checked_at' => now(),
        ]);

        return [
            'status' => $firstError === null ? 'completed' : 'error',
            'verdict' => $verdictValue,
            'categories' => $categories,
            'error' => $firstError,
        ];
    }

    /**
     * @return array{status: string, user_safety: string|null, response_safety: string|null, categories: array<string>, error: string|null}
     */
    private function result(string $status, ?string $userSafety = null, ?string $responseSafety = null, array $categories = [], ?string $error = null): array
    {
        return [
            'status' => $status,
            'user_safety' => $userSafety,
            'response_safety' => $responseSafety,
            'categories' => $categories,
            'error' => $error,
        ];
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

        return $body !== '' ? substr($body, 0, 300) : 'Unknown Safety Guard error.';
    }
}
