<?php

namespace Tests\Feature\Media;

use App\Domain\Media\Exceptions\StorageObjectMissing;
use App\Domain\Media\Exceptions\StorageUnavailable;
use App\Domain\Media\Exceptions\TransferFailed;
use App\Domain\Media\Spool;
use App\Domain\Media\Storage\GoogleDriveBroker;
use App\Domain\Media\Storage\MemoryTransferJournal;
use App\Domain\Media\StringSource;
use App\Models\MediaAsset;
use App\Models\OutboxEvent;
use App\Models\Screenshot;
use App\Support\Ctx;
use Database\Seeders\Demo;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Google Shared Drive broker against a simulated Drive (Http::fake): resumable transfer, 308
 * continuation, 429 / 5xx retry, expired sessions, reconciliation and duplicates (specification 17, 18; AC09).
 * Nothing here talks to the real Google API.
 */
class GoogleDriveBrokerTest extends TestCase
{
    use UploadsMedia;

    private const PROJECT_DRIVE = '0AProjectMediaDrive01';

    private const SENSITIVE_DRIVE = '0ASensitiveEvidence02';

    private const KIB256 = 262144;

    private static ?array $keys = null;

    private FakeDrive $drive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisks();
        Cache::flush();
        Sleep::fake();
        config([
            'portal.storage.driver' => 'drive',
            'portal.storage.drive.project_drive_id' => self::PROJECT_DRIVE,
            'portal.storage.drive.sensitive_drive_id' => self::SENSITIVE_DRIVE,
            'portal.storage.drive.hr_drive_id' => null,
            'portal.storage.drive.chunk_bytes' => self::KIB256,
            'portal.storage.drive.credentials' => json_encode([
                'type' => 'service_account', 'client_email' => 'portal-uploader@example.iam.gserviceaccount.com',
                'private_key' => self::keys()['private'], 'private_key_id' => 'kid-1',
            ]),
        ]);
        $this->drive = FakeDrive::install();
        Ctx::setOrganization(Demo::org());
    }

    /** A throwaway RSA key pair generated for the test run (nothing secret is stored in the repository). */
    private static function keys(): array
    {
        if (self::$keys === null) {
            $cnf = tempnam(sys_get_temp_dir(), 'lpssl');
            file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $cnf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
            $key = openssl_pkey_new($options);
            openssl_pkey_export($key, $private, null, $options);
            self::$keys = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
            @unlink($cnf);
        }

        return self::$keys;
    }

    private function broker(): GoogleDriveBroker
    {
        return app(GoogleDriveBroker::class);
    }

    private function asset(string $bytes, array $overrides = []): MediaAsset
    {
        return MediaAsset::query()->create($overrides + [
            'organization_id' => Demo::org(), 'category' => 'PROJECT_REFERENCE', 'name' => 'Ali Hassan contract scan.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'state' => 'TRANSFERRING', 'scan_result' => 'CLEAN',
            'uploader_id' => $this->emp('hamza'), 'owner_type' => 'task', 'owner_id' => $this->id('tsk-guidelines'),
        ]);
    }

    private function onlyFile(): array
    {
        $this->assertCount(1, $this->drive->files);

        return array_values($this->drive->files)[0];
    }

    public function test_resumable_transfer_into_a_server_resolved_folder(): void
    {
        $bytes = random_bytes(700_000);
        $media = $this->asset($bytes);
        $stored = $this->broker()->put($media, new StringSource($bytes), $journal = new MemoryTransferJournal);

        // Service-account JWT bearer grant with the configured scope.
        $claims = JWT::decode($this->drive->lastAssertion, new Key(self::keys()['public'], 'RS256'));
        $this->assertSame('portal-uploader@example.iam.gserviceaccount.com', $claims->iss);
        $this->assertSame('https://www.googleapis.com/auth/drive.file', $claims->scope);
        $this->assertSame('https://oauth2.googleapis.com/token', $claims->aud);

        // files.create, resumable, all drives, known parent, appProperties.
        $start = $this->drive->requests('POST', '/upload/drive/v3/files')[0];
        $this->assertStringContainsString('uploadType=resumable', $start['url']);
        $this->assertStringContainsString('supportsAllDrives=true', $start['url']);
        $this->assertSame('Bearer token-1', $start['headers']['Authorization'][0]);
        $this->assertSame('700000', $start['headers']['X-Upload-Content-Length'][0]);
        $meta = json_decode($start['body'], true);
        $this->assertSame($media->id, $meta['appProperties']['logicalAssetId']);
        $this->assertTrue(Str::isUuid($meta['appProperties']['attemptId']));
        $this->assertSame($media->id.'.pdf', $meta['name']); // no personal data in the Drive file name
        $task = \App\Models\Task::query()->find($this->id('tsk-guidelines'));
        $this->assertSame("projects/{$task->project_id}/tasks/{$task->id}/references", $this->drive->pathOf($meta['parents'][0]));

        // Chunks: multiples of 256 KiB except the last, 308 continuation in between.
        $ranges = array_map(fn ($r) => $r['headers']['Content-Range'][0], $this->drive->dataChunks());
        $this->assertSame(['bytes 0-262143/700000', 'bytes 262144-524287/700000', 'bytes 524288-699999/700000'], $ranges);

        $file = $this->onlyFile();
        $this->assertTrue($file['bytes'] === $bytes);
        $this->assertSame(self::PROJECT_DRIVE, $stored->driveId);
        $this->assertSame($file['id'], $stored->fileId);
        $this->assertSame(700_000, $stored->size);
        $this->assertSame($meta['parents'][0], $stored->parentId);
        $this->assertNull($journal->load());
        // The stored file was validated through files.get.
        $this->assertNotEmpty($this->drive->requests('GET', '/drive/v3/files/'.$file['id']));

        // Folder ids are cached: a second asset in the same folder needs no folder lookups or creations.
        $before = count($this->drive->requests('GET', '/drive/v3/files?')) + count($this->drive->folders);
        $this->broker()->put($this->asset('second file'), new StringSource('second file'), new MemoryTransferJournal);
        $this->assertSame($before, count($this->drive->requests('GET', '/drive/v3/files?')) + count($this->drive->folders));
        $this->assertSame(1, $this->drive->tokens, 'the access token is cached');
    }

    public function test_submission_output_and_sensitive_hierarchies(): void
    {
        $draft = $this->draft();
        $output = $this->asset('output', ['category' => 'PROJECT_OUTPUT', 'owner_type' => 'submission', 'owner_id' => $draft->id]);
        $stored = $this->broker()->put($output, new StringSource('output'), new MemoryTransferJournal);
        $this->assertStringEndsWith("tasks/{$draft->task_id}/submissions/{$draft->sequence}", $this->drive->pathOf($stored->parentId));

        $shot = $this->asset('capture', ['category' => 'SCREENSHOT', 'name' => 'capture.png', 'mime_type' => 'image/png', 'owner_type' => null, 'owner_id' => null]);
        Screenshot::query()->create(['organization_id' => Demo::org(), 'session_id' => (string) Str::uuid(), 'employee_id' => $this->emp('ali'),
            'capture_at' => '2026-11-20T08:00:00Z', 'media_id' => $shot->id, 'monitor' => '1']);
        $stored = $this->broker()->put($shot, new StringSource('capture'), new MemoryTransferJournal);
        $this->assertSame(self::SENSITIVE_DRIVE, $stored->driveId);
        $this->assertSame('monitoring/'.$this->emp('ali').'/2026/11/20', $this->drive->pathOf($stored->parentId));
    }

    public function test_partially_acknowledged_chunks_continue_from_the_acknowledged_offset(): void
    {
        $bytes = random_bytes(600_000);
        $this->drive->ackLimit = 100_000; // the provider keeps less than it was sent
        $this->broker()->put($this->asset($bytes), new StringSource($bytes), new MemoryTransferJournal);

        $ranges = array_map(fn ($r) => $r['headers']['Content-Range'][0], $this->drive->dataChunks());
        $this->assertSame('bytes 0-262143/600000', $ranges[0]);
        $this->assertSame('bytes 100000-362143/600000', $ranges[1]);
        $this->assertTrue($this->onlyFile()['bytes'] === $bytes);
    }

    public function test_429_and_5xx_are_retried_with_backoff_and_resume_after_a_status_query(): void
    {
        $bytes = random_bytes(600_000);
        $this->drive->failChunks = [429, 503];
        $this->drive->failNext = [500]; // the very first request (folder lookup) fails once too
        $this->broker()->put($this->asset($bytes), new StringSource($bytes), new MemoryTransferJournal);

        $this->assertTrue($this->onlyFile()['bytes'] === $bytes);
        $this->assertCount(2, $this->drive->statusQueries());
        $this->assertSame('bytes */600000', $this->drive->statusQueries()[0]['headers']['Content-Range'][0]);
        Sleep::assertSleptTimes(3);
    }

    public function test_interruption_mid_chunk_resumes_from_what_the_provider_holds(): void
    {
        $bytes = random_bytes(600_000);
        $this->drive->partialThenFail = 50_000; // connection dropped: 50 kB of the first chunk arrived
        $this->broker()->put($this->asset($bytes), new StringSource($bytes), new MemoryTransferJournal);

        $ranges = array_map(fn ($r) => $r['headers']['Content-Range'][0], $this->drive->dataChunks());
        $this->assertSame('bytes 50000-312143/600000', $ranges[1]);
        $this->assertTrue($this->onlyFile()['bytes'] === $bytes);
    }

    public function test_outage_keeps_the_session_and_a_restarted_worker_resumes_it(): void
    {
        $bytes = random_bytes(600_000);
        $media = $this->asset($bytes);
        $journal = new MemoryTransferJournal;
        $this->drive->failChunks = array_fill(0, 40, 503); // provider down beyond the retry budget
        try {
            $this->broker()->put($media, new StringSource($bytes), $journal);
            $this->fail('The transfer must not succeed during the outage.');
        } catch (StorageUnavailable $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertSame([], $this->drive->files);
        $state = $journal->load();
        $this->assertStringStartsWith('https://www.googleapis.com/upload/drive/', $state['sessionUri']);

        // "Broker restart": a new broker instance, only the journal survives. No new session is created.
        $this->drive->failChunks = [];
        $this->app->forgetInstance(GoogleDriveBroker::class);
        $stored = $this->broker()->put($media, new StringSource($bytes), $journal);
        $this->assertCount(1, $this->drive->requests('POST', '/upload/drive/v3/files'));
        $this->assertTrue($this->onlyFile()['bytes'] === $bytes);
        $this->assertSame($this->onlyFile()['id'], $stored->fileId);
    }

    public function test_expired_session_starts_a_new_attempt_for_the_same_logical_asset(): void
    {
        $bytes = random_bytes(700_000);
        $media = $this->asset($bytes);
        $this->drive->expireAfterChunks = 2; // 404 on the second chunk
        $stored = $this->broker()->put($media, new StringSource($bytes), new MemoryTransferJournal);

        $starts = array_map(fn ($r) => json_decode($r['body'], true), $this->drive->requests('POST', '/upload/drive/v3/files'));
        $this->assertCount(2, $starts);
        $this->assertNotSame($starts[0]['appProperties']['attemptId'], $starts[1]['appProperties']['attemptId']);
        $this->assertSame([$media->id, $media->id], array_column(array_column($starts, 'appProperties'), 'logicalAssetId'));
        // Reconciled by logical asset id before the replacement was created.
        $this->assertNotEmpty(array_filter($this->drive->requests('GET', '/drive/v3/files?'), fn ($r) => str_contains(urldecode($r['url']), 'logicalAssetId')));
        $this->assertTrue($this->onlyFile()['bytes'] === $bytes);
        $this->assertSame($this->onlyFile()['id'], $stored->fileId);
    }

    public function test_finished_but_uncommitted_transfer_is_not_uploaded_twice(): void
    {
        $bytes = random_bytes(300_000);
        $media = $this->asset($bytes);
        $journal = new MemoryTransferJournal;
        $this->broker()->put($media, new StringSource($bytes), $journal);
        $sessionUri = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id='.array_key_first($this->drive->sessions);
        $chunks = count($this->drive->dataChunks());

        // The worker died before committing: the journal still names the session, which the provider completed.
        $journal->save(['attemptId' => (string) Str::uuid(), 'sessionUri' => $sessionUri, 'driveId' => self::PROJECT_DRIVE]);
        $again = $this->broker()->put($media, new StringSource($bytes), $journal);
        $this->assertSame($this->onlyFile()['id'], $again->fileId);
        $this->assertCount($chunks, $this->drive->dataChunks());

        // Same situation but the session has expired meanwhile: found again by appProperties.
        $this->drive->sessions[array_key_first($this->drive->sessions)]['expired'] = true;
        $journal->save(['attemptId' => (string) Str::uuid(), 'sessionUri' => $sessionUri, 'driveId' => self::PROJECT_DRIVE]);
        $third = $this->broker()->put($media, new StringSource($bytes), $journal);
        $this->assertSame($again->fileId, $third->fileId);
        $this->assertCount(1, $this->drive->files);
        $this->assertCount(1, $this->drive->requests('POST', '/upload/drive/v3/files'));
    }

    public function test_duplicate_drive_files_select_one_verified_copy_and_clean_up_the_rest(): void
    {
        $bytes = random_bytes(5_000);
        $media = $this->asset($bytes);
        $first = $this->broker()->put($media, new StringSource($bytes), new MemoryTransferJournal);
        $parent = $first->parentId;
        $properties = ['logicalAssetId' => $media->id, 'attemptId' => (string) Str::uuid()];
        $duplicate = $this->drive->addFile(['name' => 'dup', 'parents' => [$parent], 'appProperties' => $properties], $bytes);
        $truncated = $this->drive->addFile(['name' => 'bad', 'parents' => [$parent], 'appProperties' => $properties], substr($bytes, 0, 100));
        $foreign = $this->drive->addFile(['name' => 'other', 'parents' => [$parent], 'appProperties' => ['logicalAssetId' => (string) Str::uuid()]], $bytes);

        // A retry (journal says an earlier attempt existed, its session is gone).
        $journal = new MemoryTransferJournal(['attemptId' => (string) Str::uuid(), 'sessionUri' => null, 'driveId' => self::PROJECT_DRIVE]);
        $selected = $this->broker()->put($media, new StringSource($bytes), $journal);

        $this->assertSame($first->fileId, $selected->fileId, 'the oldest verified copy is kept');
        $this->assertCount(1, $this->drive->requests('POST', '/upload/drive/v3/files'), 'no replacement file is created');
        $this->assertArrayNotHasKey($duplicate, $this->drive->files);
        $this->assertArrayNotHasKey($truncated, $this->drive->files);
        $this->assertArrayHasKey($foreign, $this->drive->files, 'files of other assets are never touched');
        $this->assertArrayHasKey($first->fileId, $this->drive->files);
        $this->assertSame(2, OutboxEvent::query()->where('type', 'media.cleanup-orphan')->where('status', 'PROCESSED')->count());

        // The cleanup handler refuses to delete the selected copy or a file of another asset.
        $media->forceFill(['state' => 'AVAILABLE', 'drive_id' => self::PROJECT_DRIVE, 'file_id' => $first->fileId])->save();
        $this->assertFalse($this->broker()->removeOrphan($media, self::PROJECT_DRIVE, $first->fileId));
        $this->assertFalse($this->broker()->removeOrphan($media, self::PROJECT_DRIVE, $foreign));
        $this->assertFalse($this->broker()->removeOrphan($media, 'SomeOtherDriveId01', $duplicate));
        $extra = $this->drive->addFile(['name' => 'dup2', 'parents' => [$parent], 'appProperties' => $properties], $bytes);
        $this->assertSame(1, $this->broker()->cleanupOrphans($media));
        $this->assertArrayNotHasKey($extra, $this->drive->files);
    }

    public function test_unverifiable_result_fails_the_attempt_and_quota_errors_keep_the_asset_pending(): void
    {
        $bytes = random_bytes(4_000);
        $media = $this->asset($bytes);
        $this->drive->corruptNext = true; // provider reports a different size / checksum
        try {
            $this->broker()->put($media, new StringSource($bytes), new MemoryTransferJournal);
            $this->fail('A corrupted stored file must not be accepted.');
        } catch (TransferFailed) {
            $this->assertSame([], $this->drive->files, 'the unverifiable copy is cleaned up');
        }

        $this->drive->failNext = [403];
        $this->drive->failBody = ['error' => ['code' => 403, 'errors' => [['reason' => 'storageQuotaExceeded']]]];
        try {
            $this->broker()->put($this->asset('abc'), new StringSource('abc'), new MemoryTransferJournal);
            $this->fail('Quota exhaustion must surface as a dependency error.');
        } catch (StorageUnavailable $e) {
            $this->assertStringContainsString('quota', $e->getMessage());
        }
    }

    public function test_download_with_range_stat_delete_and_external_deletion(): void
    {
        $bytes = random_bytes(10_000);
        $media = $this->asset($bytes);
        $stored = $this->broker()->put($media, new StringSource($bytes), new MemoryTransferJournal);
        $media->forceFill(['state' => 'AVAILABLE', 'drive_id' => $stored->driveId, 'file_id' => $stored->fileId])->save();

        $this->assertSame($bytes, implode('', iterator_to_array($this->broker()->open($media), false)));
        $this->assertSame(substr($bytes, 1000, 500), implode('', iterator_to_array($this->broker()->open($media, 1000, 500), false)));
        $download = array_values(array_filter($this->drive->requests('GET', 'alt=media'), fn ($r) => isset($r['headers']['Range'])))[0];
        $this->assertSame('bytes=1000-1499', $download['headers']['Range'][0]);
        $this->assertStringContainsString('supportsAllDrives=true', $download['url']);
        $this->assertSame(10_000, $this->broker()->stat($media)->size);

        // A Drive id that is not one of the approved Shared Drives is never used, whatever the record says.
        $requests = count($this->drive->log);
        $rogue = $this->asset('x', ['state' => 'AVAILABLE', 'drive_id' => 'AttackerSuppliedDrive', 'file_id' => $stored->fileId]);
        try {
            $this->broker()->open($rogue);
            $this->fail('An unapproved drive must be refused.');
        } catch (StorageObjectMissing) {
            $this->assertCount($requests, $this->drive->log);
        }

        // Deleted outside the portal.
        unset($this->drive->files[$stored->fileId]);
        $this->assertNull($this->broker()->stat($media));
        $this->expectException(StorageObjectMissing::class);
        $this->broker()->open($media);
    }

    public function test_delete_falls_back_to_trash_and_rejected_token_is_refreshed(): void
    {
        $bytes = 'small';
        $this->drive->rejectFirstToken = true;
        $media = $this->asset($bytes);
        $stored = $this->broker()->put($media, new StringSource($bytes), new MemoryTransferJournal);
        $this->assertSame(2, $this->drive->tokens);
        $media->forceFill(['state' => 'AVAILABLE', 'drive_id' => $stored->driveId, 'file_id' => $stored->fileId])->save();

        $this->drive->failNext = [403]; // uploader role may not delete permanently
        $this->broker()->delete($media);
        $this->assertTrue($this->drive->files[$stored->fileId]['trashed']);
        $this->assertNull($this->broker()->stat($media));
    }

    public function test_a_folder_link_inside_a_shared_drive_holds_every_pool(): void
    {
        $this->drive->folders['1PortalFolderInsideDrive'] = ['name' => 'Portal', 'parent' => '0AClientSharedDrive'];
        config([
            'portal.storage.drive.project_drive_id' => '1PortalFolderInsideDrive',
            'portal.storage.drive.sensitive_drive_id' => null,
            'portal.storage.drive.hr_drive_id' => null,
        ]);

        $project = $this->broker()->put($this->asset('reference'), new StringSource('reference'), new MemoryTransferJournal);
        $this->assertSame('1PortalFolderInsideDrive', $project->driveId);
        $this->assertStringStartsWith('Portal/projects/', $this->drive->pathOf($project->parentId));

        $export = $this->asset('export', ['category' => 'EXPORT', 'name' => 'export.csv', 'mime_type' => 'text/csv']);
        $stored = $this->broker()->put($export, new StringSource('export'), new MemoryTransferJournal);
        $this->assertSame('1PortalFolderInsideDrive', $stored->driveId);
        $this->assertStringStartsWith('Portal/exports/', $this->drive->pathOf($stored->parentId));

        // Lookups are scoped to the Shared Drive that holds the folder.
        $lookup = $this->drive->requests('GET', '/drive/v3/files?')[0]['url'];
        $this->assertStringContainsString('driveId=0AClientSharedDrive', $lookup);
        $export->forceFill(['drive_id' => $stored->driveId, 'file_id' => $stored->fileId])->save();
        $this->assertNotNull($this->broker()->stat($export));
    }

    public function test_self_test_writes_reads_and_removes_a_file(): void
    {
        $results = $this->broker()->selfTest();
        $this->assertSame(['credentials', 'project folder', 'sensitive folder', 'write', 'read', 'delete'], array_column($results, 'check'));
        $this->assertSame([true, true, true, true, true, true], array_column($results, 'ok'));
        $this->assertSame([], $this->drive->files, 'the test file is removed');

        $this->drive->folders['1MyDriveFolder'] = ['name' => 'Mine', 'parent' => 'root'];
        config(['portal.storage.drive.project_drive_id' => '1MyDriveFolder', 'portal.storage.drive.sensitive_drive_id' => null]);
        $row = collect($this->broker()->selfTest())->firstWhere('check', 'project folder');
        $this->assertFalse($row['ok']);
        $this->assertStringContainsString('My Drive', $row['detail']);

        config(['portal.storage.drive.project_drive_id' => '1UnsharedFolder']);
        $row = collect($this->broker()->selfTest())->firstWhere('check', 'project folder');
        $this->assertFalse($row['ok']);
        $this->assertStringContainsString('not found', $row['detail']);
    }

    public function test_missing_configuration_is_a_dependency_error(): void
    {
        config(['portal.storage.drive.project_drive_id' => null]);
        $this->expectException(StorageUnavailable::class);
        $this->broker()->put($this->asset('x'), new StringSource('x'), new MemoryTransferJournal);
    }

    public function test_upload_api_end_to_end_on_the_drive_driver(): void
    {
        $bytes = $this->png(300_000);
        $draft = $this->draft();
        config(['portal.uploads.chunk_bytes' => 100_000]);
        $this->as('ali');
        $id = $this->sendFile($draft, $bytes, 'export.png', 'image/png', 100_000);

        // Provider throttled beyond the retry budget: 503 to the client, bytes stay in the spool.
        $this->drive->failChunks = array_fill(0, 30, 429);
        $this->assertApiError($this->postApi("/uploads/$id/complete"), 503, 'DEPENDENCY_UNAVAILABLE');
        $this->assertSame('TRANSFERRING', $this->media($id)->state);
        $this->assertTrue(Spool::exists($id));
        $pending = $this->getApi("/uploads/$id")->assertOk();
        $this->assertStringNotContainsString('googleapis', $pending->getContent());
        $this->assertStringNotContainsString('upload_id', $pending->getContent());

        // Recovery: the same session is resumed and the file becomes available.
        $this->drive->failChunks = [];
        $this->postApi("/uploads/$id/complete")->assertOk()->assertJsonPath('state', 'AVAILABLE');
        $this->assertCount(1, $this->drive->requests('POST', '/upload/drive/v3/files'));
        $media = $this->media($id);
        $file = $this->onlyFile();
        $this->assertSame([self::PROJECT_DRIVE, $file['id'], 300_000], [$media->drive_id, $media->file_id, $media->actual_size]);
        $this->assertTrue($file['bytes'] === $bytes);
        $this->assertSame($id, $file['appProperties']['logicalAssetId']);
        $this->assertFalse(Spool::exists($id));

        // Download is streamed through the backend; the client never sees a Drive reference.
        $meta = $this->getApi("/media/$id/content")->assertOk();
        $this->assertStringNotContainsString($file['id'], $meta->getContent());
        $part = $this->getApi("/media/$id/content?ticket=".$meta->json('ticket'), ['Range' => 'bytes=1000-1999'])->assertStatus(206);
        $this->assertSame(substr($bytes, 1000, 1000), $this->body($part));
        $this->assertSame(hash('sha256', $bytes), hash('sha256', $this->body($this->getApi("/media/$id/content?download=1"))));

        // External deletion of the Drive file: reported, not served.
        unset($this->drive->files[$file['id']]);
        $this->assertApiError($this->getApi("/media/$id/content?download=1"), 404, 'NOT_FOUND');
    }
}
