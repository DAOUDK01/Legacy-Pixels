<?php

namespace App\Domain\Media;

use App\Domain\Media\Exceptions\SpoolCorrupt;
use App\Models\Employee;
use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\UploadIntent;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Outbox;
use HashContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The application upload broker (specification section 18): upload intents, sequential chunks with a
 * persisted verified offset and running SHA-256, and finalization. Bytes only ever travel to this
 * broker; storage credentials, provider ids and resumable session URIs never reach the caller.
 */
final class UploadService
{
    private const OPEN_STATES = ['INITIATED', 'RECEIVING'];

    private const EXPIRED_MESSAGE = 'This upload expired before it was finished. Upload the file again.';

    /* ------------------------------------------------------------------ intent */

    /**
     * @param  array<string,mixed>  $data  validated request body
     * @return array{uploadId:string, mediaId:string, chunkBytes:int, expiresAt:string}
     */
    public function createIntent(array $data): array
    {
        $me = Ctx::employeeId() ?? Api::forbidden('Only employees can upload work files.');

        $name = trim((string) ($data['name'] ?? ''));
        $size = $data['sizeBytes'] ?? null;
        $mime = UploadPolicy::normalizeMime($data['mimeType'] ?? null);
        $category = (string) ($data['category'] ?? '');
        $extension = UploadPolicy::extension($name);

        $errors = [];
        if (! in_array($category, UploadPolicy::UPLOADABLE_CATEGORIES, true)) {
            $errors['category'] = 'Unsupported upload category.';
        }
        if (! UploadPolicy::validName($name)) {
            $errors['name'] = 'Invalid file name.';
        }
        if (! is_int($size) || $size <= 0) {
            $errors['sizeBytes'] = "Empty files can't be uploaded.";
        }
        $blocked = UploadPolicy::blockedIn($name);
        if ($blocked !== null || UploadPolicy::blockedMime($mime)) {
            $errors['name'] = UploadPolicy::blockedMessage($blocked ?? $extension);
        }
        if ($errors) {
            Api::validation($errors, $errors['name'] ?? "The file can't be uploaded.");
        }
        if ($size > UploadPolicy::maxBytes()) {
            Api::fail(413, 'FILE_TOO_LARGE', 'Files are limited to '.UploadPolicy::formatBytes(UploadPolicy::maxBytes()).' each.');
        }

        [$task, $submission] = $this->resolveTarget($data, $category, $me);

        return DB::transaction(function () use ($me, $name, $size, $mime, $category, $task, $submission, $data) {
            // Serialize intent creation per employee so the concurrency limit cannot be raced.
            Employee::query()->whereKey($me)->lockForUpdate()->first();

            $open = UploadIntent::query()
                ->where('created_by', $me)->whereNull('completed_at')->where('expires_at', '>', now())
                ->whereIn('media_id', MediaAsset::query()->whereIn('state', self::OPEN_STATES)->select('id'))
                ->count();
            $limit = (int) config('portal.uploads.max_concurrent', 2);
            if ($open >= $limit) {
                Api::fail(429, 'RATE_LIMITED', 'You already have two uploads in progress. Wait for one to finish.', ['retryable' => true]);
            }
            if (($refusal = UploadPolicy::capacityRefusal($size)) !== null) {
                Api::fail(413, 'FILE_TOO_LARGE', $refusal);
            }

            $media = MediaAsset::query()->create([
                'category' => $category, 'name' => $name, 'mime_type' => $mime, 'size_bytes' => $size,
                'state' => 'INITIATED', 'scan_result' => 'PENDING', 'uploader_id' => $me,
                'owner_type' => $submission ? 'submission' : 'task', 'owner_id' => $submission?->id ?? $task->id,
            ]);
            $expiresAt = now()->addHours((int) config('portal.uploads.intent_ttl_hours', 24));
            // The application upload id is the logical asset id, exactly as the portal contract has it.
            $intent = UploadIntent::query()->create([
                'id' => $media->id, 'media_id' => $media->id, 'task_id' => $task->id, 'submission_id' => $submission?->id,
                'offset_bytes' => 0, 'chunk_bytes' => UploadPolicy::chunkBytes(),
                'client_hash' => isset($data['sha256']) ? strtolower((string) $data['sha256']) : null,
                'expires_at' => $expiresAt, 'created_by' => $me,
            ]);
            if ($submission !== null) {
                SubmissionFile::query()->create([
                    'submission_id' => $submission->id, 'media_id' => $media->id,
                    'purpose' => $category === 'PROJECT_REFERENCE' ? 'REFERENCE' : 'OUTPUT',
                    'display_order' => (int) SubmissionFile::query()->where('submission_id', $submission->id)->max('display_order') + 1,
                ]);
            }
            Audit::log('media.upload.intent', 'MediaAsset', $media->id, ['after' => ['category' => $category, 'sizeBytes' => $size, 'taskId' => $task->id]]);

            return ['uploadId' => $intent->id, 'mediaId' => $media->id, 'chunkBytes' => (int) $intent->chunk_bytes, 'expiresAt' => Api::ts($expiresAt)];
        });
    }

