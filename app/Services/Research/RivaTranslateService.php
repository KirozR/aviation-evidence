<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Http;

/**
 * NVIDIA Riva Translate 4B Instruct v2 (hosted chat completions).
 *
 * Request shape: system message carries the language pair ("de-en",
 * "auto-en" also works), user message carries the text, temperature 0.
 * English text is skipped by a stopword heuristic so evidence already in
 * English is never rewritten by the model.
 */
class RivaTranslateService
{
    private const MODEL_LABEL = 'nvidia/riva-translate-4b-instruct-v2';

    private const STOPWORDS = [
        'en' => ['the', 'and', 'your', 'flight', 'was', 'were', 'has', 'have', 'been', 'cancelled', 'delayed', 'with', 'from', 'this', 'that', 'you', 'we', 'our'],
        'de' => ['der', 'die', 'und', 'ist', 'ihr', 'wurde', 'mit', 'den', 'ein', 'eine', 'nicht', 'sich', 'auf', 'als', 'auch', 'an', 'von', 'zu', 'damen', 'herren', 'geehrte'],
        'fr' => ['le', 'la', 'les', 'est', 'votre', 'vol', 'avec', 'nous', 'vous', 'dans', 'sur', 'pour', 'annule', 'annulé'],
        'es' => ['el', 'la', 'los', 'es', 'su', 'vuelo', 'con', 'nosotros', 'usted', 'en', 'por', 'para', 'cancelado'],
        'it' => ['il', 'lo', 'gli', 'è', 'vostro', 'volo', 'con', 'noi', 'voi', 'nel', 'per', 'cancellato'],
        'pt' => ['o', 'a', 'os', 'é', 'seu', 'voo', 'com', 'nós', 'você', 'no', 'para', 'cancelado'],
        'nl' => ['de', 'het', 'en', 'is', 'uw', 'vlucht', 'met', 'wij', 'u', 'in', 'voor', 'geannuleerd'],
    ];

    /**
     * @return array{status: string, translated: string, source_language: string|null, target_language: string, error: string|null}
     */
    public function translate(string $text, ?string $sourceLanguage = null): array
    {
        $target = (string) config('services.riva_translate.target_language', 'en');

        if (trim($text) === '') {
            return ['status' => 'skipped', 'translated' => $text, 'source_language' => null, 'target_language' => $target, 'error' => null];
        }

        $source = $sourceLanguage !== null && trim($sourceLanguage) !== ''
            ? strtolower(trim($sourceLanguage))
            : $this->detectLanguage($text);

        if ($source === $target) {
            return ['status' => 'skipped', 'translated' => $text, 'source_language' => $source, 'target_language' => $target, 'error' => null];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return ['status' => 'error', 'translated' => $text, 'source_language' => $source, 'target_language' => $target, 'error' => 'NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).'];
        }

        $resolved = app(ChatProviderResolver::class)->resolve('riva_translate', self::MODEL_LABEL, 120, false, self::MODEL_LABEL);
        $key = $resolved['key'];
        if ($key === '') {
            return ['status' => 'error', 'translated' => $text, 'source_language' => $source, 'target_language' => $target, 'error' => 'Riva Translate API key not configured (RIVA_TRANSLATE_API_KEY / NVIDIA_API_KEY / FREELLMAPI_API_KEY).'];
        }

        $baseUrl = $resolved['base_url'];
        $model = $resolved['model'];
        $pair = $source.'-'.$target;

        $translatedChunks = [];
        foreach ($this->chunkText($text) as $chunk) {
            try {
                $response = Http::timeout($resolved['timeout'])
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$key,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])
                    ->post($baseUrl.'/chat/completions', [
                        'model' => $model,
                        'messages' => [
                            ['role' => 'system', 'content' => $pair],
                            ['role' => 'user', 'content' => $chunk],
                        ],
                        'temperature' => 0,
                        'max_tokens' => 4096,
                        'stream' => false,
                    ]);

                if ($response->failed()) {
                    return ['status' => 'error', 'translated' => $text, 'source_language' => $source, 'target_language' => $target, 'error' => 'Riva Translate error (HTTP '.$response->status().'): '.$this->errorDetail($response)];
                }

                $translatedChunks[] = trim((string) ($response->json('choices.0.message.content') ?? ''));
            } catch (\Throwable $e) {
                return ['status' => 'error', 'translated' => $text, 'source_language' => $source, 'target_language' => $target, 'error' => 'Riva Translate error: '.$e->getMessage()];
            }
        }

        return [
            'status' => 'completed',
            'translated' => implode("\n", array_filter($translatedChunks)),
            'source_language' => $source,
            'target_language' => $target,
            'error' => null,
        ];
    }

    /**
     * Translate OCR text and transcript on an attachment (non-English only).
     *
     * @return array{status: string, source_language: string|null, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $attachment->refresh();

        $ocrTranslated = null;
        $transcriptTranslated = null;
        $sourceLanguage = null;
        $firstError = null;
        $status = 'skipped';

        if (trim((string) $attachment->ocr_text) !== '') {
            $r = $this->translate((string) $attachment->ocr_text);
            $status = $r['status'];
            $sourceLanguage ??= $r['source_language'];
            $firstError ??= $r['error'];
            if ($r['status'] === 'completed') {
                $ocrTranslated = $r['translated'];
            }
        }

        if (trim((string) $attachment->transcript) !== '') {
            $r = $this->translate((string) $attachment->transcript);
            if ($status === 'skipped') {
                $status = $r['status'];
            }
            $sourceLanguage ??= $r['source_language'];
            $firstError ??= $r['error'];
            if ($r['status'] === 'completed') {
                $transcriptTranslated = $r['translated'];
            }
        }

        if ($status !== 'skipped') {
            $attachment->update([
                'ocr_text_translated' => $ocrTranslated,
                'transcript_translated' => $transcriptTranslated,
                'translation_source_language' => $sourceLanguage,
                'translation_error' => $firstError,
                'translation_processed_at' => now(),
            ]);
        }

        return ['status' => $status, 'source_language' => $sourceLanguage, 'error' => $firstError];
    }

    private function detectLanguage(string $text): string
    {
        $words = preg_split('/[^a-zà-ÿ]+/iu', mb_strtolower($text)) ?: [];
        $words = array_filter($words, fn ($w) => $w !== '');
        if ($words === []) {
            return 'en';
        }

        $scores = [];
        foreach (self::STOPWORDS as $lang => $list) {
            $scores[$lang] = count(array_intersect($words, $list));
        }

        $best = array_search(max($scores), $scores, true);

        return $best !== false ? (string) $best : 'en';
    }

    /**
     * Split long evidence text into paragraph chunks that fit one call.
     *
     * @return array<string>
     */
    private function chunkText(string $text, int $maxChars = 1500): array
    {
        $paragraphs = preg_split('/\R{2,}/', $text) ?: [$text];
        $chunks = [];
        $current = '';

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            if (mb_strlen($paragraph) > $maxChars) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach (str_split($paragraph, $maxChars) as $piece) {
                    $chunks[] = $piece;
                }
                continue;
            }

            $candidate = $current === '' ? $paragraph : $current."\n\n".$paragraph;
            if (mb_strlen($candidate) > $maxChars) {
                $chunks[] = $current;
                $current = $paragraph;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks !== [] ? $chunks : [$text];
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

        return $body !== '' ? substr($body, 0, 300) : 'Unknown Riva Translate error.';
    }
}
