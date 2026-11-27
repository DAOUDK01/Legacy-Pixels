<?php

namespace Tests\Feature\Media;

use App\Models\MediaAsset;
use App\Models\Organization;
use App\Models\Submission;
use Database\Seeders\Demo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** Helpers for exercising the upload broker with real bytes. */
trait UploadsMedia
{
    protected function fakeMediaDisks(int $chunkBytes = 1024): void
    {
        Storage::fake('spool');
        Storage::fake('media');
        config(['portal.uploads.chunk_bytes' => $chunkBytes, 'portal.storage.driver' => 'local']);
    }

    /** A submission draft for an in-progress task of the persona (ali works on tsk-guidelines). */
    protected function draft(string $persona = 'ali', string $task = 'tsk-guidelines'): Submission
    {
        return Submission::query()->create([
            'organization_id' => Demo::org(),
            'task_id' => $this->id($task),
            'sequence' => (int) Submission::query()->withoutGlobalScopes()->where('task_id', $this->id($task))->max('sequence') + 1,
            'author_id' => $this->emp($persona),
            'summary' => '',
            'state' => 'DRAFT',
            'work_log_ids' => [],
        ]);
    }

    protected function intent(Submission $draft, string $name, int $size, string $mime, array $extra = []): TestResponse
    {
        return $this->postApi('/uploads', $extra + [
            'taskId' => $draft->task_id, 'submissionDraftId' => $draft->id, 'category' => 'PROJECT_OUTPUT',
            'name' => $name, 'sizeBytes' => $size, 'mimeType' => $mime,
        ]);
    }

    /** PUT raw bytes with a Content-Range header, exactly as the portal's upload client does. */
    protected function putChunk(string $uploadId, string $bytes, int $start, int $total): TestResponse
    {
        $server = $this->transformHeadersToServerVars([
            'Content-Range' => sprintf('bytes %d-%d/%d', $start, $start + strlen($bytes) - 1, $total),
            'Content-Type' => 'application/octet-stream',
            'Accept' => 'application/json',
        ]);

        return $this->call('PUT', "/v1/uploads/{$uploadId}/chunks", [], $this->prepareCookiesForRequest(), [], $server, $bytes);
    }

    /** Intent plus every chunk. Returns the upload id (which is also the media id). */
    protected function sendFile(Submission $draft, string $bytes, string $name, string $mime, int $chunk = 1024, array $extra = []): string
    {
        $uploadId = $this->intent($draft, $name, strlen($bytes), $mime, $extra)->assertCreated()->json('uploadId');
        for ($at = 0; $at < strlen($bytes); $at += $chunk) {
            $this->putChunk($uploadId, substr($bytes, $at, $chunk), $at, strlen($bytes))->assertOk();
        }

        return $uploadId;
    }

    /** Intent, chunks and completion; returns the media id of the finished upload. */
    protected function storeFile(Submission $draft, string $bytes, string $name = 'export.png', string $mime = 'image/png', int $chunk = 1024): string
    {
        $uploadId = $this->sendFile($draft, $bytes, $name, $mime, $chunk);
        $this->postApi("/uploads/{$uploadId}/complete")->assertStatus(202)->assertJsonPath('state', 'AVAILABLE');

        return $uploadId;
    }

    protected function png(int $size): string
    {
        return "\x89PNG\r\n\x1A\n".random_bytes($size - 8);
    }

    protected function pdf(int $size): string
    {
        return str_pad("%PDF-1.7\n", $size, "0123456789 obj endobj\n");
    }

    protected function media(string $id): MediaAsset
    {
        return MediaAsset::query()->withoutGlobalScopes()->findOrFail($id);
    }

    protected function setDriveUnavailable(bool $unavailable): void
    {
        Organization::query()->findOrFail(Demo::org())->putSetting('driveUnavailable', $unavailable);
    }

    /** Body of a streamed download. */
    protected function body(TestResponse $response): string
    {
        return $response->streamedContent();
    }
}