    /**
     * Ownership rules: an output or reference attached to a submission draft needs the draft's author,
     * who must be the task assignee while the task accepts work; a reference without a draft needs
     * task.manage for the task.
     *
     * @return array{0:Task, 1:?Submission}
     */
    private function resolveTarget(array $data, string $category, string $me): array
    {
        $taskId = is_string($data['taskId'] ?? null) ? $data['taskId'] : null;
        $draftId = is_string($data['submissionDraftId'] ?? null) ? $data['submissionDraftId'] : null;

        if ($draftId === null && $category === 'PROJECT_REFERENCE') {
            $task = $taskId !== null && Str::isUuid($taskId) ? Task::query()->find($taskId) : null;
            if ($task === null || ! Authz::canSeeTask($task)) {
                Api::notFound('Task not found.');
            }
            $project = Project::query()->find($task->project_id);
            $scope = Authz::scopeOf('task.manage');
            $manages = $scope === 'organization' || ($scope === 'team' && $project?->manager_id === $me);
            if (! $manages || ! $this->writable($project) || in_array($task->state, Task::TERMINAL_STATES, true)) {
                Api::forbidden('Only a manager of this task can add reference files to it.');
            }

            return [$task, null];
        }

        $submission = $draftId !== null && Str::isUuid($draftId) ? Submission::query()->find($draftId) : null;
        if ($submission === null || $submission->author_id !== $me || $submission->state !== 'DRAFT') {
            Api::notFound('Submission draft not found.');
        }
        if ($submission->task_id !== $taskId) {
            Api::validation(['taskId' => 'The draft does not belong to this task.']);
        }
        $task = Task::query()->find($submission->task_id);
        if ($task === null || ! Authz::canSeeTask($task)) {
            Api::notFound('Task not found.');
        }
        $canSubmit = $task->assignee_id === $me
            && $this->writable(Project::query()->find($task->project_id))
            && in_array($task->state, ['IN_PROGRESS', 'REVISION_REQUESTED'], true);
        if (! $canSubmit) {
            Api::forbidden("This task isn't accepting uploads from you right now.");
        }

        return [$task, $submission];
    }

    private function writable(?Project $project): bool
    {
        return $project !== null && ! in_array($project->state, ['ARCHIVED', 'CANCELLED'], true);
    }

    /* ------------------------------------------------------------------ lookup */

    /** The caller's own upload, or 404 (another employee's upload is indistinguishable from none). */
    public function ownIntent(string $uploadId): UploadIntent
    {
        $me = Ctx::employeeId();
        $intent = $me !== null && Str::isUuid($uploadId)
            ? UploadIntent::query()->whereKey($uploadId)->where('created_by', $me)->first()
            : null;

        return $intent ?? Api::notFound('Upload not found.');
    }

    /** State and verified offset, for resuming after an interruption. */
    public function describe(string $uploadId): array
    {
        $intent = $this->ownIntent($uploadId);
        $media = MediaAsset::query()->find($intent->media_id) ?? Api::notFound('Upload not found.');

        return array_merge($media->toApi(), array_filter([
            'uploadId' => $intent->id,
            'mediaId' => $media->id,
            'offset' => (int) $intent->offset_bytes,
            'receivedBytes' => (int) $intent->offset_bytes,
            'chunkBytes' => (int) $intent->chunk_bytes,
            'expiresAt' => Api::ts($intent->expires_at),
            'taskId' => $intent->task_id,
            'submissionId' => $intent->submission_id,
        ], static fn ($v) => $v !== null));
    }

    /* ------------------------------------------------------------------ chunks */

