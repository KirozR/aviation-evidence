<?php

namespace App\Services\Attachments;

use App\Models\ClaimAttachment;
use App\Services\Research\ChatProviderResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Read a boarding pass (paper photo, mobile screenshot or PDF) and extract
 * passenger / booking / flight fields.
 *
 * Two complementary sources are merged:
 *  1. The 2D barcode (IATA BCBP standard) decoded locally by
 *     scripts/decode_barcodes.py (zxing-cpp) and parsed by BcbpParser —
 *     deterministic for name, booking ref, route, flight and date.
 *  2. A multimodal vision model for printed fields the barcode does not
 *     reliably carry (e-ticket number, times) and for passes whose barcode
 *     is unreadable (blurred photo, faded/expired mobile pass).
 *
 * Barcode values win on conflicts; every field records its source so a
 * human can review before applying anything to the claim. Fail-open:
 * failures are recorded on the attachment, never thrown.
 */
class BoardingPassExtractor
{
    private const MAX_VISION_PAGES = 3;

    public function __construct(
        private BcbpParser $bcbpParser,
        private ?LocalTesseractOcrService $localOcr = null,
        private ?OcrBoardingPassParser $ocrParser = null,
    ) {}

    /**
     * @return array{status: string, legs: array<int, array<string, mixed>>, error: string|null}
     */
    public function processAttachment(ClaimAttachment $attachment): array
    {
        $errors = [];
        $pages = [];
        $tempDirs = [];

        try {
            $absolutePath = Storage::disk('local')->path($attachment->file_path);
            if (! is_file($absolutePath)) {
                return $this->fail($attachment, 'Original attachment file is missing.');
            }

            [$pages, $renderError] = $this->resolveImages($attachment, $absolutePath);
            if ($renderError !== null) {
                $errors[] = $renderError;
            }
            if ($pages === []) {
                return $this->fail($attachment, implode('; ', $errors) ?: 'No readable page images.');
            }

            // 1) Barcode decode (local sidecar).
            [$barcodeLegs, $barcodeError] = $this->decodeBarcodes($pages, $attachment);
            if ($barcodeError !== null) {
                $errors[] = $barcodeError;
            }

            // 2) Vision extraction per page (printed fields; external and
            //    off by default — see visionLegs()).
            $visionLegs = [];
            $visionModel = null;
            $ocrLegs = [];
            $ocrStatus = 'skipped';
            foreach (array_slice($pages, 0, self::MAX_VISION_PAGES) as $pagePath) {
                [$pageLegs, $pageError, $model] = $this->visionLegs($pagePath);
                $visionModel ??= $model;
                if ($pageError !== null) {
                    $errors[] = $pageError;
                }
                $visionLegs = array_merge($visionLegs, $pageLegs);

                // 3) Local OCR fallback when vision produced nothing:
                //    clean printed fields only, marked needs-review.
                if ($pageLegs === []) {
                    $ocrResult = ($this->localOcr ?? app(LocalTesseractOcrService::class))->extractText($pagePath);
                    if ($ocrResult['status'] === 'completed' && trim($ocrResult['text']) !== '') {
                        $parsed = ($this->ocrParser ?? app(OcrBoardingPassParser::class))->parse($ocrResult['text']);
                        if ($this->legHasFields($parsed)) {
                            $ocrLegs[] = $parsed;
                            $ocrStatus = 'completed';
                        }
                    } elseif ($ocrResult['status'] === 'unavailable') {
                        $ocrStatus = 'unavailable';
                        $errors[] = $ocrResult['error'];
                    } elseif ($ocrResult['status'] === 'failed') {
                        $ocrStatus = 'failed';
                        $errors[] = 'Local OCR fallback failed for a page.';
                    }
                }
            }

            $legs = $this->mergeLegs($barcodeLegs, $visionLegs, $attachment, $ocrLegs);

            $status = $legs === [] ? 'error' : ($errors === [] ? 'completed' : 'partial');
            $error = $errors === [] ? null : implode('; ', array_unique($errors));

            if ($legs === [] && $error === null) {
                $error = 'No boarding-pass fields could be read from this file (no barcode decoded and no printed fields recognised).';
                $status = 'error';
            }

            $attachment->update([
                'boarding_extracted_data' => [
                    'legs' => $legs,
                    'barcodes_found' => count($barcodeLegs),
                    'vision_model' => $visionModel,
                    'ocr_status' => $ocrStatus,
                    'external_vision_enabled' => (bool) config('services.boarding_pass.external_vision_enabled', false),
                ],
                'boarding_status' => $status,
                'boarding_error' => $error,
                'boarding_processed_at' => now(),
            ]);

            return ['status' => $status, 'legs' => $legs, 'error' => $error];
        } catch (\Throwable $e) {
            return $this->fail($attachment, 'Boarding-pass extraction failed: '.$e->getMessage());
        } finally {
            foreach ($pages as $pagePath) {
                if (str_contains($pagePath, 'aviation-boarding-')) {
                    @unlink($pagePath);
                }
            }
            foreach ($tempDirs as $dir) {
                @rmdir($dir);
            }
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: string|null} [extracted payload, error]
     */
    private function fail(ClaimAttachment $attachment, string $message): array
    {
        $attachment->update([
            'boarding_extracted_data' => ['legs' => []],
            'boarding_status' => 'error',
            'boarding_error' => $message,
            'boarding_processed_at' => now(),
        ]);

        return ['status' => 'error', 'legs' => [], 'error' => $message];
    }

    /**
     * @return array{0: array<int, string>, 1: string|null} [image paths, error]
     */
    private function resolveImages(ClaimAttachment $attachment, string $absolutePath): array
    {
        $extension = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));
        $mime = (string) ($attachment->mime_type ?: mime_content_type($absolutePath));

