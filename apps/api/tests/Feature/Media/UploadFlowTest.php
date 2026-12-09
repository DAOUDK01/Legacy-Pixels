<?php

namespace Tests\Feature\Media;

use App\Domain\Media\ByteSource;
use App\Domain\Media\Exceptions\StorageUnavailable;
use App\Domain\Media\MalwareScanner;
use App\Domain\Media\Spool;
use App\Domain\Media\Storage\LocalDiskBroker;
use App\Domain\Media\Storage\StoredObject;
use App\Domain\Media\Storage\TransferJournal;
use App\Domain\Media\StorageBroker;
use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\SubmissionFile;
use App\Support\Outbox;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Upload intents, chunked uploads, scanning and finalization (specification sections 7, 18, 19; AC09). */
class UploadFlowTest extends TestCase
{
    use UploadsMedia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisks();
    }

    public function test_happy_path_stores_real_bytes_and_streams_them_back(): void
    {
        $bytes = $this->png(3500);
        $draft = $this->draft();
        $this->as('ali');

        $intent = $this->intent($draft, 'homepage export.png', 3500, 'image/png')->assertCreated();
        $intent->assertJsonStructure(['uploadId', 'mediaId', 'chunkBytes', 'expiresAt'])->assertJsonPath('chunkBytes', 1024);
        $id = $intent->json('uploadId');
        $this->assertSame($id, $intent->json('mediaId'));

        $this->putChunk($id, substr($bytes, 0, 1024), 0, 3500)->assertOk()->assertExactJson(['offset' => 1024, 'state' => 'RECEIVING']);
        $this->getApi("/uploads/$id")->assertOk()->assertJsonPath('offset', 1024)->assertJsonPath('state', 'RECEIVING')
            ->assertJsonMissingPath('transferRef')->assertJsonMissingPath('driveId')->assertJsonMissingPath('fileId');
        // The spool holds ciphertext, not the uploaded bytes.
        $stored = Storage::disk('spool')->get(Storage::disk('spool')->files("uploads/$id")[0]);
        $this->assertStringNotContainsString(substr($bytes, 0, 64), $stored);

        foreach ([1024, 2048, 3072] as $at) {
            $this->putChunk($id, substr($bytes, $at, 1024), $at, 3500)->assertOk();
        }
        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertExactJson(['mediaId' => $id, 'state' => 'AVAILABLE']);

        $media = $this->media($id);
        $this->assertSame('AVAILABLE', $media->state);
        $this->assertSame('CLEAN', $media->scan_result);
        $this->assertSame(hash('sha256', $bytes), $media->sha256);
        $this->assertSame(3500, $media->actual_size);
        $this->assertSame('local', $media->drive_id);
        $this->assertStringContainsString("tasks/{$draft->task_id}/submissions/{$draft->sequence}/$id.png", $media->file_id);
        $this->assertFalse(Spool::exists($id), 'spool bytes are released once the file is available');
        $this->assertTrue(SubmissionFile::query()->where('submission_id', $draft->id)->where('media_id', $id)->exists());
        $this->postApi("/uploads/$id/complete")->assertOk()->assertJsonPath('state', 'AVAILABLE'); // replay

        // Metadata + ticket, then the bytes through the backend.
        $meta = $this->getApi("/media/$id/content")->assertOk()->assertJsonPath('disposition', 'inline-sandboxed')
            ->assertJsonPath('media.sha256', hash('sha256', $bytes))->assertJsonMissingPath('media.fileId');
        $full = $this->getApi("/media/$id/content?ticket=".$meta->json('ticket'))->assertOk();
        $downloaded = $this->body($full);
        $this->assertSame(3500, strlen($downloaded));
        $this->assertSame(hash('sha256', $bytes), hash('sha256', $downloaded));
        $full->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Length', '3500');
        $this->assertStringContainsString('inline', $full->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $full->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $full->headers->get('Cache-Control'));

        $ticket = $this->getApi("/media/$id/content")->json('ticket');
        $part = $this->getApi("/media/$id/content?ticket=$ticket", ['Range' => 'bytes=100-1999'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 100-1999/3500');
        $this->assertSame(substr($bytes, 100, 1900), $this->body($part));
        $this->assertSame(substr($bytes, -10), $this->body($this->getApi("/media/$id/content?download=1", ['Range' => 'bytes=-10'])->assertStatus(206)));
        $this->assertSame(substr($bytes, 3000), $this->body($this->getApi("/media/$id/content?download=1", ['Range' => 'bytes=3000-'])->assertStatus(206)));
        $this->getApi("/media/$id/content?download=1", ['Range' => 'bytes=9000-'])->assertStatus(416);

        $this->assertTrue(AuditEvent::query()->where('target_id', $id)->where('action', 'media.download')->exists());
        $this->assertTrue(AuditEvent::query()->where('target_id', $id)->where('action', 'media.available')->exists());
    }

    public function test_interrupted_upload_resumes_at_several_offsets_without_corruption(): void
    {
        $bytes = $this->png(5000);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->intent($draft, 'layout.png', 5000, 'image/png')->json('uploadId');

        $this->putChunk($id, substr($bytes, 0, 700), 0, 5000)->assertOk()->assertJsonPath('offset', 700);
        // Interrupted: the client asks where to continue.
        $this->assertSame(700, $this->getApi("/uploads/$id")->json('offset'));
        // The acknowledged chunk is sent again (lost response): idempotent, nothing is appended twice.
        $this->putChunk($id, substr($bytes, 0, 700), 0, 5000)->assertOk()->assertJsonPath('offset', 700);
        // A gap is refused with the expected offset.
        $gap = $this->putChunk($id, substr($bytes, 1500, 500), 1500, 5000);
        $gap->assertStatus(409)->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonPath('latest.offset', 700);
        // So is a chunk that overlaps the acknowledged bytes.
        $this->putChunk($id, substr($bytes, 500, 500), 500, 5000)->assertStatus(409)->assertJsonPath('latest.offset', 700);

        $this->putChunk($id, substr($bytes, 700, 1000), 700, 5000)->assertOk()->assertJsonPath('offset', 1700);
        $this->app->forgetInstance(\App\Domain\Media\UploadService::class); // "broker restart": only persisted state remains
        $this->assertSame(1700, $this->getApi("/uploads/$id")->json('offset'));
        $this->putChunk($id, substr($bytes, 1700, 333), 1700, 5000)->assertOk();
        $this->putChunk($id, substr($bytes, 1700, 333), 1700, 5000)->assertOk()->assertJsonPath('offset', 2033);
        $this->putChunk($id, substr($bytes, 2033, 1024), 2033, 5000)->assertOk();
        $this->putChunk($id, substr($bytes, 3057), 3057, 5000)->assertStatus(413); // larger than one chunk
        $this->putChunk($id, substr($bytes, 3057, 1000), 3057, 5000)->assertOk();
        $this->putChunk($id, substr($bytes, 4057), 4057, 5000)->assertOk()->assertJsonPath('offset', 5000);

        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');
        $this->assertSame(hash('sha256', $bytes), $this->media($id)->sha256);
        $downloaded = $this->body($this->getApi("/media/$id/content?download=1")->assertOk());
        $this->assertSame(5000, strlen($downloaded));
        $this->assertTrue($bytes === $downloaded);
    }

    public function test_size_mismatches_are_refused(): void
    {
        $bytes = $this->png(2000);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->intent($draft, 'a.png', 2000, 'image/png')->json('uploadId');

        $this->assertApiError($this->putChunk($id, substr($bytes, 0, 1000), 0, 2500), 400, 'VALIDATION_ERROR'); // wrong total
        $server = $this->transformHeadersToServerVars(['Content-Range' => 'bytes 0-999/2000', 'Content-Type' => 'application/octet-stream']);
        $short = $this->call('PUT', "/v1/uploads/$id/chunks", [], $this->prepareCookiesForRequest(), [], $server, substr($bytes, 0, 900));
        $this->assertApiError($short, 400, 'VALIDATION_ERROR'); // body shorter than the declared range
        $this->assertApiError($this->putJson("/v1/uploads/$id/chunks", []), 400, 'VALIDATION_ERROR');

        $this->putChunk($id, substr($bytes, 0, 1000), 0, 2000)->assertOk();
        $early = $this->postApi("/uploads/$id/complete");
        $early->assertStatus(409)->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonPath('latest.offset', 1000);
        $this->assertSame('RECEIVING', $this->media($id)->state);
    }

    public function test_client_checksum_is_verified_at_completion(): void
    {
        $bytes = $this->png(1500);
        $draft = $this->draft();
        $this->as('ali');
        $bad = $this->sendFile($draft, $bytes, 'a.png', 'image/png', 1024, ['sha256' => str_repeat('a', 64)]);
        $this->assertApiError($this->postApi("/uploads/$bad/complete"), 400, 'VALIDATION_ERROR');
        $this->assertSame('FAILED', $this->media($bad)->state);

        $good = $this->sendFile($draft, $bytes, 'b.png', 'image/png', 1024, ['sha256' => hash('sha256', $bytes)]);
        $this->postApi("/uploads/$good/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');
    }

    public function test_expired_intent_stops_accepting_data(): void
    {
        $bytes = $this->png(2000);
        $draft = $this->draft();
        $id = $this->as('ali')->intent($draft, 'a.png', 2000, 'image/png')->json('uploadId');
        $this->putChunk($id, substr($bytes, 0, 1000), 0, 2000)->assertOk();

        $this->travelTo(now()->addHours(25));
        $this->as('ali');
        $this->assertApiError($this->putChunk($id, substr($bytes, 1000), 1000, 2000), 409, 'INVALID_TRANSITION');
        $this->assertSame('EXPIRED', $this->media($id)->state);
        $this->assertFalse(Spool::exists($id));
        $this->assertApiError($this->putChunk($id, substr($bytes, 1000), 1000, 2000), 409, 'INVALID_TRANSITION');
        $this->postApi("/uploads/$id/complete")->assertOk()->assertJsonPath('state', 'EXPIRED');
    }

    public function test_capacity_limits_reject_new_intents_clearly(): void
    {
        $draft = $this->draft();
        $this->as('ali');
        $used = (int) MediaAsset::query()->whereIn('state', [...MediaAsset::PENDING_STATES, 'AVAILABLE'])->sum('size_bytes');

        // Pool full: nothing fits.
        config(['portal.storage.pool_bytes' => $used + 1000]);
        $full = $this->assertApiError($this->intent($draft, 'a.png', 2000, 'image/png'), 413, 'FILE_TOO_LARGE');
        $this->assertStringContainsString('capacity is full', $full->json('message'));

        // Critical (>= 95%): oversized intents are refused, small files still work.
        config(['portal.storage.pool_bytes' => (int) ($used / 0.97), 'portal.storage.critical_max_intent_bytes' => 4096]);
        $critical = $this->assertApiError($this->intent($draft, 'a.png', 5000, 'image/png'), 413, 'FILE_TOO_LARGE');
        $this->assertStringContainsString('critical capacity', $critical->json('message'));
        $this->intent($draft, 'a.png', 2000, 'image/png')->assertCreated();

        config(['portal.storage.pool_bytes' => $used * 10]);
        $this->intent($draft, 'b.png', 5000, 'image/png')->assertCreated();
    }

    public function test_malware_is_quarantined_audited_and_the_uploader_notified(): void
    {
        $bytes = str_pad('report '.MalwareScanner::testSignature(), 1500, ' padding');
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $bytes, 'notes.txt', 'text/plain', 1000); // the signature spans nothing special; chunks are scanned as one stream

        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertJsonPath('state', 'QUARANTINED');
        $media = $this->media($id);
        $this->assertSame('INFECTED', $media->scan_result);
        $this->assertNull($media->file_id);
        $this->assertFalse(Spool::exists($id));
        $this->assertSame([], Storage::disk('media')->allFiles());
        $this->assertTrue(AuditEvent::query()->where('action', 'media.quarantine')->where('target_id', $id)->exists());
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('ali'))->where('title', 'Upload quarantined')->exists());
        $this->assertApiError($this->getApi("/media/$id/content"), 409, 'INVALID_TRANSITION');
    }

    public function test_signature_split_across_chunks_is_still_detected(): void
    {
        $bytes = str_repeat('x', 990).MalwareScanner::testSignature().str_repeat('y', 500);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $bytes, 'notes.txt', 'text/plain', 1024);
        $this->postApi("/uploads/$id/complete")->assertJsonPath('state', 'QUARANTINED');
    }

    public function test_optional_clamav_verdicts(): void
    {
        config(['portal.uploads.clamav' => 'clamdscan --no-summary']);
        $draft = $this->draft();
        $this->as('ali');

        Process::fake(['*' => Process::result(output: 'stream: Win.Test FOUND', exitCode: 1)]);
        $infected = $this->sendFile($draft, $this->png(1200), 'a.png', 'image/png');
        $this->postApi("/uploads/$infected/complete")->assertJsonPath('state', 'QUARANTINED');

        // A scanner that cannot answer never yields a clean file: the upload stays pending.
        Process::fake(['*' => Process::result(exitCode: 2)]);
        $pending = $this->sendFile($draft, $this->png(1200), 'b.png', 'image/png');
        $this->assertApiError($this->postApi("/uploads/$pending/complete"), 503, 'DEPENDENCY_UNAVAILABLE');
        $this->assertSame('SCANNING', $this->media($pending)->state);

        Process::fake(['*' => Process::result(exitCode: 0)]);
        $this->postApi("/uploads/$pending/complete")->assertJsonPath('state', 'AVAILABLE');
    }

    public function test_blocked_names_types_and_real_signatures(): void
    {
        $draft = $this->draft();
        $this->as('ali');

        $exe = $this->assertApiError($this->intent($draft, 'setup.exe', 1000, 'application/octet-stream'), 400, 'VALIDATION_ERROR');
        $this->assertSame('.exe files are blocked (scripts such as .php, .aspx, .py and .pl, executables, web pages and unapproved archive types). Use .zip for archives.', $exe->json('fieldErrors.name'));
        // Server-side scripts, also hidden behind a harmless last extension or a different case.
        foreach (['shell.php' => 'php', 'Page.ASPX' => 'aspx', 'tool.py' => 'py', 'run.pl' => 'pl', 'x.phtml' => 'phtml', 'index.jsp' => 'jsp',
            'cgi.cgi' => 'cgi', 'photo.php.jpg' => 'php', 'report.py.pdf' => 'py', '.htaccess' => 'htaccess', 'web.config' => 'config'] as $name => $ext) {
            $this->assertApiError($this->intent($draft, $name, 1000, 'image/png'), 400, 'VALIDATION_ERROR')
                ->assertJsonPath('fieldErrors.name', ".$ext files are blocked (scripts such as .php, .aspx, .py and .pl, executables, web pages and unapproved archive types). Use .zip for archives.");
        }
        $this->assertApiError($this->intent($draft, 'notes.txt', 1000, 'text/x-php'), 400, 'VALIDATION_ERROR');
        $this->assertNull(\App\Domain\Media\UploadPolicy::blockedIn('logo.final.v2.png')); // ordinary dots are fine
        $this->assertNull(\App\Domain\Media\UploadPolicy::blockedIn('python-course-cover.png'));
        foreach ([['pack.rar', 'application/octet-stream'], ['page.HTML', 'application/octet-stream'], ['harmless.png', 'text/html'], ['trick.exe.', 'image/png']] as [$name, $mime]) {
            $this->assertApiError($this->intent($draft, $name, 1000, $mime), 400, 'VALIDATION_ERROR');
        }
        $this->assertApiError($this->intent($draft, '../evil.png', 1000, 'image/png'), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.name', 'Invalid file name.');
        $this->assertApiError($this->intent($draft, 'a.png', 0, 'image/png'), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.sizeBytes', "Empty files can't be uploaded.");
        $this->assertApiError($this->intent($draft, 'a.png', 10, 'image/png', ['category' => 'PAYSLIP']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->intent($draft, 'a.png', 10, 'image/png', ['driveId' => 'abc']), 400, 'VALIDATION_ERROR'); // unknown property

        // MIME mismatch: declared PNG, really a PDF (detected on the first chunk).
        $pdf = $this->pdf(1500);
        $id = $this->intent($draft, 'cover.png', 1500, 'image/png')->json('uploadId');
        $this->assertApiError($this->putChunk($id, substr($pdf, 0, 1024), 0, 1500), 400, 'VALIDATION_ERROR');
        $this->assertSame('FAILED', $this->media($id)->state);
        $this->assertFalse(Spool::exists($id));
        $this->assertApiError($this->putChunk($id, substr($pdf, 0, 1024), 0, 1500), 409, 'INVALID_TRANSITION');

        // Same check at completion when the first chunk was too small to judge.
        $id = $this->sendFile($draft, $pdf, 'cover.png', 'application/pdf', 100);
        $this->assertApiError($this->postApi("/uploads/$id/complete"), 400, 'VALIDATION_ERROR');
        $this->assertSame('FAILED', $this->media($id)->state);
        $this->assertStringContainsString('.png extension', $this->media($id)->last_error);

        // Executable signature under an innocent name and a generic type.
        $mz = "MZ\x90\x00\x03\x00\x00\x00".random_bytes(1492);
        $id = $this->sendFile($draft, $mz, 'tool.bin', 'application/octet-stream', 100);
        $refused = $this->assertApiError($this->postApi("/uploads/$id/complete"), 400, 'VALIDATION_ERROR');
        $this->assertStringContainsString('Executable or active content', $refused->json('message'));

        // Active HTML declared as text, and an unapproved archive by signature.
        $id = $this->intent($draft, 'readme.txt', 600, 'text/plain')->json('uploadId');
        $this->assertApiError($this->putChunk($id, str_pad("<!DOCTYPE html><html><script>alert(1)</script>", 600), 0, 600), 400, 'VALIDATION_ERROR');
        $id = $this->intent($draft, 'data.bin', 600, 'application/octet-stream')->json('uploadId');
        $this->assertApiError($this->putChunk($id, "Rar!\x1A\x07\x00".random_bytes(593), 0, 600), 400, 'VALIDATION_ERROR');

        // A real zip under the browser's Windows MIME alias is fine.
        $zip = "PK\x03\x04".random_bytes(1196);
        $id = $this->sendFile($draft, $zip, 'layout.zip', 'application/x-zip-compressed');
        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');
    }

    public function test_oversize_is_413_and_a_third_concurrent_upload_is_429(): void
    {
        $draft = $this->draft();
        $this->as('ali');
        config(['portal.uploads.max_bytes' => 10000]);
        $this->assertApiError($this->intent($draft, 'big.png', 10001, 'image/png'), 413, 'FILE_TOO_LARGE');

        $first = $this->intent($draft, 'a.png', 1200, 'image/png')->assertCreated()->json('uploadId');
        $this->intent($draft, 'b.png', 1200, 'image/png')->assertCreated();
        $third = $this->assertApiError($this->intent($draft, 'c.png', 1200, 'image/png'), 429, 'RATE_LIMITED');
        $third->assertJsonPath('retryable', true);

        // Finishing one frees a slot.
        $bytes = $this->png(1200);
        $this->putChunk($first, substr($bytes, 0, 1024), 0, 1200)->assertOk();
        $this->putChunk($first, substr($bytes, 1024), 1024, 1200)->assertOk();
        $this->postApi("/uploads/$first/complete")->assertStatus(202);
        $this->intent($draft, 'c.png', 1200, 'image/png')->assertCreated();
    }

    public function test_drive_outage_returns_503_keeps_the_upload_pending_and_a_retry_finishes_it(): void
    {
        $bytes = $this->png(2500);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $bytes, 'a.png', 'image/png');

        $this->setDriveUnavailable(true);
        $down = $this->assertApiError($this->postApi("/uploads/$id/complete"), 503, 'DEPENDENCY_UNAVAILABLE');
        $down->assertJsonPath('retryable', true);
        $media = $this->media($id);
        $this->assertSame('TRANSFERRING', $media->state); // pending, never AVAILABLE while bytes are missing
        $this->assertNull($media->file_id);
        $this->assertNotNull($media->last_error);
        $this->assertTrue(Spool::exists($id), 'the encrypted spool is preserved during the outage');
        $this->assertApiError($this->getApi("/media/$id/content"), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/uploads/$id/complete"), 503, 'DEPENDENCY_UNAVAILABLE');

        $this->setDriveUnavailable(false);
        $this->postApi("/uploads/$id/complete")->assertOk()->assertJsonPath('state', 'AVAILABLE');
        $this->assertSame(hash('sha256', $bytes), hash('sha256', $this->body($this->getApi("/media/$id/content?download=1"))));
        $this->assertFalse(Spool::exists($id));
    }

    public function test_outbox_backoff_finishes_a_pending_transfer_after_recovery(): void
    {
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $this->png(1500), 'a.png', 'image/png');
        $this->setDriveUnavailable(true);
        $this->postApi("/uploads/$id/complete")->assertStatus(503);

        $this->setDriveUnavailable(false);
        $this->assertSame(0, Outbox::relay()); // still backing off
        $this->travelTo(now()->addMinutes(2));
        Outbox::relay();
        $this->assertSame('AVAILABLE', $this->media($id)->state);
    }

    public function test_broker_dependency_error_is_503_then_succeeds_on_retry(): void
    {
        $broker = new class implements StorageBroker
        {
            public int $failures = 1;

            public function name(): string
            {
                return 'local';
            }

            public function put(MediaAsset $media, ByteSource $source, TransferJournal $journal): StoredObject
            {
                if ($this->failures-- > 0) {
                    throw new StorageUnavailable('The storage quota is exhausted. The file stays pending until space is available.');
                }

                return (new LocalDiskBroker)->put($media, $source, $journal);
            }

            public function open(MediaAsset $media, int $offset = 0, ?int $length = null): iterable
            {
                return (new LocalDiskBroker)->open($media, $offset, $length);
            }

            public function stat(MediaAsset $media): ?StoredObject
            {
                return null;
            }

            public function delete(MediaAsset $media): void {}

            public function cleanupOrphans(MediaAsset $media): int
            {
                return 0;
            }
        };
        $this->app->instance(StorageBroker::class, $broker);

        $bytes = $this->png(1500);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $bytes, 'a.png', 'image/png');
        $this->assertApiError($this->postApi("/uploads/$id/complete"), 503, 'DEPENDENCY_UNAVAILABLE');
        $this->assertSame('TRANSFERRING', $this->media($id)->state);
        $this->assertStringContainsString('quota', $this->media($id)->last_error);

        $this->postApi("/uploads/$id/complete")->assertJsonPath('state', 'AVAILABLE');
        $this->assertSame($bytes, $this->body($this->getApi("/media/$id/content?download=1")));
    }

    public function test_mock_style_json_ranges_work_only_with_development_sign_in(): void
    {
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->intent($draft, 'video.mp4', 3000, 'video/mp4')->json('uploadId');
        $this->putApi("/uploads/$id/chunks", ['start' => 0, 'end' => 2500, 'total' => 3000])->assertOk()->assertJsonPath('offset', 2500);
        $this->putApi("/uploads/$id/chunks", ['start' => 2500, 'end' => 3000, 'total' => 3000])->assertOk();
        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');
        $this->assertSame(hash('sha256', str_repeat("\0", 3000)), $this->media($id)->sha256);

        config(['portal.dev_login' => false]);
        $id = $this->intent($draft, 'video2.mp4', 3000, 'video/mp4')->json('uploadId');
        $this->assertApiError($this->putApi("/uploads/$id/chunks", ['start' => 0, 'end' => 3000, 'total' => 3000]), 400, 'VALIDATION_ERROR');
    }

    public function test_only_the_owner_of_a_task_or_draft_can_upload(): void
    {
        $draft = $this->draft();
        $bytes = $this->png(1200);
        $id = $this->as('ali')->intent($draft, 'a.png', 1200, 'image/png')->json('uploadId');

        // Another employee cannot use ali's draft or touch his upload.
        $this->as('fatima');
        $this->assertApiError($this->intent($draft, 'x.png', 1200, 'image/png'), 404, 'NOT_FOUND');
        $this->assertApiError($this->putChunk($id, $bytes, 0, 1200), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/uploads/$id"), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/uploads/$id/complete"), 404, 'NOT_FOUND');
        // Not even the manager or owner can write into someone's upload.
        $this->assertApiError($this->as('hamza')->getApi("/uploads/$id"), 404, 'NOT_FOUND');
        // A user without an employee record cannot upload at all.
        $this->assertApiError($this->as('nadia')->intent($draft, 'x.png', 1200, 'image/png'), 403, 'FORBIDDEN');

        // Draft/task mismatch, and a task that is not accepting work (ASSIGNED, not started).
        $this->as('ali');
        $this->assertApiError($this->intent($draft, 'x.png', 1200, 'image/png', ['taskId' => $this->id('tsk-hero')]), 400, 'VALIDATION_ERROR');
        $idle = $this->draft('ali', 'tsk-hero');
        $this->assertApiError($this->intent($idle, 'x.png', 1200, 'image/png'), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/uploads', ['taskId' => $draft->task_id, 'category' => 'PROJECT_OUTPUT', 'name' => 'x.png', 'sizeBytes' => 10, 'mimeType' => 'image/png']), 404, 'NOT_FOUND');

        // References without a draft need task.manage for the task.
        $reference = ['taskId' => $draft->task_id, 'category' => 'PROJECT_REFERENCE', 'name' => 'brief.pdf', 'sizeBytes' => 1200, 'mimeType' => 'application/pdf'];
        $this->assertApiError($this->postApi('/uploads', $reference), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('usman')->postApi('/uploads', $reference), 404, 'NOT_FOUND');
        $ref = $this->as('hamza')->postApi('/uploads', $reference)->assertCreated()->json('uploadId');
        $pdf = $this->pdf(1200);
        $this->putChunk($ref, substr($pdf, 0, 1024), 0, 1200)->assertOk();
        $this->putChunk($ref, substr($pdf, 1024), 1024, 1200)->assertOk();
        $this->postApi("/uploads/$ref/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');
        $this->assertStringContainsString("tasks/{$draft->task_id}/references/", $this->media($ref)->file_id);
        // The assignee can read the reference; an unrelated employee cannot.
        $this->as('ali')->getApi("/media/$ref/content")->assertOk();
        $this->assertApiError($this->as('usman')->getApi("/media/$ref/content"), 404, 'NOT_FOUND');
    }
}
