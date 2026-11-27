<?php

namespace Tests\Feature\Media;

use App\Domain\Media\Spool;
use App\Models\AuditEvent;
use App\Models\MediaTicket;
use App\Models\OutboxEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** media:expire-uploads, media:resume-transfers, media:cleanup-orphans and their schedule. */
class MediaHousekeepingTest extends TestCase
{
    use UploadsMedia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisks();
    }

    public function test_stale_uploads_expire_and_their_spool_bytes_are_removed(): void
    {
        $bytes = $this->png(2000);
        $draft = $this->draft();
        $this->as('ali');
        $stale = $this->intent($draft, 'stale.png', 2000, 'image/png')->json('uploadId');
        $this->putChunk($stale, substr($bytes, 0, 1000), 0, 2000)->assertOk();

        // Fully received but waiting for storage: must survive housekeeping however long the outage lasts.
        $this->setDriveUnavailable(true);
        $pending = $this->sendFile($draft, $bytes, 'pending.png', 'image/png');
        $this->postApi("/uploads/$pending/complete")->assertStatus(503);
        $ticket = $this->getApi('/media/'.$this->id('med-home-2').'/content')->json('ticket');
        Spool::write('00000000-0000-4000-8000-000000000000', 0, 'stray bytes without an upload record');

        $this->artisan('media:expire-uploads')->assertSuccessful();
        $this->assertSame('RECEIVING', $this->media($stale)->state); // still inside its lifetime

        $this->travelTo(now()->addHours(26));
        $fresh = $this->as('ali')->intent($draft, 'fresh.png', 2000, 'image/png')->assertCreated()->json('uploadId'); // stale one no longer counts
        $this->putChunk($fresh, substr($bytes, 0, 1000), 0, 2000)->assertOk();
        touch(Storage::disk('spool')->path('uploads/00000000-0000-4000-8000-000000000000/00000000000000000000.part'), now()->subDays(2)->getTimestamp());
        $this->artisan('media:expire-uploads')->assertSuccessful();

        $this->assertSame('EXPIRED', $this->media($stale)->state);
        $this->assertFalse(Spool::exists($stale));
        $this->assertTrue(AuditEvent::query()->where('action', 'media.upload.expire')->where('target_id', $stale)->exists());
        $this->assertSame('RECEIVING', $this->media($fresh)->state);
        $this->assertTrue(Spool::exists($fresh));
        $this->assertSame('TRANSFERRING', $this->media($pending)->state);
        $this->assertTrue(Spool::exists($pending));
        $this->assertFalse(Spool::exists('00000000-0000-4000-8000-000000000000'));
        $this->assertFalse(MediaTicket::query()->where('token_hash', hash('sha256', $ticket))->exists());
    }

    public function test_pending_transfers_are_resumed_after_an_outage_even_when_retries_ran_out(): void
    {
        $bytes = $this->png(1500);
        $this->as('ali');
        $id = $this->sendFile($this->draft(), $bytes, 'a.png', 'image/png');
        $this->setDriveUnavailable(true);
        $this->postApi("/uploads/$id/complete")->assertStatus(503);
        // The outage outlived the outbox retry budget.
        OutboxEvent::query()->where('type', 'media.process')->update(['status' => 'DEAD']);
        $this->setDriveUnavailable(false);

        $this->travelTo(now()->addMinutes(30));
        $this->artisan('media:resume-transfers')->assertSuccessful();

        $media = $this->media($id);
        $this->assertSame('AVAILABLE', $media->state);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', Storage::disk('media')->get($media->file_id)));
    }

    public function test_orphaned_stored_objects_of_recent_attempts_are_removed(): void
    {
        $this->as('ali');
        $draft = $this->draft();
        $kept = $this->storeFile($draft, $this->png(1500));
        $path = $this->media($kept)->file_id;
        // A leftover partial copy of the same logical asset, and an unrelated file.
        Storage::disk('media')->put($path.'.11111111.part', 'partial');
        Storage::disk('media')->put(dirname($path).'/unrelated.bin', 'other');

        $this->artisan('media:cleanup-orphans')->assertSuccessful();

        $this->assertTrue(Storage::disk('media')->exists($path));
        $this->assertFalse(Storage::disk('media')->exists($path.'.11111111.part'));
        $this->assertTrue(Storage::disk('media')->exists(dirname($path).'/unrelated.bin'));
    }

    public function test_housekeeping_is_scheduled(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();
        foreach (['media:expire-uploads', 'media:resume-transfers', 'media:cleanup-orphans'] as $command) {
            $this->assertStringContainsString($command, $output);
        }
    }
}
