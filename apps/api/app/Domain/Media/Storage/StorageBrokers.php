<?php

namespace App\Domain\Media\Storage;

use App\Domain\Media\StorageBroker;
use App\Models\MediaAsset;

/**
 * Resolves the storage broker. New transfers use the broker selected by `portal.storage.driver`
 * ("local" or "drive"); reads use the broker that wrote the asset, so media stored before a driver
 * change stays readable. A container binding of StorageBroker::class overrides both (tests).
 */
final class StorageBrokers
{
    public static function default(): StorageBroker
    {
        if (app()->bound(StorageBroker::class)) {
            return app(StorageBroker::class);
        }

        return config('portal.storage.driver', 'local') === 'drive'
            ? app(GoogleDriveBroker::class)
            : app(LocalDiskBroker::class);
    }

    public static function for(MediaAsset $media): StorageBroker
    {
        if (app()->bound(StorageBroker::class)) {
            return app(StorageBroker::class);
        }
        if ($media->drive_id === LocalDiskBroker::NAME) {
            return app(LocalDiskBroker::class);
        }
        if ($media->drive_id !== null && in_array($media->drive_id, GoogleDriveBroker::approvedDriveIds(), true)) {
            return app(GoogleDriveBroker::class);
        }

        return self::default();
    }
}
