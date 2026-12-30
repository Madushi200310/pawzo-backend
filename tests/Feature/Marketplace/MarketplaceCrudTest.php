<?php

namespace Tests\Feature\Marketplace;

use App\Models\Business;
use App\Models\BusinessType;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketplaceCrudTest extends TestCase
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

        Storage::fake('public');
        Storage::fake('local');
    }

    private function user(): User
    {
        return User::factory()->create([
            'role' => 'user',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function businessType(): BusinessType
    {
        return BusinessType::create([
            'name' => 'Test Seller',
            'slug' => 'test-seller',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    private function approvedSeller(): User
    {
        $seller = $this->user();

        foreach (['pet-product-sellers', 'pet-sellers'] as $slug) {
            $type = BusinessType::firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => ucwords(str_replace('-', ' ', $slug)),
                    'is_active' => true,
                    'sort_order' => 0,
                ]
            );

            Business::create([
                'user_id' => $seller->id,
                'business_type_id' => $type->id,
                'name' => 'Approved Test Business',
                'phone' => '0700000000',
                'email' => $seller->email,
                'status' => 'approved',
                'approved_at' => now(),
            ]);
        }

        return $seller;
    }

    public function test_business_application_owner_crud_and_document_storage(): void
    {
        $owner = $this->user();
        $type = $this->businessType();

        $this->actingAs($owner, 'sanctum');

        $created = $this->postJson('/api/businesses', [
            'business_type_id' => $type->id,
            'name' => 'Test Business Application',
            'phone' => '0700000000',
            'email' => $owner->email,
            'documents' => [
                [
                    'type' => 'Test document',
                    'file' => UploadedFile::fake()->image('document.png'),
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('business.status', 'pending');

        $id = $created->json('business.id');

        $document = $created->json('business.documents.0.file_path');
        $this->assertNotEmpty($document);
        Storage::disk('local')->assertExists($document);
        Storage::disk('public')->assertMissing($document);

        $this->getJson("/api/businesses/{$id}")
            ->assertOk()
            ->assertJsonPath('data.user_id', $owner->id);

        $this->putJson("/api/businesses/{$id}", [
            'name' => 'Updated Test Business',
        ])
            ->assertOk()
            ->assertJsonPath('business.name', 'Updated Test Business');

        $this->actingAs($this->user(), 'sanctum');

        $this->getJson("/api/businesses/{$id}")->assertNotFound();
        $this->putJson("/api/businesses/{$id}", [
            'name' => 'Unauthorized change',
        ])->assertForbidden();
        $this->deleteJson("/api/businesses/{$id}")->assertForbidden();

        $this->actingAs($owner, 'sanctum');

        $this->deleteJson("/api/businesses/{$id}")->assertOk();

        $this->assertDatabaseMissing('businesses', ['id' => $id]);
        Storage::disk('local')->assertMissing($document);
    }

    public function test_product_owner_crud_and_other_user_permissions(): void
    {
        $seller = $this->approvedSeller();

        $category = ProductCategory::create([
            'name' => 'Test Products',
            'slug' => 'test-products',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->actingAs($seller, 'sanctum');

        $created = $this->postJson('/api/products', [
            'product_category_id' => $category->id,
            'name' => 'Test Product',
            'price' => 1500,
            'quantity' => 5,
        ])
            ->assertCreated()
            ->assertJsonPath('data.is_approved', false);

        $id = $created->json('data.id');

        $this->getJson("/api/products/{$id}")->assertOk();

        $this->putJson("/api/products/{$id}", [
            'price' => 1800,
            'quantity' => 3,
        ])->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $id,
            'quantity' => 3,
        ]);

        $this->actingAs($this->user(), 'sanctum');

        $this->getJson("/api/products/{$id}")->assertNotFound();
        $this->putJson("/api/products/{$id}", [
            'quantity' => 99,
        ])->assertForbidden();
        $this->deleteJson("/api/products/{$id}")->assertForbidden();

        $this->actingAs($seller, 'sanctum');

        $this->deleteJson("/api/products/{$id}")->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $id]);
    }

    public function test_pet_sale_owner_crud_and_other_user_permissions(): void
    {
        $seller = $this->approvedSeller();

        $this->actingAs($seller, 'sanctum');

        $created = $this->postJson('/api/pet-sales', [
            'pet_type' => 'dog',
            'gender' => 'male',
            'price' => 2000,
            'contact_phone' => '0700000000',
        ])
            ->assertCreated()
            ->assertJsonPath('data.is_approved', false);

        $id = $created->json('data.id');

        $this->getJson("/api/pet-sales/{$id}")->assertOk();

        $this->putJson("/api/pet-sales/{$id}", [
            'description' => 'Updated listing description.',
            'price' => 2500,
        ])
            ->assertOk()
            ->assertJsonPath(
                'data.description',
                'Updated listing description.',
            );

        $this->actingAs($this->user(), 'sanctum');

        $this->getJson("/api/pet-sales/{$id}")->assertNotFound();
        $this->putJson("/api/pet-sales/{$id}", [
            'price' => 1,
        ])->assertForbidden();
        $this->deleteJson("/api/pet-sales/{$id}")->assertForbidden();

        $this->actingAs($seller, 'sanctum');

        $this->deleteJson("/api/pet-sales/{$id}")->assertOk();
        $this->assertDatabaseMissing('pet_sale_listings', ['id' => $id]);
    }

    public function test_guests_cannot_create_marketplace_records(): void
    {
        foreach (['businesses', 'products', 'pet-sales'] as $path) {
            $this->postJson("/api/{$path}", [])
                ->assertUnauthorized();
        }
    }

    public function test_invalid_create_requests_are_rejected(): void
    {
        $this->actingAs($this->approvedSeller(), 'sanctum');

        $this->postJson('/api/businesses', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'business_type_id',
                'name',
                'phone',
                'email',
                'documents',
            ]);

        $this->postJson('/api/products', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'product_category_id',
                'name',
                'price',
                'quantity',
            ]);

        $this->postJson('/api/pet-sales', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'pet_type',
                'gender',
                'price',
                'contact_phone',
            ]);
    }
public function test_other_users_cannot_view_business_documents(): void
{
    $owner = $this->user();

    $business = Business::create([
        'user_id' => $owner->id,
        'business_type_id' => $this->businessType()->id,
        'name' => 'Document Privacy Test',
        'phone' => '0700000000',
        'email' => $owner->email,
        'status' => 'approved',
    ]);

    $business->documents()->create([
        'document_type' => 'Business Registration',
        'file_path' => 'business_documents/test.pdf',
        'original_name' => 'test.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 100,
    ]);

    $this->actingAs($this->user(), 'sanctum');

    $this->getJson("/api/businesses/{$business->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.documents');
}
public function test_business_document_download_permissions(): void
{
    $owner = $this->user();

    $business = Business::create([
        'user_id' => $owner->id,
        'business_type_id' => $this->businessType()->id,
        'name' => 'Secure Document Test',
        'phone' => '0700000000',
        'email' => $owner->email,
        'status' => 'approved',
    ]);

    $path = "business_documents/{$business->id}/test.pdf";

    Storage::disk('local')->put($path, 'Test document');

    $document = $business->documents()->create([
        'document_type' => 'Business Registration',
        'file_path' => $path,
        'original_name' => 'test.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 13,
    ]);

    $url = "/api/businesses/{$business->id}/documents/{$document->id}";

    // Guest cannot download
    $this->getJson($url)->assertUnauthorized();

    // Owner can download
    $this->actingAs($owner, 'sanctum');

    $this->get($url)
        ->assertOk()
        ->assertDownload('test.pdf');

    // Other users cannot download
    $this->actingAs($this->user(), 'sanctum');

    $this->getJson($url)->assertNotFound();

    // Admin can download
    $admin = $this->user();
    $admin->update(['role' => 'admin']);

    $this->actingAs($admin, 'sanctum');

    $this->get($url)
        ->assertOk()
        ->assertDownload('test.pdf');
}
public function test_business_creation_validates_phone_number(): void
{
    $owner = $this->user();
    $type = $this->businessType();

    $this->actingAs($owner, 'sanctum');

    $invalidPhones = [
        '0770000000fff',
        'abcdefghij',
        '077123',
        '077123456789',
        '',
    ];

    foreach ($invalidPhones as $phone) {
        $this->postJson('/api/businesses', [
            'business_type_id' => $type->id,
            'name' => 'Phone Validation Test',
            'phone' => $phone,
            'email' => $owner->email,
            'documents' => [
                [
                    'type' => 'Business Registration',
                    'file' => UploadedFile::fake()->image('document.png'),
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    $this->assertDatabaseMissing('businesses', [
        'user_id' => $owner->id,
    ]);

    $this->postJson('/api/businesses', [
        'business_type_id' => $type->id,
        'name' => 'Phone Validation Test',
        'phone' => '+94771234567',
        'email' => $owner->email,
        'documents' => [
            [
                'type' => 'Business Registration',
                'file' => UploadedFile::fake()->image('document.png'),
            ],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('business.phone', '+94771234567');
}
public function test_business_update_validates_phone_number(): void
{
    $owner = $this->user();

    $business = Business::create([
        'user_id' => $owner->id,
        'business_type_id' => $this->businessType()->id,
        'name' => 'Phone Update Test',
        'phone' => '0771234567',
        'email' => $owner->email,
        'status' => 'pending',
    ]);

    $this->actingAs($owner, 'sanctum');

    foreach (['0770000000fff', 'abc', '077123', ''] as $phone) {
        $this->putJson("/api/businesses/{$business->id}", [
            'phone' => $phone,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    $this->assertDatabaseHas('businesses', [
        'id' => $business->id,
        'phone' => '0771234567',
    ]);

    foreach (['0761234567', '0112345678', '+94771234567'] as $phone) {
        $this->putJson("/api/businesses/{$business->id}", [
            'phone' => $phone,
        ])
            ->assertOk()
            ->assertJsonPath('business.phone', $phone);
    }
}
}
