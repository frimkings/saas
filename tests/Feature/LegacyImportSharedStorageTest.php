<?php

namespace Tests\Feature;

use App\Jobs\CommitLegacyClinicImport;
use App\Livewire\Platform\LegacyImportManagerComponent;
use App\Models\LegacyImportBatch;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** On Laravel Cloud the queue worker is another machine: the uploaded dump must reach it through shared storage. */
class LegacyImportSharedStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('legacy_import.database_username', 'root');
        config()->set('legacy_import.database_password', '');
        config()->set('database.connections.mysql.username', 'root');
        config()->set('database.connections.mysql.password', '');
        DB::purge('mysql');
        Storage::fake('local');
        Storage::fake('documents');
        config()->set('filesystems.disks.documents', ['driver' => 's3', 'bucket' => 'private']);
        Queue::fake();
    }

    private function upload(User $admin, string $sql)
    {
        $plan = SubscriptionPlan::create(['name' => 'Shared', 'code' => 'shared-storage', 'included_branches' => 1, 'base_price' => 0, 'annual_price' => 0, 'additional_branch_price' => 0, 'billing_interval' => 'monthly', 'is_active' => 1]);

        return Livewire::actingAs($admin)->test(LegacyImportManagerComponent::class)
            ->set('adminEmail', 'owner-shared@example.test')
            ->set('sqlFile', UploadedFile::fake()->createWithContent('clinic.sql', $sql))
            ->call('analyzeImport')->assertHasNoErrors()
            ->set('clinicName', 'Shared Clinic')->set('clinicSlug', 'shared-clinic')->set('planId', $plan->id)
            ->set('confirmation', 'IMPORT shared-clinic');
    }

    public function test_the_worker_reads_the_dump_from_shared_storage(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $page = $this->upload($admin, file_get_contents(base_path('tests/Fixtures/legacy-clinic.sql')));
        $batch = LegacyImportBatch::firstOrFail();
        $this->assertSame('documents', $batch->storageDisk());
        Storage::disk('documents')->assertExists($batch->stored_path);
        $this->assertSame([], Storage::disk('local')->allFiles('legacy-imports'));
        $this->assertSame([], Storage::disk('local')->allFiles('import-copies'), 'The local copy is removed after the dry run.');

        $page->call('commitImport')->assertHasNoErrors();
        // Another machine: nothing of the upload is on its own disk.
        Storage::fake('local');
        app()->call([new CommitLegacyClinicImport($batch->id), 'handle']);

        $batch->refresh();
        $this->assertSame('committed', $batch->status, (string) $batch->error);
        $this->assertSame(1, DB::table('patients')->where('clinic_id', $batch->clinic_id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('import-copies'));
        Storage::disk('documents')->assertExists($batch->evidence_path);
        $this->actingAs($admin)->withSession(['workspace_mode' => 'platform'])->get(route('platform.imports.evidence', $batch))->assertOk();
    }

    public function test_a_lost_dump_says_to_upload_it_again_and_discard_removes_the_shared_file(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $page = $this->upload($admin, file_get_contents(base_path('tests/Fixtures/legacy-clinic.sql')));
        $batch = LegacyImportBatch::firstOrFail();
        $path = $batch->stored_path;
        $lost = LegacyImportBatch::make(['original_filename' => 'x.sql', 'stored_path' => 'legacy-imports/gone.sql', 'checksum' => str_repeat('a', 64), 'analysis' => []]);
        try {
            app(\App\Services\LegacyClinicImportService::class)->commit($lost, []);
            $this->fail('A missing dump was accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertStringContainsString('Upload it again', $e->getMessage());
        }
        $page->call('discard', $batch->id);
        Storage::disk('documents')->assertMissing($path);
    }
}
