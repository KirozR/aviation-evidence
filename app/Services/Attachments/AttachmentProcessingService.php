<?php

namespace App\Services\Attachments;

use App\Models\ClaimAttachment;
use App\Services\Research\GlinerPiiService;
use App\Services\Research\NemotronOcrService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Attachment OCR pipeline (synchronous, bounded; queued jobs are a later step).
 *
 * Local-first: Tesseract OCR runs on this machine, then local PII
 * redaction runs on the extracted text. The NVIDIA OCR path is used only
 * when OCR_PROVIDER=nvidia is explicitly configured. Passenger documents
 * are never sent to external APIs under the default local provider.
 *
 * Statuses: completed | partial | disabled | unavailable | failed.
 * The original attachment file is never modified; OCR text, redacted text,
 * and errors are stored in their dedicated columns. OCR output is
 * evidence text only — it never overwrites claim fields automatically
 * (boarding-pass application stays behind the existing explicit apply flow).
 *
 * PDF pages are rendered by scripts/pdf_to_images.py (PyMuPDF) behind that
 * existing script boundary; its licence review is deferred (see
 * docs/local-ocr.md).
 */
class AttachmentProcessingService
{
    public function __construct(
        private LocalTesseractOcrService $localOcr,
        private GlinerPiiService $pii,
        private ?NemotronOcrService $cloudOcr = null,
    ) {}

    /**
     * @return array{status: string, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $provider = strtolower(trim((string) (config('services.ocr.provider') ?: 'local')));

        if ($provider === 'disabled') {
            return $this->finish($attachment, 'disabled', '', null, 'OCR disabled (OCR_PROVIDER=disabled).');
        }

        if (! in_array($provider, ['local', 'nvidia'], true)) {
            return $this->finish($attachment, 'unavailable', '', null, 'OCR provider is not recognised; processing unavailable.');
        }

        $absolutePath = Storage::disk('local')->path($attachment->file_path);
        if (! is_file($absolutePath)) {
            return $this->finish($attachment, 'failed', '', null, 'Original attachment file is missing.');
        }

        $maxBytes = max(1, (int) config('services.ocr.max_file_mb', 10)) * 1024 * 1024;
        $actualSize = @filesize($absolutePath);
        if ($actualSize !== false && $actualSize > $maxBytes) {
            return $this->finish($attachment, 'failed', '', null, 'Attachment exceeds the OCR size guard (OCR_MAX_FILE_MB).');
        }

        if ($provider === 'nvidia') {
            $cloud = ($this->cloudOcr ?? app(NemotronOcrService::class))->processAttachment($attachment);
            $status = ($cloud['status'] ?? 'error') === 'completed' ? 'completed' : 'failed';

            return $this->finishWithRedaction($attachment, $status, (string) ($cloud['text'] ?? ''), $provider.'-ocr', $cloud['error'] ?? null);
        }

        if (! $this->localOcr->isAvailable()) {
            return $this->finish($attachment, 'unavailable', '', LocalTesseractOcrService::MODEL_LABEL, $this->localOcr->unavailableMessage());
        }

        $isPdf = $this->isPdf($attachment, $absolutePath);
        [$pages, $renderError] = $isPdf ? $this->renderPdfPages($absolutePath) : [[$absolutePath], null];
        if ($renderError !== null || $pages === []) {
            return $this->finish($attachment, 'failed', '', LocalTesseractOcrService::MODEL_LABEL, $renderError ?? 'PDF rendering produced no pages.');
        }

        $texts = [];
        $pageErrors = [];
        $sawUnavailable = false;
        try {
            foreach ($pages as $i => $pagePath) {
                $result = $this->localOcr->extractText($pagePath);
                if ($result['status'] === 'unavailable') {
                    $sawUnavailable = true;
                    $pageErrors[] = $result['error'];

                    continue;
                }
                if ($result['status'] !== 'completed') {
                    $pageErrors[] = $result['error'] ?? 'OCR failed for a page.';

                    continue;
                }
                if (trim($result['text']) !== '') {
                    $texts[] = ($isPdf ? '--- Page '.($i + 1)." ---\n" : '').$result['text'];
                }
            }
        } finally {
            if ($isPdf) {
                foreach ($pages as $pagePath) {
                    @unlink($pagePath);
                }
                @rmdir(dirname($pages[0] ?? ''));
            }
        }

        $combined = implode("\n\n", $texts);
        $error = $pageErrors === [] ? null : implode(' ', array_unique(array_filter($pageErrors)));

        if ($combined === '') {
            $status = $sawUnavailable ? 'unavailable' : 'failed';

            return $this->finish($attachment, $status, '', LocalTesseractOcrService::MODEL_LABEL, $error ?? 'OCR produced no text.');
        }

        $status = $pageErrors === [] ? 'completed' : 'partial';

        return $this->finishWithRedaction($attachment, $status, $combined, LocalTesseractOcrService::MODEL_LABEL, $error);
    }

    /**
     * Persist OCR output, then run PII redaction over it. Redaction runs
     * fail-closed (Step 1): if it cannot complete, redacted copies stay
     * empty and the pipeline reports `partial` rather than presenting raw
     * OCR text as safe.
     *
     * @return array{status: string, error: string|null}
     */
    private function finishWithRedaction(ClaimAttachment $attachment, string $status, string $text, ?string $model, ?string $error): array
    {
        if ($text === '') {
            return $this->finish($attachment, $status === 'completed' ? 'failed' : $status, '', $model, $error);
        }

        $this->saveOcr($attachment, $text, $model, $error);

        $pii = $this->pii->processAttachment($attachment);
        if (($pii['status'] ?? 'error') !== 'completed') {
            $message = trim((string) ($error ?? '')).' PII redaction unavailable; redacted copies were not produced.';

            return ['status' => 'partial', 'error' => trim($message)];
        }

        return ['status' => $status, 'error' => $error];
    }

