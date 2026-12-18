<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\NemotronOcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NemotronOcrServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ocr_v2_extracts_text_and_saves_it_to_attachment(): void
    {
        config([
            'services.nemotron_ocr_v2.key' => 'test-ocr-v2-key',
            'services.nemotron_ocr_v2.endpoint' => 'https://ai.api.nvidia.com/v1/cv/nvidia/nemotron-ocr-v2',
            'services.nemotron_ocr_v2.model' => 'nvidia/nemotron-ocr-v2',
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/test.png', 'fake-image-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-001',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'test.png',
            'file_path' => 'claims/1/test.png',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'category' => 'evidence',
        ]);

        Http::fake([
            'ai.api.nvidia.com/v1/cv/nvidia/nemotron-ocr-v2' => Http::response([
                'ocr_txts' => ['Flight BA2490 cancelled', 'London Heathrow Airport'],
                'ocr_boxes' => [[[0, 0], [100, 20]], [[0, 30], [100, 50]]],
            ], 200),
        ]);

        $result = app(NemotronOcrService::class)->processAttachment($attachment);

        $this->assertNull($result['error']);
        $this->assertStringContainsString('Flight BA2490 cancelled', $result['text']);
        $this->assertSame('nvidia/nemotron-ocr-v2', $result['model']);
        $this->assertSame('nvidia/nemotron-ocr-v2', $attachment->fresh()->ocr_model);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-ocr-v2-key')
            && $request->url() === 'https://ai.api.nvidia.com/v1/cv/nvidia/nemotron-ocr-v2');
    }

    public function test_pdf_pages_are_converted_to_images_and_ocred(): void
    {
        config([
            'services.nemotron_ocr_v2.key' => 'test-ocr-v2-key',
            'services.nemotron_ocr_v2.endpoint' => 'https://ai.api.nvidia.com/v1/cv/nvidia/nemotron-ocr-v2',
            'services.nemotron_ocr_v2.pdf_python' => 'python',
        ]);

        // Fake sidecar: writes one 1x1 PNG and reports it as page 1.
        $script = tempnam(sys_get_temp_dir(), 'pdf-fake-').'.py';
        file_put_contents($script, <<<'PY'
            import argparse, base64, json, os
            p = argparse.ArgumentParser()
            p.add_argument("pdf")
            p.add_argument("--out-dir", required=True)
            p.add_argument("--dpi", type=int, default=200)
            p.add_argument("--max-pages", type=int, default=20)
            a = p.parse_args()
            os.makedirs(a.out_dir, exist_ok=True)
            png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=")
            out = os.path.join(a.out_dir, "page-001.png")
            open(out, "wb").write(png)
            print(json.dumps({"status": "completed", "pages": [out], "page_count": 1, "error": None}))
            PY);
        config(['services.nemotron_ocr_v2.pdf_script' => $script]);

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/test.pdf', 'fake-pdf-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-002',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'test.pdf',
            'file_path' => 'claims/1/test.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 14,
            'category' => 'document',
        ]);

        Http::fake([
            'ai.api.nvidia.com/v1/cv/nvidia/nemotron-ocr-v2' => Http::response([
                'data' => [[
                    'text_detections' => [[
                        'text_prediction' => ['text' => 'Flight BA2490 cancelled', 'confidence' => 0.97],
                    ]],
                ]],
            ], 200),
        ]);

        try {
            $result = app(NemotronOcrService::class)->processAttachment($attachment);
        } finally {
            @unlink($script);
        }

        $this->assertNull($result['error']);
        $this->assertStringContainsString('--- Page 1 ---', $result['text']);
        $this->assertStringContainsString('Flight BA2490 cancelled', $result['text']);
        $this->assertStringContainsString('Flight BA2490 cancelled', $attachment->fresh()->ocr_text);
        // Original PDF is preserved untouched.
        $this->assertTrue(Storage::disk('local')->exists('claims/1/test.pdf'));
    }
}
