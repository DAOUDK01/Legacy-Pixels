<?php

namespace Tests\Feature\Media;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Tests\TestCase;

/**
 * Hosts without PHP's fileinfo extension: local disks must still work, guessing MIME types from the
 * file extension. (fileinfo cannot be unloaded in a test, so the fallback is forced on.)
 */
class LocalDiskWithoutFileinfoTest extends TestCase
{
    public function test_local_disks_work_with_the_extension_based_detector(): void
    {
        AppServiceProvider::localDisksWithoutFileinfo(force: true);
        Storage::forgetDisk('local');

        $root = storage_path('framework/testing/no-fileinfo-'.uniqid());
        config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $root, 'throw' => true]]);
        $disk = Storage::disk('local');

        $adapter = $disk->getAdapter();
        $this->assertInstanceOf(LocalFilesystemAdapter::class, $adapter);
        $detector = (fn () => $this->mimeTypeDetector)->call($adapter);
        $this->assertInstanceOf(ExtensionMimeTypeDetector::class, $detector);

        $disk->put('reports/summary.pdf', '%PDF-1.4 test');
        $disk->put('notes/readme.txt', 'hello');
        $this->assertSame('%PDF-1.4 test', $disk->get('reports/summary.pdf'));
        $this->assertSame('application/pdf', $disk->mimeType('reports/summary.pdf'));
        $this->assertSame('text/plain', $disk->mimeType('notes/readme.txt'));
        $this->assertSame(['notes/readme.txt', 'reports/summary.pdf'], $disk->allFiles());

        $disk->deleteDirectory('');
        @rmdir($root);
    }
}