    private function finish(ClaimAttachment $attachment, string $status, string $text, ?string $model, ?string $error): array
    {
        $this->saveOcr($attachment, $text, $model, $error);

        return ['status' => $status, 'error' => $error];
    }

    private function saveOcr(ClaimAttachment $attachment, string $text, ?string $model, ?string $error): void
    {
        $attachment->update([
            'ocr_text' => $text !== '' ? $text : null,
            'ocr_model' => $model,
            'ocr_payload' => ['provider' => (string) config('services.ocr.provider', 'local')],
            'ocr_error' => $error,
            'ocr_processed_at' => now(),
        ]);
    }

    private function isPdf(ClaimAttachment $attachment, string $absolutePath): bool
    {
        $extension = strtolower(pathinfo((string) $attachment->file_name, PATHINFO_EXTENSION));
        $mime = (string) ($attachment->mime_type ?: (mime_content_type($absolutePath) ?: ''));

        return $extension === 'pdf' || $mime === 'application/pdf';
    }

    /**
     * Render PDF pages via scripts/pdf_to_images.py, mirroring the existing
     * Nemotron OCR / boarding-pass renderers. Page-count and size guards
     * live in config (OCR_PDF_MAX_PAGES / OCR_MAX_FILE_MB).
     *
     * @return array{0: array<int, string>, 1: string|null}
     */
    private function renderPdfPages(string $pdfPath): array
    {
        $python = trim((string) config('services.ocr.pdf_python', config('services.nemotron_ocr_v2.pdf_python', 'python')));
        $script = (string) config('services.ocr.pdf_script', config('services.nemotron_ocr_v2.pdf_script', base_path('scripts/pdf_to_images.py')));
        if (! is_file($script)) {
            return [[], 'PDF-to-image sidecar script not found: '.$script];
        }

        $outDir = sys_get_temp_dir().'/aviation-ocr-'.uniqid();
        $dpi = (int) config('services.nemotron_ocr_v2.pdf_dpi', 200);
        $maxPages = max(1, (int) config('services.ocr.pdf_max_pages', 20));

        $process = new Process([$python, $script, $pdfPath, '--out-dir', $outDir, '--dpi', (string) $dpi, '--max-pages', (string) $maxPages]);
        $process->setTimeout(max(60, (int) config('services.nemotron_ocr_v2.timeout', 180)));

        try {
            $process->run();
        } catch (\Throwable) {
            return [[], 'PDF-to-image sidecar could not start or timed out.'];
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'completed') {
            Log::warning('Attachment OCR PDF render failed', ['exit' => $process->getExitCode()]);

            return [[], 'PDF-to-image conversion failed.'];
        }

        $pages = array_values(array_filter((array) ($decoded['pages'] ?? []), fn ($p) => is_string($p) && is_file($p)));

        return [$pages, $pages === [] ? 'PDF-to-image conversion produced no page images.' : null];
    }
}
