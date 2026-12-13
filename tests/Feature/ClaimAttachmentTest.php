<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClaimAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => $email,
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);
    }

    private function makeClaim(User $owner): Claim
    {
        return Claim::create([
            'internal_id' => 'CLM-ATT-1',
            'booking_ref' => 'BK-ATT',
            'assigned_to' => $owner->id,
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
    }

    public function test_owner_can_upload_pdf_and_screenshot_and_download(): void
    {
        Storage::fake('local');
        $owner = $this->makeUser('owner@example.com');
        $claim = $this->makeClaim($owner);

        $pdf = UploadedFile::fake()->create('evidence.pdf', 120, 'application/pdf');
        $png = UploadedFile::fake()->create('screenshot.png', 80, 'image/png');

        $this->actingAs($owner)
            ->post(route('claims.attachments.store', $claim), [
                'attachments' => [$pdf, $png],
                'title' => 'Flight status evidence',
                'category' => 'screenshot',
            ])
            ->assertRedirect(route('claims.show', $claim));

        $this->assertDatabaseHas('claim_attachments', ['claim_id' => $claim->id, 'file_name' => 'evidence.pdf']);
        $this->assertDatabaseHas('claim_attachments', ['claim_id' => $claim->id, 'file_name' => 'screenshot.png']);

        $attachment = $claim->attachments()->where('file_name', 'evidence.pdf')->firstOrFail();
        Storage::disk('local')->assertExists($attachment->file_path);
        $this->assertNotEmpty($attachment->sha256);

        $this->actingAs($owner)
            ->get(route('claims.attachments.download', [$claim, $attachment]))
            ->assertOk()
            ->assertDownload('evidence.pdf');
    }

    public function test_unrelated_agent_cannot_upload_to_assigned_claim(): void
    {
        Storage::fake('local');
        $owner = $this->makeUser('owner2@example.com');
        $other = $this->makeUser('other@example.com');
        $claim = $this->makeClaim($owner);

        $this->actingAs($other)
            ->post(route('claims.attachments.store', $claim), [
                'attachments' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')],
            ])
            ->assertForbidden();
    }
}
