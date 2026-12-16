<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Http;

/**
 * Fastino GLiNER2 PII (hosted on NVIDIA Build) — passenger PII detection
 * and redaction for extracted OCR/ASR text.
 *
 * Hosted endpoint: POST {base_url}/chat/completions with
 * model=fastino/gliner2-pii, labels=[...], threshold=0.3.
 * The assistant message content is a JSON string:
 * {"entities":[{"text","label","start","end","score"}, ...]}
 */
class GlinerPiiService
{
    private const MODEL_LABEL = 'fastino/gliner2-pii';

    /**
     * @return array{status: string, redacted: string, entities: array<array<string, mixed>>, error: string|null}
     */
    public function redactText(string $text): array
    {
        if (trim($text) === '') {
            return ['status' => 'skipped', 'redacted' => $text, 'entities' => [], 'error' => null];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return ['status' => 'error', 'redacted' => $text, 'entities' => [], 'error' => 'NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).'];
        }

        $resolved = app(ChatProviderResolver::class)->resolve('gliner_pii', self::MODEL_LABEL, 120, false, self::MODEL_LABEL);
        $key = $resolved['key'];
        if ($key === '') {
            return ['status' => 'error', 'redacted' => $text, 'entities' => [], 'error' => 'GLiNER2 PII API key not configured (GLINER_PII_API_KEY / NVIDIA_API_KEY / FREELLMAPI_API_KEY).'];
        }

        $baseUrl = $resolved['base_url'];
        $model = $resolved['model'];
        $labels = array_values(array_filter((array) config('services.gliner_pii.labels', [])));

        try {
            $response = Http::timeout($resolved['timeout'])
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'messages' => [['role' => 'user', 'content' => $text]],
                    'labels' => $labels !== [] ? $labels : ['person', 'email', 'phone_number', 'passport_number'],
                    'threshold' => (float) config('services.gliner_pii.threshold', 0.3),
                ]);

            if ($response->failed()) {
                return ['status' => 'error', 'redacted' => $text, 'entities' => [], 'error' => 'GLiNER2 PII error (HTTP '.$response->status().'): '.$this->errorDetail($response)];
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');
            $decoded = json_decode($content, true);
            $entities = is_array($decoded['entities'] ?? null) ? $decoded['entities'] : [];

            $normalized = [];
            foreach ($entities as $entity) {
                if (! is_array($entity)) {
                    continue;
                }
                $normalized[] = [
                    'text' => (string) ($entity['text'] ?? ''),
                    'label' => (string) ($entity['label'] ?? 'pii'),
                    'start' => isset($entity['start']) ? (int) $entity['start'] : null,
                    'end' => isset($entity['end']) ? (int) $entity['end'] : null,
                    'score' => isset($entity['score']) ? (float) $entity['score'] : null,
                ];
            }

            return [
                'status' => 'completed',
                'redacted' => $this->applyRedactions($text, $normalized),
                'entities' => $normalized,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'redacted' => $text, 'entities' => [], 'error' => 'GLiNER2 PII error: '.$e->getMessage()];
        }
    }

    /**
     * Redact OCR text and transcript on an attachment and persist results.
     *
     * @return array{status: string, entities: array<array<string, mixed>>, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $attachment->refresh();

        $hasText = trim((string) $attachment->ocr_text) !== ''
            || trim((string) $attachment->transcript) !== ''
            || trim((string) $attachment->ocr_text_translated) !== ''
            || trim((string) $attachment->transcript_translated) !== '';
        if (! $hasText) {
            $attachment->update([
                'pii_error' => 'No extracted text available for PII redaction yet.',
                'pii_processed_at' => now(),
            ]);

            return ['status' => 'skipped', 'entities' => [], 'error' => 'No extracted text available for PII redaction yet.'];
        }

        $allEntities = [];
        $ocrRedacted = null;
        $transcriptRedacted = null;
        $firstError = null;

        if (trim((string) $attachment->ocr_text) !== '') {
            $ocr = $this->redactText((string) $attachment->ocr_text);
            $ocrRedacted = $ocr['redacted'];
            $firstError ??= $ocr['error'];
            foreach ($ocr['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'ocr'];
            }
        }

        if (trim((string) $attachment->transcript) !== '') {
            $t = $this->redactText((string) $attachment->transcript);
            $transcriptRedacted = $t['redacted'];
            $firstError ??= $t['error'];
            foreach ($t['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'transcript'];
            }
        }

        // Translated copies are redacted in place (they are the share-safe text).
        if (trim((string) $attachment->ocr_text_translated) !== '') {
            $ot = $this->redactText((string) $attachment->ocr_text_translated);
            $attachment->ocr_text_translated = $ot['redacted'];
            $firstError ??= $ot['error'];
            foreach ($ot['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'ocr_translated'];
            }
        }

        if (trim((string) $attachment->transcript_translated) !== '') {
            $tt = $this->redactText((string) $attachment->transcript_translated);
            $attachment->transcript_translated = $tt['redacted'];
            $firstError ??= $tt['error'];
            foreach ($tt['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'transcript_translated'];
            }
        }

        $attachment->update([
            'pii_entities' => $allEntities !== [] ? $allEntities : null,
            'ocr_text_redacted' => $ocrRedacted,
            'transcript_redacted' => $transcriptRedacted,
            'ocr_text_translated' => $attachment->ocr_text_translated,
            'transcript_translated' => $attachment->transcript_translated,
            'pii_error' => $firstError,
            'pii_processed_at' => now(),
        ]);

        return [
            'status' => $firstError === null ? 'completed' : 'error',
            'entities' => $allEntities,
            'error' => $firstError,
        ];
    }

    /**
     * @param array<array{text: string, label: string, start: int|null, end: int|null, score: float|null}> $entities
     */
    private function applyRedactions(string $text, array $entities): string
    {
        $spans = [];
        foreach ($entities as $entity) {
            $label = strtoupper($entity['label'] ?: 'pii');
            $replacement = '['.$label.']';

            if ($entity['start'] !== null && $entity['end'] !== null
                && $entity['start'] >= 0 && $entity['end'] > $entity['start']
                && substr($text, $entity['start'], $entity['end'] - $entity['start']) === $entity['text']) {
                $spans[] = [$entity['start'], $entity['end'], $replacement];
                continue;
            }

            // Fallback: locate the entity text occurrence(s).
            if ($entity['text'] !== '') {
                $offset = 0;
                while (($pos = strpos($text, $entity['text'], $offset)) !== false) {
                    $spans[] = [$pos, $pos + strlen($entity['text']), $replacement];
                    $offset = $pos + strlen($entity['text']);
                }
            }
        }

        // Highest offset first so earlier spans stay valid; drop overlaps.
        usort($spans, fn ($a, $b) => $b[0] <=> $a[0]);
        $redacted = $text;
        $lastStart = PHP_INT_MAX;
        foreach ($spans as [$start, $end, $replacement]) {
            if ($end > $lastStart) {
                continue;
            }
            $redacted = substr($redacted, 0, $start).$replacement.substr($redacted, $end);
            $lastStart = $start;
        }

        return $redacted;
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

        return $body !== '' ? substr($body, 0, 300) : 'Unknown GLiNER2 PII error.';
    }
}
