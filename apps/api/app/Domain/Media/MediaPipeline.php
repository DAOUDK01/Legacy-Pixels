<?php

namespace App\Domain\Media;

use App\Domain\Media\Exceptions\DependencyUnavailable;
use App\Domain\Media\Exceptions\SpoolCorrupt;
use App\Domain\Media\Exceptions\StorageUnavailable;
use App\Domain\Media\Exceptions\TransferFailed;
use App\Domain\Media\Storage\IntentTransferJournal;
use App\Domain\Media\Storage\StorageBrokers;
use App\Models\MediaAsset;
use App\Models\UploadIntent;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Outbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finalization of a completely received upload (specification section 18):
 *
 *   SCANNING      the whole plaintext is hashed again and scanned; malware -> QUARANTINED
 *   TRANSFERRING  the scanned bytes go to permanent storage through the StorageBroker
 *   AVAILABLE     committed together with the storage reference and an outbox event
 *
 * It is idempotent and re-entrant: the outbox calls it again after any failure and it continues from
 * the recorded state. While a dependency is unavailable the asset stays pending in the spool with a
 * visible explanation; it is never reported available before the stored copy is verified.
 */
final class MediaPipeline
{
    public const DRIVE_OUTAGE = 'Google Drive is unavailable. The transfer will resume automatically.';

    private const REUPLOAD = 'Remove this file and upload it again.';

    public function __construct(private readonly MalwareScanner $scanner) {}

    /**
     * @throws DependencyUnavailable|Throwable when the work must be retried later
     */
    public function process(string $mediaId): void
    {
        // One worker per asset; a second caller simply leaves the work to the first.
        $lock = Cache::lock('media:process:'.$mediaId, 7200);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->run($mediaId);
        } finally {
            $lock->release();
        }
    }

    private function run(string $mediaId): void
    {
        $media = MediaAsset::query()->find($mediaId);
        $intent = $media ? UploadIntent::query()->where('media_id', $media->id)->orderByDesc('created_at')->first() : null;
        if ($media === null || $intent === null || $intent->completed_at === null
            || ! in_array($media->state, ['SCANNING', 'TRANSFERRING', 'FAILED'], true)) {
            return;
        }
        if ($media->state === 'FAILED' && ! Spool::exists($intent->id)) {
            return; // nothing left to retry: the uploader has to send the file again
        }

        try {
            $source = new SpoolSource($intent->id, (int) $intent->offset_bytes);

            if ($media->state !== 'TRANSFERRING' || $media->scan_result !== 'CLEAN') {
                if (! $this->scan($media, $intent, $source)) {
                    return;
                }
            }

            $stored = $this->transfer($media, $intent, $source);
        } catch (SpoolCorrupt $e) {
            $this->failPermanently($media, $intent, 'The uploaded bytes are no longer intact in temporary storage. '.self::REUPLOAD);

            return;
        }

        DB::transaction(function () use ($media, $intent, $stored) {
            $locked = MediaAsset::query()->whereKey($media->id)->lockForUpdate()->first();
            if ($locked === null || $locked->state !== 'TRANSFERRING') {
                return;
            }
            $locked->forceFill([
                'state' => 'AVAILABLE', 'drive_id' => $stored->driveId, 'file_id' => $stored->fileId, 'parent_id' => $stored->parentId,
                'actual_size' => $stored->size, 'last_error' => null,
            ])->save();
            $intent->forceFill(['transfer_ref' => null, 'last_error' => null])->save();
            Audit::log('media.available', 'MediaAsset', $locked->id, ['after' => ['state' => 'AVAILABLE', 'sizeBytes' => $stored->size, 'sha256' => $locked->sha256]]);
            // Spool bytes are released only after AVAILABLE is durable.
            Outbox::emit('media.available', ['mediaId' => $locked->id, 'uploadId' => $intent->id]);
        });
    }

    /** @return bool false when the asset left the pipeline (quarantined or failed) */
    private function scan(MediaAsset $media, UploadIntent $intent, SpoolSource $source): bool
    {
        $media->forceFill(['state' => 'SCANNING', 'scan_result' => 'PENDING'])->save();

        try {
            $verdict = $this->scanner->scan($source);
        } catch (DependencyUnavailable $e) {
            $media->forceFill(['last_error' => 'The malware scanner is unavailable. The scan will be retried automatically.'])->save();
            throw $e;
        }

        if ($verdict['bytes'] !== (int) $media->size_bytes || ($media->sha256 !== null && ! hash_equals($media->sha256, $verdict['sha256']))) {
            throw new SpoolCorrupt('Spooled bytes do not match the acknowledged upload.');
        }

        if ($verdict['result'] === MalwareScanner::INFECTED) {
            DB::transaction(function () use ($media, $intent, $verdict) {
                $media->forceFill([
                    'state' => 'QUARANTINED', 'scan_result' => 'INFECTED',
                    'last_error' => 'Malware scan failed. The file was quarantined and cannot be submitted.',
                ])->save();
                Audit::log('media.quarantine', 'MediaAsset', $media->id, ['reason' => $verdict['detail'], 'after' => ['state' => 'QUARANTINED', 'sha256' => $verdict['sha256']]]);
                Notifier::employee(
                    $media->uploader_id, 'SECURITY', 'Upload quarantined',
                    'A file you uploaded failed the malware scan and was quarantined. It cannot be submitted; remove it and upload a clean copy.',
                    $intent->task_id ? '/tasks/'.$intent->task_id : null, true,
                );
            });
            Spool::delete($intent->id); // infected bytes are not kept

            return false;
        }

        $media->forceFill(['state' => 'TRANSFERRING', 'scan_result' => 'CLEAN', 'sha256' => $verdict['sha256'], 'last_error' => null])->save();

        return true;
    }

    private function transfer(MediaAsset $media, UploadIntent $intent, SpoolSource $source): Storage\StoredObject
    {
        try {
            if (Ctx::org()?->setting('driveUnavailable')) {
                throw new StorageUnavailable(self::DRIVE_OUTAGE);
            }
            $stored = StorageBrokers::default()->put($media, $source, new IntentTransferJournal($intent));
            if ($stored->size !== (int) $media->size_bytes || $stored->fileId === '') {
                throw new TransferFailed('Storage reported a different size than the uploaded file.');
            }

            return $stored;
        } catch (DependencyUnavailable $e) {
            // Stay TRANSFERRING: the bytes remain in the spool and the outbox retries with backoff.
            $media->forceFill(['last_error' => $e->getMessage()])->save();
            throw $e;
        } catch (SpoolCorrupt $e) {
            throw $e;
        } catch (Throwable $e) {
            $media->forceFill(['state' => 'FAILED', 'last_error' => 'The transfer to storage failed. It will be retried automatically.'])->save();
            $intent->forceFill(['last_error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 250)])->save();
            Log::warning('media.transfer_failed', ['media' => $media->id, 'error' => class_basename($e)]);
            throw $e;
        }
    }

    private function failPermanently(MediaAsset $media, UploadIntent $intent, string $message): void
    {
        DB::transaction(function () use ($media, $intent, $message) {
            $media->forceFill(['state' => 'FAILED', 'last_error' => $message])->save();
            $intent->forceFill(['transfer_ref' => null])->save();
            Audit::log('media.failed', 'MediaAsset', $media->id, ['result' => 'FAILED', 'reason' => $message]);
        });
        Spool::delete($intent->id);
    }
}
