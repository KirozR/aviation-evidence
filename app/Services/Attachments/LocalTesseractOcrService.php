<?php

namespace App\Services\Attachments;

use Symfony\Component\Process\Process;

/**
 * Local OCR via the Tesseract binary (no network, no API key).
 *
 * The binary path, language, and timeout come from config/services.php
 * (`ocr` section: OCR_TESSERACT_BINARY, OCR_TESSERACT_LANG,
 * OCR_TIMEOUT_SECONDS). Execution uses an argument array — never a shell
 * string — so file paths cannot inject commands. Extracted text is never
 * written to logs.
 */
class LocalTesseractOcrService
{
    public const MODEL_LABEL = 'local-tesseract';

    public function unavailableMessage(): string
    {
        return 'Local OCR unavailable: Tesseract binary not found. Install Tesseract OCR '
            .'(Windows: winget install --id UB-Mannheim.TesseractOCR; Linux: sudo apt-get install tesseract-ocr) '
            .'or set OCR_TESSERACT_BINARY to the tesseract executable path.';
    }

    public function isAvailable(): bool
    {
        $binary = $this->binary();

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary) && is_executable($binary);
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir === '') {
                continue;
            }
            foreach ([$binary, $binary.'.exe'] as $candidate) {
                $path = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$candidate;
                if (is_file($path)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{status: string, text: string, error: string|null, model: string}
     */
    public function extractText(string $imagePath): array
    {
        if (! is_file($imagePath)) {
            return ['status' => 'failed', 'text' => '', 'error' => 'Image file not found for OCR.', 'model' => self::MODEL_LABEL];
        }

        if (! $this->isAvailable()) {
            return ['status' => 'unavailable', 'text' => '', 'error' => $this->unavailableMessage(), 'model' => self::MODEL_LABEL];
        }

        $language = $this->language();
        $command = [$this->binary(), $imagePath, 'stdout', '-l', $language, '--psm', '6'];

        [$exitCode, $output, $errorOutput] = $this->runProcess($command);

        if ($exitCode !== 0) {
            return [
                'status' => 'failed',
                'text' => '',
                'error' => 'Tesseract OCR failed'.($exitCode > 0 ? " (exit {$exitCode})" : '').'.',
                'model' => self::MODEL_LABEL,
            ];
        }

        return [
            'status' => 'completed',
            'text' => trim($output),
            'error' => null,
            'model' => self::MODEL_LABEL,
        ];
    }

    protected function binary(): string
    {
        $binary = trim((string) config('services.ocr.tesseract_binary', ''));

        return $binary !== '' ? $binary : 'tesseract';
    }

    protected function language(): string
    {
        $language = trim((string) config('services.ocr.tesseract_lang', 'eng'));

        return preg_match('/^[A-Za-z0-9_+]+$/', $language) === 1 ? $language : 'eng';
    }

    /**
     * @param  array<int, string>  $command
     * @return array{0: int, 1: string, 2: string}
     */
    protected function runProcess(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(max(1, (int) config('services.ocr.timeout', 60)));

        try {
            $exitCode = $process->run();

            return [$exitCode, $process->getOutput(), $process->getErrorOutput()];
        } catch (\Throwable) {
            return [-1, '', 'process could not start or timed out'];
        }
    }
}
