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

        $provider = strtolower(trim((string) (config('services.gliner_pii.provider') ?: 'local')));

        if ($provider === 'disabled') {
            return $this->unavailableResult('PII redaction is disabled (GLINER_PII_PROVIDER=disabled).');
        }

        if (! in_array($provider, ['local', 'freellmapi', 'nvidia'], true)) {
            return $this->unavailableResult('PII redaction provider is not recognised; failing closed.');
        }

        if ($provider === 'local') {
            $entities = $this->regexEntities($text);

            return [
                'status' => 'completed',
                'redacted' => $this->applyRedactions($text, $entities),
                'entities' => $entities,
                'error' => null,
            ];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return $this->unavailableResult('NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false); redaction unavailable.');
        }

        $resolved = app(ChatProviderResolver::class)->resolve('gliner_pii', self::MODEL_LABEL, 120, false, self::MODEL_LABEL);
        $key = $resolved['key'];
        if ($key === '') {
            return $this->unavailableResult('GLiNER2 PII API key not configured (GLINER_PII_API_KEY / NVIDIA_API_KEY / FREELLMAPI_API_KEY); redaction unavailable.');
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
                return $this->failedResult('GLiNER2 PII error (HTTP '.$response->status().'): '.$this->errorDetail($response));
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

            $normalized = $this->mergeRegexEntities($text, $normalized);

            return [
                'status' => 'completed',
                'redacted' => $this->applyRedactions($text, $normalized),
                'entities' => $normalized,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return $this->failedResult('GLiNER2 PII error: '.$e->getMessage());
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
        $status = 'completed';

        if (trim((string) $attachment->ocr_text) !== '') {
            $ocr = $this->redactText((string) $attachment->ocr_text);
            $ocrRedacted = $ocr['redacted'];
            $firstError ??= $ocr['error'];
            if ($ocr['status'] !== 'completed') {
                $status = $ocr['status'];
            }
            foreach ($ocr['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'ocr'];
            }
        }

        if (trim((string) $attachment->transcript) !== '') {
            $t = $this->redactText((string) $attachment->transcript);
            $transcriptRedacted = $t['redacted'];
            $firstError ??= $t['error'];
            if ($t['status'] !== 'completed' && $status === 'completed') {
                $status = $t['status'];
            }
            foreach ($t['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'transcript'];
            }
        }

        // Translated copies are redacted in place (they are the share-safe text).
        if (trim((string) $attachment->ocr_text_translated) !== '') {
            $ot = $this->redactText((string) $attachment->ocr_text_translated);
            if ($ot['status'] === 'completed') {
                $attachment->ocr_text_translated = $ot['redacted'];
            }
            $firstError ??= $ot['error'];
            if ($ot['status'] !== 'completed' && $status === 'completed') {
                $status = $ot['status'];
            }
            foreach ($ot['entities'] as $entity) {
                $allEntities[] = $entity + ['source' => 'ocr_translated'];
            }
        }

        if (trim((string) $attachment->transcript_translated) !== '') {
            $tt = $this->redactText((string) $attachment->transcript_translated);
            if ($tt['status'] === 'completed') {
                $attachment->transcript_translated = $tt['redacted'];
            }
            $firstError ??= $tt['error'];
            if ($tt['status'] !== 'completed' && $status === 'completed') {
                $status = $tt['status'];
            }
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
            'status' => $firstError === null ? 'completed' : $status,
            'entities' => $allEntities,
            'error' => $firstError,
        ];
    }

    /**
     * Fail-closed result: redacted text is null, never the original input,
     * so an unavailable redactor cannot leak unredacted PII downstream.
     *
     * @return array{status: string, redacted: null, entities: array<never>, error: string}
     */
    private function unavailableResult(string $error): array
    {
        return ['status' => 'unavailable', 'redacted' => null, 'entities' => [], 'error' => $error];
    }

    /**
     * @return array{status: string, redacted: null, entities: array<never>, error: string}
     */
    private function failedResult(string $error): array
    {
        return ['status' => 'redaction_failed', 'redacted' => null, 'entities' => [], 'error' => $error];
    }

    /**
     * Merge local regex entities into cloud results, skipping overlaps.
     *
     * @param  array<int, array<string, mixed>>  $cloud
     * @return array<int, array<string, mixed>>
     */
    private function mergeRegexEntities(string $text, array $cloud): array
    {
        foreach ($this->regexEntities($text) as $entity) {
            $overlaps = false;
            foreach ($cloud as $existing) {
                $start = $existing['start'] ?? null;
                $end = $existing['end'] ?? null;
                if (is_int($start) && is_int($end) && $entity['start'] < $end && $start < $entity['end']) {
                    $overlaps = true;
                    break;
                }
            }
            if (! $overlaps) {
                $cloud[] = $entity;
            }
        }

        return $cloud;
    }

    /**
     * Local structured-PII detection: no network, no model download.
     * Kinds are mapped onto the configured GLiNER label vocabulary so a
     * configured label allow-list still applies (empty allow-list = all).
     *
     * @return array<int, array{text: string, label: string, start: int, end: int, score: float}>
     */
    private function regexEntities(string $text): array
    {
        $configured = array_map('strtolower', array_values(array_filter(array_map('trim', (array) config('services.gliner_pii.labels', [])))));
        $labelFor = [
            'email' => 'email',
            'phone_number' => 'phone_number',
            'passport_number' => 'passport_number',
            'booking_ref' => 'account_id',
            'e_ticket_number' => 'sensitive_account_id',
            'payment_card' => 'sensitive_account_id',
        ];

        $found = [];
        $add = function (string $kind, int $start, int $end, string $value) use (&$found, $configured, $labelFor): void {
            if ($value === '' || $start < 0 || $end <= $start) {
                return;
            }
            $label = $labelFor[$kind] ?? $kind;
            if ($configured !== [] && ! in_array($label, $configured, true)) {
                return;
            }
            foreach ($found as $existing) {
                if ($start < $existing['end'] && $existing['start'] < $end) {
                    return;
                }
            }
            $found[] = ['text' => $value, 'label' => $label, 'start' => $start, 'end' => $end, 'score' => 1.0];
        };

        if (preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$value, $offset]) {
                $add('email', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\b(?:booking(?:\s+ref(?:erence)?)?|pnr|reservation(?:\s+code)?)\s*[:#]?\s*([A-Za-z0-9]{5,8})\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$value, $offset]) {
                $add('booking_ref', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\be-?ticket(?:\s+(?:no|number|ref(?:erence)?))?\s*[:#]?\s*(\d{3}[- ]?\d{7,10}|\d{10,16})\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$value, $offset]) {
                $add('e_ticket_number', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\bpassport(?:\s+(?:no|number))?\s*[:#]?\s*([A-Za-z]{1,2}\d{6,9}|\d{9})\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$value, $offset]) {
                $add('passport_number', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\b[A-Z]{1,2}\d{7,9}\b/', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$value, $offset]) {
                $add('passport_number', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\+?\d(?:[\s().\-]*\d){8,14}/', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$value, $offset]) {
                $count = strlen(preg_replace('/\D/', '', $value) ?? '');
                if ($count < 9 || $count > 15) {
                    continue;
                }
                $add('phone_number', $offset, $offset + strlen($value), $value);
            }
        }

        if (preg_match_all('/\b(?:\d[ -]?){12,18}\d\b/', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$value, $offset]) {
                $count = strlen(preg_replace('/\D/', '', $value) ?? '');
                if ($count < 13 || $count > 16) {
                    continue;
                }
                $add('payment_card', $offset, $offset + strlen($value), $value);
            }
        }

        usort($found, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $found;
    }

    /**
     * @param  array<array{text: string, label: string, start: int|null, end: int|null, score: float|null}>  $entities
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
