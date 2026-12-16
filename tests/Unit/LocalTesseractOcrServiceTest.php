<?php

namespace Tests\Unit;

use App\Services\Attachments\LocalTesseractOcrService;
use Tests\TestCase;

class LocalTesseractOcrServiceTest extends TestCase
{
    public function test_missing_tesseract_binary_reports_unavailable_without_crash(): void
    {
        config(['services.ocr.tesseract_binary' => '/definitely/missing/tesseract-step2-test']);

        $service = app(LocalTesseractOcrService::class);

        $this->assertFalse($service->isAvailable());

        $result = $service->extractText('/definitely/missing/image.png');

        $this->assertSame('failed', $result['status']);
        $this->assertSame('', $result['text']);
    }

    public function test_missing_binary_on_existing_file_reports_unavailable_with_setup_instructions(): void
    {
        config(['services.ocr.tesseract_binary' => '/definitely/missing/tesseract-step2-test']);

        $image = tempnam(sys_get_temp_dir(), 'ocr-test-').'.png';
        file_put_contents($image, 'fake-png-bytes');

        try {
            $result = app(LocalTesseractOcrService::class)->extractText($image);

            $this->assertSame('unavailable', $result['status']);
            $this->assertSame('', $result['text']);
            $this->assertStringContainsString('Tesseract', (string) $result['error']);
            $this->assertStringContainsString('OCR_TESSERACT_BINARY', (string) $result['error']);
        } finally {
            @unlink($image);
        }
    }

    public function test_successful_process_returns_extracted_text(): void
    {
        $service = new class extends LocalTesseractOcrService
        {
            public function isAvailable(): bool
            {
                return true;
            }

            protected function runProcess(array $command): array
            {
                return [0, "FAKE OCR TEXT\nsecond line\n", ''];
            }
        };

        $image = tempnam(sys_get_temp_dir(), 'ocr-test-').'.png';
        file_put_contents($image, 'fake-png-bytes');

        try {
            $result = $service->extractText($image);

            $this->assertSame('completed', $result['status']);
            $this->assertStringContainsString('FAKE OCR TEXT', $result['text']);
            $this->assertSame('local-tesseract', $result['model']);
        } finally {
            @unlink($image);
        }
    }

    public function test_nonzero_process_exit_reports_failed_without_text(): void
    {
        $service = new class extends LocalTesseractOcrService
        {
            public function isAvailable(): bool
            {
                return true;
            }

            protected function runProcess(array $command): array
            {
                return [1, '', 'some error output'];
            }
        };

        $image = tempnam(sys_get_temp_dir(), 'ocr-test-').'.png';
        file_put_contents($image, 'fake-png-bytes');

        try {
            $result = $service->extractText($image);

            $this->assertSame('failed', $result['status']);
            $this->assertSame('', $result['text']);
        } finally {
            @unlink($image);
        }
    }
}
