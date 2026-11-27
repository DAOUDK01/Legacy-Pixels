<?php

namespace App\Domain\Media;

use App\Domain\Media\Storage\StoredObject;
use App\Domain\Media\Storage\TransferJournal;
use App\Models\MediaAsset;

/**
 * Permanent storage behind the application broker (specification sections 17 and 18). The browser and
 * the agent never talk to the provider: no credential, provider URL or resumable session URI leaves
 * this layer, and every provider id used here comes from the database or configuration, never from a
 * caller.
 *
 * Implementations: Storage\LocalDiskBroker (development and tests) and Storage\GoogleDriveBroker (Shared Drives),
 * selected by `portal.storage.driver`.
 *
 * Failure contract:
 *  - Exceptions\StorageUnavailable  the provider is down, throttling or out of quota: keep the bytes, retry later
 *  - Exceptions\TransferFailed      this attempt cannot succeed as-is
 *  - Exceptions\StorageObjectMissing the stored object is gone
 */
interface StorageBroker
{
    /** Value recorded in media_assets.drive_id for objects written by this broker's default pool. */
    public function name(): string;

    /**
     * Store the complete, scanned bytes of one logical asset and return the verified object.
     *
     * Must be safe to call again after any interruption: an unfinished transfer is resumed from the
     * offset the provider acknowledged, and an object already stored for this logical asset is reused
     * instead of creating a duplicate.
     */
    public function put(MediaAsset $media, ByteSource $source, TransferJournal $journal): StoredObject;

    /**
     * Open the stored bytes of an available asset. The provider request is made before this returns,
     * so a missing or unreachable object is reported before any byte is sent to the client.
     *
     * @return iterable<string> blocks of at most 1 MiB covering [$offset, $offset + $length)
     */
    public function open(MediaAsset $media, int $offset = 0, ?int $length = null): iterable;

    /** Current provider metadata of the asset's object, or null when it no longer exists. */
    public function stat(MediaAsset $media): ?StoredObject;

    /** Remove the asset's stored object. Removing an object that is already gone succeeds. */
    public function delete(MediaAsset $media): void;

    /**
     * Remove stored objects that belong to this logical asset but are not the one the database points
     * at (duplicates from repeated attempts, leftovers of failed or expired uploads).
     *
     * @return int number of objects removed
     */
    public function cleanupOrphans(MediaAsset $media): int;
}
