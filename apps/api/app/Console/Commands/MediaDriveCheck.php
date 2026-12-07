<?php

namespace App\Console\Commands;

use App\Domain\Media\Storage\GoogleDriveBroker;
use Illuminate\Console\Command;

/**
 * Operator check of the Google Drive storage configuration: the service account signs in, every
 * configured folder is reachable inside a Shared Drive, and a small test file can be written, read
 * back and removed. Nothing secret is printed.
 */
class MediaDriveCheck extends Command
{
    protected $signature = 'media:drive-check';

    protected $description = 'Check the Google Drive storage credentials and folders with a test upload';

    public function handle(GoogleDriveBroker $broker): int
    {
        $this->line('Storage driver: '.config('portal.storage.driver', 'local'));
        $ok = true;
        foreach ($broker->selfTest() as $row) {
            $this->line(($row['ok'] ? '[ok]   ' : '[FAIL] ').str_pad($row['check'], 16).$row['detail']);
            $ok = $ok && $row['ok'];
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