    /**
     * Accept the byte range [$start, $end) of a file of $total bytes. $bytes is null for a declared
     * (development-only) range that carries no data.
     *
     * @return array{offset:int, state:string}
     */
    public function receive(string $uploadId, int $start, int $end, int $total, ?string $bytes): array
    {
        $this->ownIntent($uploadId);

        try {
            $outcome = DB::transaction(function () use ($uploadId, $start, $end, $total, $bytes) {
                [$intent, $media] = $this->lock($uploadId);
                if (! in_array($media->state, self::OPEN_STATES, true)) {
                    return ['error' => 'closed'];
                }
                if ($intent->expires_at->isPast()) {
                    $this->expire($media, $intent);

                    return ['error' => 'expired'];
                }
                $offset = (int) $intent->offset_bytes;
                if ($total !== (int) $media->size_bytes || $end <= $start || $end > (int) $media->size_bytes) {
                    return ['error' => 'range'];
                }
                if ($end - $start > (int) $intent->chunk_bytes && $bytes !== null) {
                    return ['error' => 'chunk', 'limit' => (int) $intent->chunk_bytes];
                }
                if ($end <= $offset) {
                    return ['offset' => $offset, 'state' => $media->state]; // already acknowledged: idempotent
                }
                if ($start !== $offset) {
                    return ['error' => 'offset', 'offset' => $offset];
                }

                // Fail fast on the first bytes when they are enough to judge; the check is repeated at completion.
                if ($bytes !== null && $start === 0 && (strlen($bytes) >= 512 || $end === $total)) {
                    $refusal = ContentInspector::refusal(substr($bytes, 0, ContentInspector::HEAD_BYTES), $media->name, $media->mime_type);
                    if ($refusal !== null) {
                        $this->reject($media, $intent, $refusal);

                        return ['error' => 'rejected', 'message' => $refusal];
                    }
                }

                $hash = $this->hashContext($intent);
                if ($bytes !== null) {
                    Spool::write($intent->id, $start, $bytes);
                    hash_update($hash, $bytes);
                } else {
                    for ($at = $start; $at < $end; $at += (int) $intent->chunk_bytes) {
                        $zeros = str_repeat("\0", min((int) $intent->chunk_bytes, $end - $at));
                        Spool::write($intent->id, $at, $zeros);
                        hash_update($hash, $zeros);
                    }
                }

                $intent->forceFill([
                    'offset_bytes' => $end,
                    'hash_state' => base64_encode(serialize($hash)),
                    'synthetic' => $intent->synthetic || $bytes === null,
                ])->save();
                if ($media->state !== 'RECEIVING') {
                    $media->forceFill(['state' => 'RECEIVING'])->save();
                }

                return ['offset' => $end, 'state' => 'RECEIVING'];
            });
        } catch (\League\Flysystem\FilesystemException|\Illuminate\Contracts\Filesystem\FileNotFoundException $e) {
            Api::unavailable('Temporary upload storage is unavailable. Retry this chunk shortly.');
        }

        return match ($outcome['error'] ?? null) {
            null => $outcome,
            'closed' => Api::invalidTransition('This upload is no longer accepting data.'),
            'expired' => $this->afterExpiry($uploadId),
            'range' => Api::validation(['range' => 'Invalid byte range.']),
            'chunk' => Api::fail(413, 'FILE_TOO_LARGE', 'Chunks are limited to '.UploadPolicy::formatBytes($outcome['limit']).'.'),
            'offset' => Api::fail(409, 'VALIDATION_ERROR', "Expected offset {$outcome['offset']}.", ['latest' => ['offset' => $outcome['offset']]]),
            'rejected' => $this->afterRejection($uploadId, $outcome['message']),
        };
    }

    /* ------------------------------------------------------------------ complete */

    /**
     * Finalize: verify size, signature and hash, then hand over to the pipeline after commit.
     *
     * @return array{accepted:bool, mediaId:string, state:string}
     */
    public function complete(string $uploadId): array
    {
        $this->ownIntent($uploadId);

        $outcome = DB::transaction(function () use ($uploadId) {
            [$intent, $media] = $this->lock($uploadId);

            if (in_array($media->state, self::OPEN_STATES, true)) {
                if ($intent->expires_at->isPast()) {
                    $this->expire($media, $intent);

                    return ['error' => 'expired'];
                }
                if ((int) $intent->offset_bytes < (int) $media->size_bytes) {
                    return ['error' => 'incomplete', 'offset' => (int) $intent->offset_bytes];
                }

                $sha256 = hash_final($this->hashContext($intent));
                $refusal = $this->contentRefusal($intent, $media);
                if ($refusal === null && $intent->client_hash !== null && ! hash_equals($intent->client_hash, $sha256)) {
                    $refusal = 'The received bytes do not match the checksum sent with the upload.';
                }
                if ($refusal !== null) {
                    $this->reject($media, $intent, $refusal);

                    return ['error' => 'rejected', 'message' => $refusal];
                }

                $media->forceFill(['state' => 'SCANNING', 'scan_result' => 'PENDING', 'sha256' => $sha256, 'last_error' => null])->save();
                $intent->forceFill(['completed_at' => now()])->save();
                Audit::log('media.upload.complete', 'MediaAsset', $media->id, ['after' => ['sizeBytes' => (int) $media->size_bytes, 'sha256' => $sha256]]);
                Outbox::emit('media.process', ['mediaId' => $media->id]);

                return ['accepted' => true];
            }

            // A pending transfer (storage outage, scanner outage, transient failure) is picked up again.
            $retryable = in_array($media->state, ['SCANNING', 'TRANSFERRING'], true)
                || ($media->state === 'FAILED' && $intent->completed_at !== null && Spool::exists($intent->id));
            if ($retryable) {
                Outbox::emit('media.process', ['mediaId' => $media->id]);
            }

            return ['accepted' => false];
        });

        if (isset($outcome['error'])) {
            match ($outcome['error']) {
                'expired' => $this->afterExpiry($uploadId),
                'incomplete' => Api::fail(409, 'VALIDATION_ERROR', 'Not all bytes have been received yet.', ['latest' => ['offset' => $outcome['offset']]]),
                'rejected' => $this->afterRejection($uploadId, $outcome['message']),
            };
        }

        // With in-process delivery the pipeline has already run; otherwise the state is still SCANNING.
        $media = MediaAsset::query()->findOrFail($uploadId);
        if (in_array($media->state, ['SCANNING', 'TRANSFERRING'], true) && $media->last_error !== null) {
            Api::unavailable($media->state === 'TRANSFERRING'
                ? 'Storage is unavailable. Your file is saved as a pending upload and will finish when storage recovers.'
                : 'The malware scanner is unavailable. Your file is saved as a pending upload and will be scanned when it recovers.');
        }

        return ['accepted' => $outcome['accepted'], 'mediaId' => $media->id, 'state' => $media->state];
    }