        if ($extension === 'pdf' || $mime === 'application/pdf') {
            return $this->renderPdfPages($absolutePath);
        }

        return [[$absolutePath], null];
    }

    /**
     * Render PDF pages via scripts/pdf_to_images.py (PyMuPDF), mirroring
     * NemotronOcrService.
     *
     * @return array{0: array<int, string>, 1: string|null}
     */
    private function renderPdfPages(string $pdfPath): array
    {
        $python = trim((string) config('services.boarding_pass.python', config('services.nemotron_ocr_v2.pdf_python', 'python')));
        $script = (string) config('services.nemotron_ocr_v2.pdf_script', base_path('scripts/pdf_to_images.py'));
        if (! is_file($script)) {
            return [[], 'PDF-to-image sidecar script not found: '.$script];
        }

        $outDir = sys_get_temp_dir().'/aviation-boarding-'.uniqid();
        $process = new Process([$python, $script, $pdfPath, '--out-dir', $outDir, '--dpi', '200', '--max-pages', '5']);
        $process->setTimeout((int) config('services.boarding_pass.timeout', 120));

        try {
            $process->run();
        } catch (\Throwable $e) {
            return [[], 'PDF rendering could not start: '.$e->getMessage()];
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'completed') {
            $detail = is_array($decoded) ? (string) ($decoded['error'] ?? '') : trim($process->getErrorOutput());

            return [[], 'PDF rendering failed: '.($detail !== '' ? $detail : 'PyMuPDF sidecar error.')];
        }

        return [$decoded['pages'] ?? [], null];
    }

    /**
     * Decode all barcodes in the images via scripts/decode_barcodes.py and
     * parse each BCBP payload.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: string|null} [parsed legs, error]
     */
    private function decodeBarcodes(array $images, ClaimAttachment $attachment): array
    {
        $python = trim((string) config('services.boarding_pass.python', config('services.nemotron_ocr_v2.pdf_python', 'python')));
        $script = (string) (config('services.boarding_pass.barcode_script') ?: base_path('scripts/decode_barcodes.py'));
        if (! is_file($script)) {
            return [[], 'Barcode sidecar script not found: '.$script];
        }

        $process = new Process(array_merge([$python, $script], $images));
        $process->setTimeout((int) config('services.boarding_pass.timeout', 120));

        try {
            $process->run();
        } catch (\Throwable $e) {
            return [[], 'Barcode decoder could not start: '.$e->getMessage()];
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        if (! is_array($decoded) || ! isset($decoded['results'])) {
            $detail = is_array($decoded) ? (string) ($decoded['error'] ?? '') : trim($process->getErrorOutput());

            return [[], 'Barcode decode failed: '.($detail !== '' ? substr($detail, 0, 300) : 'decoder sidecar error.')];
        }

        $legs = [];
        foreach ($decoded['results'] as $result) {
            $parsed = $this->bcbpParser->parse((string) ($result['text'] ?? ''));
            if ($parsed !== null) {
                $parsed['dep_date'] = $this->resolveJulianDate($parsed['flight_date_julian'] ?? null, $attachment);
                $legs[] = $parsed;
            }
        }

        return [$legs, ! empty($decoded['error']) ? (string) $decoded['error'] : null];
    }

    /**
     * Vision-model extraction for one page image.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: string|null, 2: string|null} [legs, error, model]
     */
    private function visionLegs(string $imagePath): array
    {
        // Privacy default: boarding-pass images stay local (barcode/BCBP
        // first). External vision runs only on explicit opt-in via
        // BOARDING_PASS_EXTERNAL_VISION_ENABLED=true plus a cloud provider.
        $provider = strtolower(trim((string) config('services.boarding_pass.provider', 'local')));
        $externalEnabled = (bool) config('services.boarding_pass.external_vision_enabled', false);

        if ($provider === 'disabled') {
            return [[], 'External vision disabled (BOARDING_PASS_PROVIDER=disabled); local barcode results only.', null];
        }

        if (! in_array($provider, ['freellmapi', 'nvidia'], true) || ! $externalEnabled) {
            return [[], 'External vision disabled by default (local-only boarding-pass processing); set BOARDING_PASS_EXTERNAL_VISION_ENABLED=true and BOARDING_PASS_PROVIDER=freellmapi|nvidia to enable.', null];
        }

        $resolved = app(ChatProviderResolver::class)->resolve(
            feature: 'boarding_pass',
            defaultModel: 'nvidia/nemotron-3.5-super-vl-120b-a12b',
            defaultTimeout: 240,
            allowFallback: true,
            freellmapiModel: trim((string) config('services.freellmapi.vision_model', '')) !== ''
                ? (string) config('services.freellmapi.vision_model')
                : 'nvidia/nemotron-3.5-super-vl-120b-a12b',
        );
        $key = $resolved['key'];
        $model = $resolved['model'];
        if ($key === '') {
            return [[], 'Vision model API key not configured (set NVIDIA_API_KEY, BOARDING_PASS_API_KEY, or FREELLMAPI_API_KEY).', $model];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [[], 'Could not read page image for vision extraction.', $model];
        }

        $extension = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        $baseUrl = $resolved['base_url'];

        $prompt = 'You are extracting fields from a boarding pass image. '
            .'Return ONLY JSON: {"legs":[{"passenger_name":string|null,"flight_number":string|null,'
            .'"dep_airport":string|null,"arr_airport":string|null,"dep_date":"YYYY-MM-DD or null",'
            .'"dep_date_text":string|null,"dep_time":"HH:MM or null","seat":string|null,'
            .'"booking_ref":string|null,"e_ticket_number":string|null}]}. '
            .'Include EVERY flight leg printed in the image (a photo may show two passes). '
            .'Use null for anything not printed. dep_date must be ISO only when a year is printed; '
            .'otherwise put dep_date null and copy the printed date text (e.g. "01 Jul") into dep_date_text. '
            .'Airport fields must be 3-letter IATA codes when printed as codes.';

        try {
            $response = Http::timeout($resolved['timeout'])
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'messages' => [[
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $prompt],
                            ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)]],
                        ],
                    ]],
                    'temperature' => 0,
                    'max_tokens' => 1024,
                ]);

            if ($response->failed()) {
                return [[], 'Vision extraction error (HTTP '.$response->status().'): '.substr(trim($response->body()), 0, 200), $model];
            }

            $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
            $legs = $this->parseVisionJson($content);

            return [$legs, $legs === [] ? 'Vision model returned no recognisable boarding-pass fields.' : null, $model];
        } catch (\Throwable $e) {
            return [[], 'Vision extraction failed: '.$e->getMessage(), $model];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseVisionJson(string $content): array
    {
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($content)) ?? $content;
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start === false || $end === false || $end <= $start) {
            return [];
        }

        $data = json_decode(substr($content, $start, $end - $start + 1), true);
        if (! is_array($data) || ! is_array($data['legs'] ?? null)) {
            return [];
        }

        $legs = [];
        foreach ($data['legs'] as $leg) {
            if (! is_array($leg)) {
                continue;
            }
            $legs[] = [
                'passenger_name' => $this->cleanString($leg['passenger_name'] ?? null),
                'flight_number' => $this->cleanString($leg['flight_number'] ?? null),
                'dep_airport' => $this->cleanCode($leg['dep_airport'] ?? null),
                'arr_airport' => $this->cleanCode($leg['arr_airport'] ?? null),
                'dep_date' => $this->cleanIsoDate($leg['dep_date'] ?? null),
                'dep_date_text' => $this->cleanString($leg['dep_date_text'] ?? null),
                'dep_time' => $this->cleanTime($leg['dep_time'] ?? null),
                'seat' => $this->cleanString($leg['seat'] ?? null),
                'booking_ref' => $this->cleanString($leg['booking_ref'] ?? null),
                'e_ticket_number' => $this->cleanString($leg['e_ticket_number'] ?? null),
            ];
        }

        return $legs;
    }

    /**
     * Merge barcode and vision legs. Barcode fields win for name, booking
     * ref, route, flight, date and seat; vision fills missing fields plus
     * e-ticket number and departure time.
     *
     * @param  array<int, array<string, mixed>>  $barcodeLegs
     * @param  array<int, array<string, mixed>>  $visionLegs
     * @return array<int, array<string, mixed>>
     */
    private function mergeLegs(array $barcodeLegs, array $visionLegs, ClaimAttachment $attachment, array $ocrLegs = []): array
    {
        $contextDate = $this->contextDate($attachment);
        $merged = [];
        $usedVision = [];
        $usedOcr = [];

        $barcodeFirst = function (array $barcode, ?array $vision, array $sources, ?array $ocr = null) use ($contextDate): array {
            $leg = [
                'passenger_name' => $barcode['passenger_name'] ?? ($vision['passenger_name'] ?? ($ocr['passenger_name'] ?? null)),
                'booking_ref' => $barcode['booking_ref'] ?? ($vision['booking_ref'] ?? ($ocr['booking_ref'] ?? null)),
                'e_ticket_number' => $vision['e_ticket_number'] ?? ($ocr['e_ticket_number'] ?? null),
                'flight_number' => $barcode['flight_number'] ?? ($vision['flight_number'] ?? ($ocr['flight_number'] ?? null)),
                'dep_airport' => $barcode['dep_airport'] ?? ($vision['dep_airport'] ?? ($ocr['dep_airport'] ?? null)),
                'arr_airport' => $barcode['arr_airport'] ?? ($vision['arr_airport'] ?? ($ocr['arr_airport'] ?? null)),
                'dep_date' => $barcode['dep_date'] ?? ($vision['dep_date'] ?? null) ?? $this->resolvePartialDate($vision['dep_date_text'] ?? null, $contextDate) ?? ($ocr['dep_date'] ?? null) ?? $this->resolvePartialDate($ocr['dep_date_text'] ?? null, $contextDate),
                'dep_time' => $vision['dep_time'] ?? ($ocr['dep_time'] ?? null),
                'seat' => $barcode['seat'] ?? ($vision['seat'] ?? ($ocr['seat'] ?? null)),
            ];
            foreach ($leg as $field => $value) {
                if ($value !== null && $value !== '') {
                    $sources[$field] = ($barcode[$field] ?? null) !== null && ($barcode[$field] ?? null) === $value
                        ? 'barcode'
                        : (($vision[$field] ?? null) === $value ? 'vision' : (($ocr[$field] ?? null) === $value ? 'ocr' : $sources[$field] ?? 'barcode'));
                }
            }

            $leg['sources'] = array_filter($sources);

            if (in_array('ocr', $leg['sources'], true)) {
                $leg['needs_review'] = true;
                $leg['confidence'] = 'low';
            }

            return $leg;
        };

        $matchVision = function (?array $barcode) use ($visionLegs, &$usedVision): ?array {
            if ($barcode === null) {
                return null;
            }
            $wantFlight = isset($barcode['flight_number']) ? strtoupper(preg_replace('/\s+/', '', (string) $barcode['flight_number'])) : null;
            foreach ($visionLegs as $i => $vision) {
                if (isset($usedVision[$i])) {
                    continue;
                }
                $haveFlight = isset($vision['flight_number']) ? strtoupper(preg_replace('/\s+/', '', (string) $vision['flight_number'])) : null;
                if ($wantFlight !== null && $haveFlight === $wantFlight) {
                    $usedVision[$i] = true;

                    return $vision;
                }
            }

            return null;
        };

        $matchOcr = function (?array $primary) use ($ocrLegs, &$usedOcr): ?array {
            if ($primary === null) {
                return null;
            }
            $wantFlight = isset($primary['flight_number']) ? strtoupper(preg_replace('/\s+/', '', (string) $primary['flight_number'])) : null;
            foreach ($ocrLegs as $i => $candidate) {
                if (isset($usedOcr[$i])) {
                    continue;
                }
                $haveFlight = isset($candidate['flight_number']) ? strtoupper(preg_replace('/\s+/', '', (string) $candidate['flight_number'])) : null;
                if ($wantFlight !== null && $haveFlight === $wantFlight) {
                    $usedOcr[$i] = true;

                    return $candidate;
                }
            }

            return null;
        };

        foreach ($barcodeLegs as $index => $barcode) {
            $vision = $matchVision($barcode)
                ?? ((count($visionLegs) === count($barcodeLegs) && isset($visionLegs[$index]) && ! isset($usedVision[$index]))
                    ? tap($visionLegs[$index], function () use (&$usedVision, $index) {
                        $usedVision[$index] = true;
                    })
                    : null);
            $ocr = $matchOcr($barcode) ?? $matchOcr($vision)
                ?? ((count($ocrLegs) === count($barcodeLegs) && isset($ocrLegs[$index]) && ! isset($usedOcr[$index]))
                    ? tap($ocrLegs[$index], function () use (&$usedOcr, $index) {
                        $usedOcr[$index] = true;
                    })
                    : null);
            $merged[] = $barcodeFirst($barcode, $vision, [], $ocr);
        }

        foreach ($visionLegs as $i => $vision) {
            if (isset($usedVision[$i])) {
                continue;
            }
            $ocr = $matchOcr($vision)
                ?? ((count($ocrLegs) === count($visionLegs) && isset($ocrLegs[$i]) && ! isset($usedOcr[$i]))
                    ? tap($ocrLegs[$i], function () use (&$usedOcr, $i) {
                        $usedOcr[$i] = true;
                    })
                    : null);
            $merged[] = $barcodeFirst([], $vision, [], $ocr);
        }

        foreach ($ocrLegs as $i => $ocr) {
            if (isset($usedOcr[$i])) {
                continue;
            }
            $merged[] = $barcodeFirst([], null, [], $ocr);
        }

        return $merged;
    }

    private function legHasFields(array $leg): bool
    {
        foreach (['passenger_name', 'booking_ref', 'e_ticket_number', 'flight_number', 'dep_airport', 'arr_airport', 'dep_date', 'dep_date_text', 'dep_time', 'seat'] as $field) {
            if (! empty($leg[$field])) {
                return true;
            }
        }

        return false;
    }

    private function contextDate(ClaimAttachment $attachment): Carbon
    {
        $legDate = $attachment->claim?->legs()->orderBy('leg_order')->first()?->dep_date;

        return $legDate !== null ? Carbon::parse($legDate) : Carbon::today();
    }

    private function resolveJulianDate(?int $julian, ClaimAttachment $attachment): ?string
    {
        if ($julian === null || $julian < 1 || $julian > 366) {
            return null;
        }

        $context = $this->contextDate($attachment);
        $best = null;
        $bestDiff = null;
        foreach (range((int) $context->format('Y') - 1, (int) $context->format('Y') + 1) as $year) {
            $candidate = Carbon::create($year, 1, 1)->addDays($julian - 1);
            $diff = abs($candidate->diffInDays($context));
            if ($bestDiff === null || $diff < $bestDiff) {
                $bestDiff = $diff;
                $best = $candidate;
            }
        }

        return $best?->format('Y-m-d');
    }

    private function resolvePartialDate(?string $text, Carbon $context): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $text = trim($text);

        // Full printed dates first ("17 FEB 2026", "2026-02-17", "17/02/2026").
        foreach (['Y-m-d', 'd M Y', 'd-m-Y', 'd/m/Y'] as $format) {
            $parsed = Carbon::createFromFormat($format, $text);
            if ($parsed !== false) {
                return $parsed->format('Y-m-d');
            }
        }

        // Year-less printed dates ("01 Jul", "4 Sep"): resolve the year
        // closest to the context (claim flight date / today).
        $parsed = Carbon::createFromFormat('d M', $text);
        if ($parsed === false) {
            return null;
        }
        $day = (int) $parsed->format('d');
        $month = (int) $parsed->format('m');

        $best = null;
        $bestDiff = null;
        foreach (range((int) $context->format('Y') - 1, (int) $context->format('Y') + 1) as $year) {
            if (! checkdate($month, $day, $year)) {
                continue;
            }
            $candidate = Carbon::create($year, $month, $day);
            $diff = abs($candidate->diffInDays($context));
            if ($bestDiff === null || $diff < $bestDiff) {
                $bestDiff = $diff;
                $best = $candidate;
            }
        }

        return $best?->format('Y-m-d');
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' || strcasecmp($value, 'null') === 0 ? null : $value;
    }

    private function cleanCode(mixed $value): ?string
    {
        $value = $this->cleanString($value);
        if ($value === null) {
            return null;
        }
        $value = strtoupper(preg_replace('/[^A-Za-z]/', '', $value) ?? '');

        return strlen($value) === 3 ? $value : null;
    }

    private function cleanIsoDate(mixed $value): ?string
    {
        $value = $this->cleanString($value);
        if ($value === null) {
            return null;
        }
        $parsed = Carbon::createFromFormat('Y-m-d', $value);

        return $parsed === false ? null : $parsed->format('Y-m-d');
    }

    private function cleanTime(mixed $value): ?string
    {
        $value = $this->cleanString($value);
        if ($value === null) {
            return null;
        }

        return preg_match('/^\d{1,2}:\d{2}/', $value) === 1 ? substr($value, 0, 5) : null;
    }
}
