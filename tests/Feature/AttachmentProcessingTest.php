<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\User;
use App\Services\Attachments\AttachmentProcessingService;
use App\Services\Attachments\LocalTesseractOcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttachmentProcessingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Editor',
            'email' => 'ocr-editor@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    private function makeAttachment(string $bytes, string $fileName = 'evidence.png', string $mime = 'image/png'): object
    {
        Storage::fake('local');
        $path = 'claims/1/'.$fileName;
        Storage::disk('local')->put($path, $bytes);

        $claim = Claim::create([
            'internal_id' => 'CLM-OCR-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);

        return $claim->attachments()->create([
            'user_id' => $this->makeAdmin()->id,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => $mime,
            'file_size' => strlen($bytes),
            'category' => 'evidence',
        ]);
    }

    private function fakeLocalOcr(bool $available = true, string $status = 'completed', string $text = ''): LocalTesseractOcrService
    {
        return new class($available, $status, $text) extends LocalTesseractOcrService
        {
            public int $calls = 0;

            public function __construct(private bool $avail, private string $st, private string $txt) {}

            public function isAvailable(): bool
            {
                return $this->avail;
            }

            public function extractText(string $imagePath): array
            {
                $this->calls++;

                return ['status' => $this->st, 'text' => $this->txt, 'error' => null, 'model' => 'local-tesseract'];
            }
        };
    }

    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
    }

    public function test_disabled_provider_records_disabled_and_calls_nothing(): void
    {
        config(['services.ocr.provider' => 'disabled']);

        $fake = $this->fakeLocalOcr();
        app()->instance(LocalTesseractOcrService::class, $fake);

        Http::fake();
        $attachment = $this->makeAttachment($this->pngBytes());

        $result = app(AttachmentProcessingService::class)->processAttachment($attachment);

        $this->assertSame(0, $fake->calls);
        $this->assertSame('disabled', $result['status']);
        $this->assertStringContainsString('disabled', (string) $attachment->fresh()->ocr_error);

        Http::assertNothingSent();
    }

    public function test_missing_tesseract_reports_unavailable_without_external_call(): void
    {
        config([
            'services.ocr.provider' => 'local',
            'services.ocr.tesseract_binary' => '/definitely/missing/tesseract-step2-test',
        ]);

        Http::fake();
        $attachment = $this->makeAttachment($this->pngBytes());

        $result = app(AttachmentProcessingService::class)->processAttachment($attachment);

        $this->assertSame('unavailable', $result['status']);
        $this->assertStringContainsString('Tesseract', (string) $result['error']);

        $fresh = $attachment->fresh();
        $this->assertNull($fresh->ocr_text);
        $this->assertNotNull($fresh->ocr_processed_at);
        $this->assertStringContainsString('OCR_TESSERACT_BINARY', (string) $fresh->ocr_error);

        Http::assertNothingSent();
    }

    public function test_local_ocr_success_stores_text_and_redacted_copy(): void
    {
        config([
            'services.ocr.provider' => 'local',
            'services.gliner_pii.provider' => 'local',
            'services.gliner_pii.labels' => ['email'],
        ]);

        $fake = $this->fakeLocalOcr(true, 'completed', 'Contact john.smith@example.com about flight BA2490');
        app()->instance(LocalTesseractOcrService::class, $fake);

        Http::fake();
        $attachment = $this->makeAttachment($this->pngBytes());

        $result = app(AttachmentProcessingService::class)->processAttachment($attachment);

        $this->assertSame(1, $fake->calls);
        $this->assertSame('completed', $result['status']);

        $fresh = $attachment->fresh();
        $this->assertStringContainsString('john.smith@example.com', $fresh->ocr_text);
        $this->assertStringContainsString('[EMAIL]', $fresh->ocr_text_redacted);
        $this->assertStringNotContainsString('john.smith@example.com', $fresh->ocr_text_redacted);
        $this->assertSame('local-tesseract', $fresh->ocr_model);
        $this->assertNotNull($fresh->pii_processed_at);

        Http::assertNothingSent();
    }

    public function test_oversized_pdf_is_rejected_by_size_guard_before_processing(): void
    {
        config([
            'services.ocr.provider' => 'local',
            'services.ocr.max_file_mb' => 1,
        ]);

        $fake = $this->fakeLocalOcr();
        app()->instance(LocalTesseractOcrService::class, $fake);

        $attachment = $this->makeAttachment(str_repeat('x', 1100000), 'big.pdf', 'application/pdf');

        $result = app(AttachmentProcessingService::class)->processAttachment($attachment);

        $this->assertSame(0, $fake->calls);

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('size guard', (string) $result['error']);
    }

    public function test_process_ocr_endpoint_processes_attachment_for_authorized_user(): void
    {
        config([
            'services.ocr.provider' => 'local',
            'services.gliner_pii.provider' => 'local',
            'services.gliner_pii.labels' => ['email'],
        ]);

        $fake = $this->fakeLocalOcr(true, 'completed', 'Flight BA2490 cancelled at London Heathrow');
        app()->instance(LocalTesseractOcrService::class, $fake);

        Http::fake();

        $attachment = $this->makeAttachment($this->pngBytes());
        $claim = $attachment->claim;
        $admin = User::where('email', 'ocr-editor@example.com')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('claims.attachments.process-ocr', [$claim, $attachment]))
            ->assertRedirect(route('claims.show', $claim))
            ->assertSessionHas('success');

        $this->assertStringContainsString('BA2490', $attachment->fresh()->ocr_text);

        Http::assertNothingSent();
    }
}
