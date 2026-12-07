<?php

namespace App\Http\Controllers;

use App\Models\PatientDocument;
use App\Support\Access\Access;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PatientDocumentController extends Controller
{
    public function show(PatientDocument $document): StreamedResponse|Response
    {
        // The route lets in clinical records or the Scan Desk; the Scan Desk sees scan results only, not the
        // rest of the patient's file (security review 2026-12-06).
        abort_unless(Access::allows(auth()->user(), 'clinical.records') || $document->scan_order_id !== null, 403);

        // Files once kept on a hosted server's own disk were lost when it was replaced on deploy.
        if (! Storage::disk($document->storage_disk)->exists($document->file_path)) {
            return response()->view('errors.404', [
                'heading' => 'Document file missing',
                'detail' => "The file for \"{$document->title}\" is no longer stored. Please upload it again from the patient's Documents tab.",
            ], 404);
        }

        return Storage::disk($document->storage_disk)->download(
            $document->file_path,
            $document->original_name,
            ['Content-Type' => $document->mime_type, 'Content-Disposition' => 'inline; filename="'.basename($document->original_name).'"']
        );
    }
}
