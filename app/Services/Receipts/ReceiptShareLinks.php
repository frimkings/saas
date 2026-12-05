<?php

namespace App\Services\Receipts;

use App\Models\PatientDocument;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Receipt PDFs a patient opens from a WhatsApp link, without signing in.
 *
 * The PDF is saved once, when staff press the WhatsApp button (the server is awake then). The
 * link carries its own expiry and a signature, so opening it reads only the file: no session,
 * no database. A patient opening it at night briefly wakes the app but never the database.
 *
 * Files sit in a folder per expiry day on the private documents disk; receipts:prune-links
 * removes the folders whose day has passed.
 */
class ReceiptShareLinks
{
    public const DAYS = 30;

    private const FOLDER = 'receipt-links';

    /** Saves the PDF and returns the link the patient opens. */
    public function store(string $pdf): string
    {
        $key = Str::random(24);
        $expires = now()->addDays(self::DAYS)->endOfDay()->getTimestamp();
        $code = $key.'-'.base_convert((string) $expires, 10, 36);

        $this->disk()->put($this->path($key, $expires), $pdf);

        return route('receipt.link', ['code' => $code.'-'.$this->sign($code)]);
    }

    /** The stored file's path for a link code, or null when the code is forged or out of date. */
    public function pathFor(string $code): ?string
    {
        if (! preg_match('/^([A-Za-z0-9]{24})-([0-9a-z]{1,8})-([0-9a-f]{20})$/', $code, $m)) {
            return null;
        }

        if (! hash_equals($this->sign($m[1].'-'.$m[2]), $m[3])) {
            return null;
        }

        $expires = (int) base_convert($m[2], 36, 10);
        if ($expires < now()->getTimestamp()) {
            return null;
        }

        return $this->path($m[1], $expires);
    }

    public function read(string $code): ?string
    {
        $path = $this->pathFor($code);

        return $path !== null && $this->disk()->exists($path) ? $this->disk()->get($path) : null;
    }

    /** Deletes the folders of days already gone. Returns how many were removed. */
    public function prune(): int
    {
        $today = now()->utc()->toDateString();
        $removed = 0;

        foreach ($this->disk()->directories(self::FOLDER) as $directory) {
            if (basename($directory) < $today) {
                $this->disk()->deleteDirectory($directory);
                $removed++;
            }
        }

        return $removed;
    }

    public function disk(): Filesystem
    {
        return Storage::disk(PatientDocument::uploadDisk());
    }

    private function path(string $key, int $expires): string
    {
        return self::FOLDER.'/'.gmdate('Y-m-d', $expires).'/'.$key.'.pdf';
    }

    private function sign(string $value): string
    {
        return substr(hash_hmac('sha256', 'receipt-link|'.$value, (string) config('app.key')), 0, 20);
    }
}
