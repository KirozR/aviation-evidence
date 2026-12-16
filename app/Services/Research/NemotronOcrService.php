<?php

namespace App\Services\Research;

use App\Models\ClaimAttachment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class NemotronOcrService
{
    private const TIMEOUT_SECONDS = 180;

    /**
     * Extract text from an uploaded attachment. OCR v2 is preferred; OCR v1
     * is used only as a fallback when v2 is unavailable or unconfigured.
     *
     * @return array{status: string, model: string|null, text: string, payload: array<string, mixed>|null, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $absolutePath = Storage::disk('local')->path($attachment->file_path);
        if (! is_file($absolutePath)) {
            return $this->failure('Original attachment file is missing.', null);
        }

        $mime = (string) ($attachment->mime_type ?: mime_content_type($absolutePath));
        $extension = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));

        // PDFs: render pages to PNGs with the PyMuPDF sidecar, then OCR each
        // page image. The original PDF file is always preserved untouched.
        if (in_array($extension, ['pdf'], true) || $mime === 'application/pdf') {
            return $this->processPdf($attachment, $absolutePath);
        }

        $bytes = @file_get_contents($absolutePath);
        if (! is_string($bytes) || $bytes === '') {
            return $this->failure('Unable to read the attachment bytes.', null);
        }

        $dataUrl = 'data:'.$this->normalizeImageMime($mime).';base64,'.base64_encode($bytes);

        $v2 = $this->runVariant('v2', $dataUrl);
        if ($v2['status'] === 'completed') {
            $this->saveResult($attachment, $v2);

            return $v2;
        }

        // OCR v1 reached end of life on 2026-05-18, so it must not be retried.
        // Keep v2 as the supported OCR path and report the v2 failure clearly.
        $v2['error'] = trim((string) ($v2['error'] ?? 'OCR v1 is retired; OCR v2 could not complete.')
            .' OCR v1 is retired and was not called.');
        $this->saveResult($attachment, $v2);

        return $v2;
    }

    /**
     * OCR every rendered page of a PDF and combine the text with page markers.
     *
     * @return array{status: string, model: string|null, text: string, payload: array<string, mixed>|null, error: string|null}
     */
    private function processPdf(ClaimAttachment $attachment, string $absolutePath): array
    {
        [$pages, $renderError] = $this->renderPdfPages($absolutePath);

        if ($renderError !== null || $pages === []) {
            $result = $this->failure($renderError ?? 'PDF rendering produced no pages.', null);
            $this->saveResult($attachment, $result);

            return $result;
        }

        $texts = [];
        $lastResult = null;
        $pagePayloads = [];

        try {
            foreach ($pages as $i => $pagePath) {
                $bytes = @file_get_contents($pagePath);
                if (! is_string($bytes) || $bytes === '') {
                    continue;
                }

                $dataUrl = 'data:image/png;base64,'.base64_encode($bytes);
                $pageResult = $this->runVariant('v2', $dataUrl);
                $lastResult = $pageResult;
                $pagePayloads[] = $pageResult['payload'];

                if ($pageResult['text'] !== '') {
                    $texts[] = '--- Page '.($i + 1)." ---\n".$pageResult['text'];
                }
            }
        } finally {
            foreach ($pages as $pagePath) {
                @unlink($pagePath);
            }
            @rmdir(dirname($pages[0] ?? ''));
        }

        $result = [
            'status' => $texts !== [] ? 'completed' : 'error',
            'model' => $lastResult['model'] ?? null,
            'text' => implode("\n\n", $texts),
            'payload' => ['pages' => $pagePayloads],
            'error' => $texts !== [] ? null : ($lastResult['error'] ?? 'OCR completed but no text was returned from any PDF page.'),
        ];

        $this->saveResult($attachment, $result);

        return $result;
    }

    /**
     * Render PDF pages to PNGs via scripts/pdf_to_images.py (PyMuPDF).
     *
     * @return array{0: array<string>, 1: string|null} [page image paths, error]
     */
    private function renderPdfPages(string $pdfPath): array
    {
        $python = trim((string) config('services.nemotron_ocr_v2.pdf_python', config('services.nemotron_asr.python', 'python')));
        $script = (string) config('services.nemotron_ocr_v2.pdf_script', base_path('scripts/pdf_to_images.py'));
        if (! is_file($script)) {
            return [[], 'PDF-to-image sidecar script not found: '.$script];
        }

        $outDir = sys_get_temp_dir().'/aviation-pdf-ocr-'.uniqid();
        $dpi = (int) config('services.nemotron_ocr_v2.pdf_dpi', 200);
        $maxPages = (int) config('services.nemotron_ocr_v2.pdf_max_pages', 20);

        $process = new Process([$python, $script, $pdfPath, '--out-dir', $outDir, '--dpi', (string) $dpi, '--max-pages', (string) $maxPages]);
        $process->setTimeout((int) config('services.nemotron_ocr_v2.timeout', 180));

        try {
            $process->run();
        } catch (\Throwable $e) {
            return [[], 'PDF-to-image sidecar could not start: '.$e->getMessage()];
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'completed') {
            $detail = is_array($decoded) ? (string) ($decoded['error'] ?? '') : trim($process->getErrorOutput());
            Log::warning('PDF-to-image sidecar failed', ['detail' => substr($detail, 0, 300)]);

            return [[], 'PDF-to-image conversion failed.'.($detail !== '' ? ' '.$detail : '')];
        }

        $pages = array_values(array_filter((array) ($decoded['pages'] ?? []), fn ($p) => is_string($p) && is_file($p)));

        return [$pages, $pages === [] ? 'PDF-to-image conversion produced no page images.' : null];
    }

    /**
     * @return array{status: string, model: string|null, text: string, payload: array<string, mixed>|null, error: string|null}
     */
    private function runVariant(string $variant, string $dataUrl): array
    {
        $key = trim((string) config("services.nemotron_ocr_$variant.key", ''));
        $endpoint = trim((string) config("services.nemotron_ocr_$variant.endpoint", ''));
        $model = (string) config("services.nemotron_ocr_$variant.model", 'nvidia/nemotron-ocr-'.$variant);

        if ($variant === 'v2' && $endpoint === '') {
            return $this->failure('Nemotron OCR v2 endpoint not configured. Set NEMOTRON_OCR_V2_ENDPOINT in .env.', $model);
        }

        if ($key === '') {
            return $this->failure('Nemotron OCR '.$variant.' key not configured.', $model);
        }

        if ($endpoint === '') {
            return $this->failure('Nemotron OCR '.$variant.' endpoint not configured.', $model);
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, [
                    'input' => [[
                        'type' => 'image_url',
                        'url' => $dataUrl,
                    ]],
                ]);

            if ($response->failed()) {
                return $this->failure(
                    'Nemotron OCR '.$variant.' error (HTTP '.$response->status().'): '.$this->errorDetail($response),
                    $model,
                    $response->json()
                );
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                return $this->failure('Nemotron OCR '.$variant.' returned a non-JSON response.', $model);
            }

            $text = $this->extractText($payload);

            return [
                'status' => 'completed',
                'model' => $model,
                'text' => $text,
                'payload' => $payload,
                'error' => $text === '' ? 'OCR completed but no text regions were returned.' : null,
            ];
        } catch (\Throwable $e) {
            return $this->failure('Nemotron OCR '.$variant.' error: '.$e->getMessage(), $model);
        }
    }

    private function saveResult(ClaimAttachment $attachment, array $result): void
    {
        $attachment->update([
            'ocr_text' => $result['text'] !== '' ? $result['text'] : null,
            'ocr_model' => $result['model'],
            'ocr_payload' => $result['payload'],
            'ocr_error' => $result['error'],
            'ocr_processed_at' => now(),
        ]);
    }

    private function extractText(array $payload): string
    {
        $lines = [];

        $walk = function ($value) use (&$walk, &$lines): void {
            if (! is_array($value)) {
                return;
            }

            foreach ([
                'text',
                'recognized_text',
                'ocr_text',
                'ocr_txt',
                'transcription',
                'value',
            ] as $key) {
                if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
                    $lines[] = trim($value[$key]);
                }
            }

            if (isset($value['ocr_txts']) && is_array($value['ocr_txts'])) {
                foreach ($value['ocr_txts'] as $line) {
                    if (is_string($line) && trim($line) !== '') {
                        $lines[] = trim($line);
                    }
                }
            }

            foreach ($value as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $walk($payload);

        $lines = array_values(array_unique(array_filter($lines, fn ($line) => trim((string) $line) !== '')));

        return implode("\n", $lines);
    }

    private function normalizeImageMime(string $mime): string
    {
        $mime = strtolower(trim($mime));

        return match ($mime) {
            'image/jpg' => 'image/jpeg',
            'image/jpeg', 'image/png', 'image/webp' => $mime,
            default => 'image/jpeg',
        };
    }

    private function errorDetail($response): string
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

        return $body !== '' ? substr($body, 0, 300) : 'Unknown OCR error.';
    }

    /**
     * @return array{status: string, model: string|null, text: string, payload: array<string, mixed>|null, error: string}
     */
    private function failure(string $error, ?string $model, ?array $payload = null): array
    {
        return [
            'status' => 'error',
            'model' => $model,
            'text' => '',
            'payload' => $payload,
            'error' => $error,
        ];
    }
}
