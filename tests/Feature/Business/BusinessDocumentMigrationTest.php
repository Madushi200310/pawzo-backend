<?php

namespace Tests\Feature\Business;

use App\Models\BusinessDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BusinessDocumentMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        Schema::create('business_documents', function (Blueprint $table) {
            $table->id();
            $table->string('file_path');
        });
        Storage::fake('public');
        Storage::fake('local');
    }

    private function document(string $path): void
    {
        \Illuminate\Support\Facades\DB::table('business_documents')->insert(['file_path' => $path]);
    }

    public function test_dry_run_does_not_change_files_and_reports_orphans(): void
    {
        $this->document('business_documents/1/a.pdf');
        Storage::disk('public')->put('business_documents/1/a.pdf', 'contents');
        Storage::disk('public')->put('business_documents/orphan.pdf', 'orphan');
        $this->artisan('business-documents:migrate-private')->expectsOutputToContain('Ready: 1; missing: 0; conflicts: 0; unsafe: 0; orphaned public files: 1')->assertExitCode(0);
        Storage::disk('public')->assertExists('business_documents/1/a.pdf');
        Storage::disk('local')->assertMissing('business_documents/1/a.pdf');
    }

    public function test_execute_migrates_and_is_repeatable(): void
    {
        $this->document('business_documents/1/a.pdf');
        Storage::disk('public')->put('business_documents/1/a.pdf', 'contents');
        $this->artisan('business-documents:migrate-private', ['--execute' => true])->assertExitCode(0);
        Storage::disk('public')->assertMissing('business_documents/1/a.pdf');
        $this->assertSame('contents', Storage::disk('local')->get('business_documents/1/a.pdf'));
        $this->artisan('business-documents:migrate-private', ['--execute' => true])->assertExitCode(0);
    }

    public function test_conflict_stops_all_public_deletion(): void
    {
        $this->document('business_documents/1/a.pdf');
        $this->document('business_documents/1/b.pdf');
        Storage::disk('public')->put('business_documents/1/a.pdf', 'same-length-a');
        Storage::disk('local')->put('business_documents/1/a.pdf', 'same-length-b');
        Storage::disk('public')->put('business_documents/1/b.pdf', 'contents');
        $this->artisan('business-documents:migrate-private', ['--execute' => true])->assertExitCode(1);
        Storage::disk('public')->assertExists('business_documents/1/b.pdf');
        $this->assertSame('same-length-b', Storage::disk('local')->get('business_documents/1/a.pdf'));
    }

    public function test_missing_file_returns_failure(): void
    {
        $this->document('business_documents/1/missing.pdf');
        $this->artisan('business-documents:migrate-private')->expectsOutputToContain('missing: 1')->assertExitCode(1);
    }

    public function test_unsafe_paths_return_failure(): void
    {
        $this->document('business_documents/../secret');
        $this->artisan('business-documents:migrate-private')->expectsOutputToContain('unsafe: 1')->assertExitCode(1);
    }
}
