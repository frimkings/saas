<?php

namespace App\Console\Commands;

use App\Models\ExternalImportBatch;
use App\Services\ExternalImport\ITestEmrAccessConverter;
use App\Services\ExternalImport\ITestEmrImport;
use App\Support\ImportFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Turns an iTestEMR offline (MS Access) table dump into the capture files Legacy Imports accepts,
 * so an offline clinic imports through the same screen as the cloud ones.
 *
 *   1. On the clinic PC: powershell resources/tools/itestemr-access-dump.ps1 -Accdb ... -Password ... -Out dump
 *   2. php artisan itestemr:from-access dump --zip
 *   3. Upload the .zip (or the files) at Legacy Imports → From other software → iTestEMR.
 *
 * --dry-run=<clinicId> checks the files against a clinic and imports into it inside a rolled-back
 * transaction (writes nothing), for verification only.
 */
class ITestEmrFromAccessCommand extends Command
{
    protected $signature = 'itestemr:from-access
        {dump : directory of <Table>.csv files dumped from the .accdb back-end}
        {--out= : where to write the capture files (default storage/app/itestemr-capture/<time>)}
        {--zip : also write a single .zip of the capture files to upload}
        {--dry-run= : a clinic id to trial the import into, rolled back (writes nothing)}';

    protected $description = 'Convert an iTestEMR offline (Access) dump into the capture files Legacy Imports can read';

    public function handle(ITestEmrAccessConverter $converter, ITestEmrImport $importer): int
    {
        $dump = (string) $this->argument('dump');
        $out = $this->option('out') ?: storage_path('app/itestemr-capture/'.now()->format('Ymd-His'));

        $this->info("Reading Access dump: $dump");
        try {
            $files = $converter->convert($dump, $out);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Wrote '.count($files).' capture files to: '.$out);
        foreach ($files as $f) $this->line(sprintf('   %-16s %8d bytes', $f, filesize($out.DIRECTORY_SEPARATOR.$f)));

        if ($this->option('zip')) {
            $zipPath = $out.'.zip';
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                $this->error("Could not create zip: $zipPath");

                return self::FAILURE;
            }
            foreach ($files as $f) $zip->addFile($out.DIRECTORY_SEPARATOR.$f, $f);
            $zip->close();
            $this->info('Zipped for upload: '.$zipPath);
        }

        if (($clinicId = $this->option('dry-run')) !== null) {
            return $this->dryRun($importer, $out, $files, (int) $clinicId);
        }

        $this->newLine();
        $this->info('Next: upload these at Legacy Imports → From other software → iTestEMR.');

        return self::SUCCESS;
    }

    /** Analyze + import into a clinic inside a rolled-back transaction, to preview what would be created. */
    private function dryRun(ITestEmrImport $importer, string $out, array $files, int $clinicId): int
    {
        $clinic = DB::table('clinics')->where('id', $clinicId)->first();
        if (! $clinic) {
            $this->error("Clinic $clinicId not found.");

            return self::FAILURE;
        }
        $branchId = (int) DB::table('branches')->where('clinic_id', $clinicId)->orderByDesc('is_default')->orderBy('id')->value('id');
        $ownerId = (int) DB::table('clinic_user')->where('clinic_id', $clinicId)->where('status', 'active')
            ->orderByRaw("clinic_role = 'Super Admin' DESC")->orderBy('user_id')->value('user_id');
        if (! $branchId || ! $ownerId) {
            $this->error('The clinic needs a branch and an active Super Admin.');

            return self::FAILURE;
        }

        $rel = 'itestemr-dryrun/'.Str::random(8);
        $local = Storage::disk('local');
        $stored = [];
        foreach ($files as $f) {
            $local->put($rel.'/'.$f, file_get_contents($out.DIRECTORY_SEPARATOR.$f));
            $stored[] = ['name' => $f, 'path' => $rel.'/'.$f, 'disk' => 'local'];
        }

        $this->warn("DRY RUN into clinic #$clinicId ({$clinic->name}) — everything is rolled back.");
        DB::beginTransaction();
        try {
            $batchId = (int) DB::table('external_import_batches')->insertGetId([
                'uuid' => (string) Str::uuid(), 'clinic_id' => $clinicId, 'branch_id' => $branchId,
                'source' => 'itestemr', 'status' => 'uploaded', 'stored_dir' => $rel,
                'files' => json_encode($stored), 'settings' => json_encode([]),
                'created_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $batch = ExternalImportBatch::find($batchId);

            $report = $importer->analyze($batch);
            ImportFiles::forgetCopies();
            $this->newLine();
            $this->line('ANALYSIS: '.json_encode([
                'patients' => $report['patients']['total'], 'visits' => $report['visits'], 'same_day_merged' => $report['same_day_visits'],
                'new_diagnoses' => $report['new_diagnoses'], 'appointments' => $report['future_appointments'],
                'payments' => $report['payments'], 'balances' => $report['balances'], 'spectacles' => $report['spectacles'],
                'products' => $report['items']['count'], 'dates' => $report['dates'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            if ($report['errors']) $this->error('ERRORS: '.json_encode($report['errors']));

            $batch->settings = ['owner_id' => $ownerId, 'include' => ['new_diagnoses' => true, 'appointments' => true, 'items' => true, 'balances' => true], 'staff' => []];
            $result = $importer->commit($batch);
            $importer->flush();
            ImportFiles::forgetCopies();

            $this->newLine();
            $this->line('CREATED:');
            foreach ($result['created'] as $k => $v) $this->line(sprintf('   %-42s %6d', $k, $v));
            if ($result['skipped']) {
                $this->line('SKIPPED:');
                foreach ($result['skipped'] as $sheet => $reasons) foreach ($reasons as $why => $n) $this->line(sprintf('   %-16s %-42s %5d', $sheet, $why, $n));
            }
        } finally {
            DB::rollBack();
            $local->deleteDirectory($rel);
            $this->newLine();
            $this->warn('[rolled back — nothing persisted]');
        }

        return self::SUCCESS;
    }
}
