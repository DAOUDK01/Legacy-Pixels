<?php

namespace Tests\Feature\Media;

use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\MediaTicket;
use App\Models\Screenshot;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** GET /media/{id}/content: RBAC on every call, tickets, streaming headers (specification sections 18, 25). */
class MediaDownloadTest extends TestCase
{
    use UploadsMedia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisks();
    }

    private function sensitive(string $category, string $persona, string $name = 'file.pdf', string $mime = 'application/pdf'): MediaAsset
    {
        return MediaAsset::query()->create([
            'organization_id' => Demo::org(), 'category' => $category, 'name' => $name, 'mime_type' => $mime, 'size_bytes' => 100,
            'actual_size' => 100, 'state' => 'AVAILABLE', 'scan_result' => 'CLEAN', 'drive_id' => 'demo',
            'owner_type' => 'employee', 'owner_id' => $this->emp($persona),
        ]);
    }

    public function test_demo_media_has_metadata_and_ticket_but_no_bytes(): void
    {
        $png = $this->id('med-home-2');
        $meta = $this->as('ali')->getApi("/media/$png/content")->assertOk();
        $meta->assertJsonStructure(['media' => ['id', 'name', 'mimeType', 'sizeBytes', 'state'], 'ticket', 'expiresAt', 'disposition'])
            ->assertJsonPath('disposition', 'inline-sandboxed')->assertJsonMissingPath('media.driveId');
        $this->getApi('/media/'.$this->id('med-home-1').'/content')->assertOk()->assertJsonPath('disposition', 'attachment');
        $this->assertTrue(AuditEvent::query()->where('action', 'media.access')->where('target_id', $png)->where('actor_id', $this->usr('ali'))->exists());
        // The token itself is never stored.
        $this->assertFalse(MediaTicket::query()->where('token_hash', $meta->json('ticket'))->exists());
        $this->assertTrue(MediaTicket::query()->where('token_hash', hash('sha256', $meta->json('ticket')))->exists());

        $gone = $this->assertApiError($this->getApi("/media/$png/content?ticket=".$meta->json('ticket')), 404, 'NOT_FOUND');
        $this->assertStringContainsString('bytes unavailable', $gone->json('message'));
        $this->assertApiError($this->getApi("/media/$png/content?download=1"), 404, 'NOT_FOUND');
    }

    public function test_access_follows_task_visibility_and_file_state(): void
    {
        $png = $this->id('med-home-2'); // ali's submission on tsk-home (reviewer zara, manager hamza)
        foreach (['ali', 'zara', 'hamza', 'ayesha', 'nadia'] as $persona) {
            $this->as($persona)->getApi("/media/$png/content")->assertOk();
        }
        foreach (['usman', 'hira', 'omar'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi("/media/$png/content"), 404, 'NOT_FOUND');
            $this->assertApiError($this->getApi("/media/$png/content?download=1"), 404, 'NOT_FOUND');
        }
        $this->assertTrue(AuditEvent::query()->where('action', 'media.access')->where('target_id', $png)->where('result', 'DENIED')->exists());
        $this->assertApiError($this->as('ali')->getApi('/media/'.Str::uuid().'/content'), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/media/not-a-uuid/content'), 404, 'NOT_FOUND');

        // Not available: failed upload (its uploader) and quarantined file.
        $this->assertApiError($this->as('usman')->getApi('/media/'.$this->id('med-ep1-draft').'/content'), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->as('hira')->getApi('/media/'.$this->id('med-bad').'/content'), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->as('ali')->getApi('/media/'.$this->id('med-bad').'/content'), 404, 'NOT_FOUND');
    }

    public function test_another_employee_cannot_download_from_someone_elses_task(): void
    {
        $bytes = $this->png(1500);
        $draft = $this->draft();
        $id = $this->as('ali')->storeFile($draft, $bytes);
        $ticket = $this->getApi("/media/$id/content")->json('ticket');

        $this->as('fatima'); // same project, but not assignee, reviewer or manager of the task
        $this->assertApiError($this->getApi("/media/$id/content"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/media/$id/content?download=1"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/media/$id/content?ticket=$ticket"), 404, 'NOT_FOUND');

        $this->assertSame($bytes, $this->body($this->as('zara')->getApi("/media/$id/content?download=1")->assertOk()));
    }

    public function test_tickets_are_single_use_audience_bound_and_short_lived(): void
    {
        $bytes = $this->png(1500);
        $id = $this->as('ali')->storeFile($this->draft(), $bytes);

        // Reuse.
        $ticket = $this->getApi("/media/$id/content")->json('ticket');
        $this->assertSame($bytes, $this->body($this->getApi("/media/$id/content?ticket=$ticket")->assertOk()));
        $this->assertApiError($this->getApi("/media/$id/content?ticket=$ticket"), 403, 'FORBIDDEN');

        // Another user who may see the file still cannot use ali's ticket.
        $ticket = $this->getApi("/media/$id/content")->json('ticket');
        $this->assertApiError($this->as('zara')->getApi("/media/$id/content?ticket=$ticket"), 403, 'FORBIDDEN');
        // ...and the failed attempt did not burn it for its owner.
        $this->as('ali')->getApi("/media/$id/content?ticket=$ticket")->assertOk();

        // Expired.
        $ticket = $this->getApi("/media/$id/content")->json('ticket');
        $this->travelTo(now()->addSeconds(61));
        $this->assertApiError($this->as('ali')->getApi("/media/$id/content?ticket=$ticket"), 403, 'FORBIDDEN');

        // Forged, and a ticket for a different file.
        $this->assertApiError($this->getApi("/media/$id/content?ticket=dl_forged"), 403, 'FORBIDDEN');
        $other = $this->storeFile($this->draft(), $this->png(1200), 'other.png');
        $ticket = $this->getApi("/media/$other/content")->json('ticket');
        $this->assertApiError($this->getApi("/media/$id/content?ticket=$ticket"), 403, 'FORBIDDEN');
        $this->assertTrue(AuditEvent::query()->where('action', 'media.download')->where('result', 'DENIED')->exists());
    }

    public function test_non_previewable_types_are_forced_downloads_with_safe_headers(): void
    {
        $svg = str_pad('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 800);
        $draft = $this->draft();
        $this->as('ali');
        $id = $this->sendFile($draft, $svg, 'logo "final" ü.svg', 'image/svg+xml');
        $this->postApi("/uploads/$id/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');

        $this->getApi("/media/$id/content")->assertJsonPath('disposition', 'attachment');
        $response = $this->getApi("/media/$id/content?download=1")->assertOk();
        $response->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Accept-Ranges', 'bytes');
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringNotContainsString('"final"', $disposition);
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($svg, $this->body($response));

        // A previewable type can still be forced to download.
        $png = $this->storeFile($draft, $this->png(1200));
        $this->assertStringStartsWith('attachment;', $this->getApi("/media/$png/content?download=1&disposition=attachment")->headers->get('Content-Disposition'));
    }

    public function test_externally_deleted_file_is_reported_not_served(): void
    {
        $id = $this->as('ali')->storeFile($this->draft(), $this->png(1500));
        Storage::disk('media')->delete($this->media($id)->file_id);

        $gone = $this->assertApiError($this->getApi("/media/$id/content?download=1"), 404, 'NOT_FOUND');
        $this->assertStringContainsString('bytes unavailable', $gone->json('message'));
        $this->assertStringContainsString('missing', $this->media($id)->last_error);
        $this->assertTrue(AuditEvent::query()->where('action', 'media.missing')->where('target_id', $id)->exists());
    }

    public function test_screenshots_need_the_owner_or_evidence_access(): void
    {
        $media = MediaAsset::query()->create([
            'organization_id' => Demo::org(), 'category' => 'SCREENSHOT', 'name' => 'capture.png', 'mime_type' => 'image/png', 'size_bytes' => 100,
            'actual_size' => 100, 'state' => 'AVAILABLE', 'scan_result' => 'CLEAN', 'drive_id' => 'demo', 'uploader_id' => $this->emp('ali'),
        ]);
        $shot = Screenshot::query()->create([
            'organization_id' => Demo::org(), 'session_id' => (string) Str::uuid(), 'employee_id' => $this->emp('ali'),
            'capture_at' => now(), 'media_id' => $media->id, 'monitor' => '1',
        ]);

        $this->as('ali')->getApi("/media/{$media->id}/content")->assertOk();
        $this->as('ayesha')->getApi("/media/{$media->id}/content")->assertOk();
        foreach (['fatima', 'hamza', 'sana', 'nadia'] as $persona) { // manager and HR see summaries only, not evidence
            $this->assertApiError($this->as($persona)->getApi("/media/{$media->id}/content"), 404, 'NOT_FOUND');
        }

        $shot->forceFill(['restricted' => true])->save();
        $this->assertApiError($this->as('ali')->getApi("/media/{$media->id}/content"), 403, 'FORBIDDEN');
        $this->as('ayesha')->getApi("/media/{$media->id}/content")->assertOk(); // holds monitoring.restrict
    }

    public function test_payslips_and_hr_documents_are_restricted_to_the_subject_and_payroll_or_hr(): void
    {
        $payslip = $this->sensitive('PAYSLIP', 'ali')->id;
        $document = $this->sensitive('HR_DOCUMENT', 'ali')->id;

        foreach (['ali', 'omar', 'ayesha'] as $persona) {
            $this->as($persona)->getApi("/media/$payslip/content")->assertOk();
        }
        foreach (['fatima', 'hamza', 'sana', 'nadia', 'bilal'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi("/media/$payslip/content"), 404, 'NOT_FOUND');
        }
        foreach (['ali', 'sana', 'ayesha'] as $persona) {
            $this->as($persona)->getApi("/media/$document/content")->assertOk();
        }
        foreach (['fatima', 'hamza', 'omar', 'nadia', 'bilal'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi("/media/$document/content"), 404, 'NOT_FOUND');
        }
    }
}
