<?php

namespace Tests\Feature\Business;

use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BusinessResubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (
            getenv('DB_CONNECTION') !== 'sqlite'
            || getenv('DB_DATABASE') !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Use SQLite :memory: for these tests.'
            );
        }

        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    private function user(): User
    {
        return User::factory()->create([
            'role' => 'user',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function rejectedBusiness(): array
    {
        $owner = $this->user();

        $type = BusinessType::create([
            'name' => 'Pet Sellers',
            'slug' => 'pet-sellers',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $business = Business::create([
            'user_id' => $owner->id,
            'business_type_id' => $type->id,
            'name' => 'Rejected Test Business',
            'phone' => '0771234567',
            'email' => $owner->email,
            'status' => 'rejected',
            'rejection_reason' => 'Invalid registration document.',
            'submitted_at' => now()->subDays(3),
        ]);

        $path = "business_documents/{$business->id}/old.pdf";

        Storage::disk('local')->put($path, 'Old test document');

        $document = $business->documents()->create([
            'document_type' => 'Business registration',
            'file_path' => $path,
            'original_name' => 'old.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 17,
        ]);

        return [$owner, $business, $document];
    }

    private function payload(User $owner): array
    {
        return [
            'name' => 'Corrected Test Business',
            'phone' => '0771234567',
            'email' => $owner->email,
            'description' => 'Corrected business information.',
            'documents' => [
                [
                    'type' => 'Business registration',
                    'file' => UploadedFile::fake()
                        ->image('replacement.png'),
                ],
            ],
        ];
    }

    public function test_owner_can_resubmit_rejected_business(): void
    {
        [$owner, $business, $oldDocument] = $this->rejectedBusiness();

        $this->actingAs($owner, 'sanctum');

        $response = $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $this->payload($owner)
        )
            ->assertOk()
            ->assertJsonPath('business.id', $business->id)
            ->assertJsonPath('business.status', 'pending')
            ->assertJsonPath('business.rejection_reason', null)
            ->assertJsonPath('business.approved_at', null)
            ->assertJsonPath('business.approved_by', null)
            ->assertJsonCount(1, 'business.documents');

        $newPath = $response->json('business.documents.0.file_path');

        $this->assertNotEmpty($newPath);

        Storage::disk('local')->assertExists($newPath);
        Storage::disk('public')->assertMissing($newPath);
        Storage::disk('local')->assertMissing($oldDocument->file_path);

        $this->assertDatabaseMissing('business_documents', [
            'id' => $oldDocument->id,
        ]);

        $this->assertDatabaseCount('businesses', 1);

        $this->assertTrue(
            $business->fresh()->submitted_at->gt(
                $business->submitted_at
            )
        );

        // Repeated submission must be blocked.
        $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $this->payload($owner)
        )->assertStatus(409);

        $this->assertDatabaseCount('business_documents', 1);
    }

    public function test_guest_and_other_user_cannot_resubmit(): void
    {
        [$owner, $business, $oldDocument] = $this->rejectedBusiness();

        $url = "/api/businesses/{$business->id}/resubmit";

        $this->postJson($url, $this->payload($owner))
            ->assertUnauthorized();

        $this->actingAs($this->user(), 'sanctum');

        $this->postJson($url, $this->payload($owner))
            ->assertForbidden();

        $this->assertSame('rejected', $business->fresh()->status);

        Storage::disk('local')->assertExists(
            $oldDocument->file_path
        );
    }

    public function test_pending_and_approved_businesses_cannot_resubmit(): void
    {
        [$owner, $business, $oldDocument] = $this->rejectedBusiness();

        $this->actingAs($owner, 'sanctum');

        foreach (['pending', 'approved'] as $status) {
            $business->update(['status' => $status]);

            $this->postJson(
                "/api/businesses/{$business->id}/resubmit",
                $this->payload($owner)
            )->assertStatus(409);

            $this->assertSame(
                $status,
                $business->fresh()->status
            );

            Storage::disk('local')->assertExists(
                $oldDocument->file_path
            );
        }
    }

    public function test_resubmission_requires_valid_documents(): void
    {
        [$owner, $business, $oldDocument] = $this->rejectedBusiness();

        $this->actingAs($owner, 'sanctum');

        $payload = $this->payload($owner);
        unset($payload['documents']);

        $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $payload
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['documents']);

        $payload = $this->payload($owner);

        $payload['documents'][0]['file'] =
            UploadedFile::fake()->create(
                'invalid.exe',
                10,
                'application/octet-stream'
            );

        $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $payload
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['documents.0.file']);

        $this->assertSame('rejected', $business->fresh()->status);

        Storage::disk('local')->assertExists(
            $oldDocument->file_path
        );
    }

    public function test_duplicate_pending_or_approved_application_blocks_resubmission(): void
    {
        [$owner, $business] = $this->rejectedBusiness();

        $duplicate = Business::create([
            'user_id' => $owner->id,
            'business_type_id' => $business->business_type_id,
            'name' => 'Existing Application',
            'phone' => '0771234567',
            'email' => $owner->email,
            'status' => 'pending',
        ]);

        $this->actingAs($owner, 'sanctum');

        foreach (['pending', 'approved'] as $status) {
            $duplicate->update(['status' => $status]);

            $this->postJson(
                "/api/businesses/{$business->id}/resubmit",
                $this->payload($owner)
            )->assertUnprocessable();

            $this->assertSame(
                'rejected',
                $business->fresh()->status
            );
        }
    }

    public function test_inactive_business_type_blocks_resubmission(): void
    {
        [$owner, $business] = $this->rejectedBusiness();

        $business->businessType()->update([
            'is_active' => false,
        ]);

        $this->actingAs($owner, 'sanctum');

        $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $this->payload($owner)
        )->assertUnprocessable();

        $this->assertSame('rejected', $business->fresh()->status);
    }

    public function test_failed_resubmission_preserves_existing_documents(): void
    {
        [$owner, $business, $oldDocument] = $this->rejectedBusiness();

        BusinessDocument::creating(
            static function (BusinessDocument $document) {
                if ($document->original_name === 'replacement.png') {
                    throw new \RuntimeException(
                        'Simulated document persistence failure.'
                    );
                }
            }
        );

        $this->actingAs($owner, 'sanctum');

        $this->postJson(
            "/api/businesses/{$business->id}/resubmit",
            $this->payload($owner)
        )->assertStatus(500);

        $this->assertSame('rejected', $business->fresh()->status);

        $this->assertDatabaseHas('business_documents', [
            'id' => $oldDocument->id,
            'file_path' => $oldDocument->file_path,
        ]);

        Storage::disk('local')->assertExists(
            $oldDocument->file_path
        );

        $this->assertSame(
            [$oldDocument->file_path],
            Storage::disk('local')->allFiles(
                "business_documents/{$business->id}"
            )
        );
    }
}
