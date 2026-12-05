<?php

namespace App\Console\Commands;

use App\Services\Receipts\ReceiptShareLinks;
use Illuminate\Console\Command;

/** Deletes receipt PDFs sent by WhatsApp link once their link has expired (one folder per day). */
class PruneReceiptLinksCommand extends Command
{
    protected $signature = 'receipts:prune-links';

    protected $description = 'Delete WhatsApp receipt PDFs whose link has expired';

    public function handle(ReceiptShareLinks $links): int
    {
        $this->info('Expired receipt-link days removed: '.$links->prune());

        return self::SUCCESS;
    }
}