    /* ------------------------------------------------------------------ internals */

    /** @return array{0:UploadIntent, 1:MediaAsset} both rows locked for the current transaction */
    private function lock(string $uploadId): array
    {
        $intent = UploadIntent::query()->whereKey($uploadId)->lockForUpdate()->first() ?? Api::notFound('Upload not found.');
        $media = MediaAsset::query()->whereKey($intent->media_id)->lockForUpdate()->first() ?? Api::notFound('Upload not found.');

        return [$intent, $media];
    }

    private function hashContext(UploadIntent $intent): HashContext
    {
        if (is_string($intent->hash_state) && $intent->hash_state !== '') {
            $context = @unserialize((string) base64_decode($intent->hash_state, true), ['allowed_classes' => [HashContext::class]]);
            if ($context instanceof HashContext) {
                return $context;
            }
        }

        return hash_init('sha256');
    }

    /** Signature check of the real leading bytes against the declared name and type. */
    private function contentRefusal(UploadIntent $intent, MediaAsset $media): ?string
    {
        if ($intent->synthetic) {
            // Declared ranges carry no real bytes; they exist only for the development sign-in mode.
            return config('portal.dev_login') ? null : 'This upload did not contain file data.';
        }
        try {
            $source = new SpoolSource($intent->id, (int) $intent->offset_bytes);
            $head = $source->read(0, min(ContentInspector::HEAD_BYTES, $source->size()));
        } catch (Throwable) {
            return 'The uploaded bytes are no longer intact in temporary storage. Upload the file again.';
        }

        return ContentInspector::refusal($head, $media->name, $media->mime_type);
    }

    private function reject(MediaAsset $media, UploadIntent $intent, string $reason): void
    {
        $media->forceFill(['state' => 'FAILED', 'last_error' => $reason])->save();
        Audit::log('media.upload.rejected', 'MediaAsset', $media->id, ['result' => 'DENIED', 'reason' => $reason]);
    }

    private function expire(MediaAsset $media, UploadIntent $intent): void
    {
        $media->forceFill(['state' => 'EXPIRED', 'last_error' => self::EXPIRED_MESSAGE])->save();
        Audit::log('media.upload.expire', 'MediaAsset', $media->id, ['after' => ['state' => 'EXPIRED', 'receivedBytes' => (int) $intent->offset_bytes]]);
    }

    private function afterExpiry(string $uploadId): never
    {
        Spool::delete($uploadId);
        Api::invalidTransition(self::EXPIRED_MESSAGE);
    }

    private function afterRejection(string $uploadId, string $message): never
    {
        Spool::delete($uploadId);
        Api::validation(['file' => $message], $message);
    }

    /** Expire one stale intent from housekeeping (no caller context). */
    public function expireStale(UploadIntent $stale): bool
    {
        $expired = DB::transaction(function () use ($stale) {
            [$intent, $media] = $this->lock($stale->id);
            if (! in_array($media->state, self::OPEN_STATES, true) || $intent->expires_at->isFuture()) {
                return false;
            }
            $this->expire($media, $intent);

            return true;
        });
        if ($expired) {
            Spool::delete($stale->id);
        }

        return $expired;
    }
}
