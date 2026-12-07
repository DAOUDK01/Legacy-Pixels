<?php

namespace App\Domain\Media\Storage;

use App\Domain\Media\ByteSource;
use App\Domain\Media\Exceptions\StorageObjectMissing;
use App\Domain\Media\Exceptions\StorageUnavailable;
use App\Domain\Media\Exceptions\TransferFailed;
use App\Domain\Media\StorageBroker;
use App\Models\MediaAsset;
use App\Support\Outbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Google Shared Drive storage (specification sections 17 and 18).
 *
 *  - Drive v3 `files.create?uploadType=resumable&supportsAllDrives=true` into a parent folder resolved
 *    on the server inside an approved Shared Drive; a caller-supplied Drive id or URL is never used.
 *  - Chunks are multiples of 256 KiB except the last; 308 responses continue from the acknowledged
 *    offset; after any interruption the session is asked what it holds (`Content-Range: bytes * /total`).
 *  - 429 / 5xx / connection failures are retried with exponential backoff and jitter; an expired session
 *    (404 / 410) starts a new transfer attempt for the same logical asset.
 *  - Before a replacement file is created the drive is reconciled by `appProperties.logicalAssetId`;
 *    one verified file is selected and any other copy is queued for orphan cleanup.
 *  - The finished file is validated (id, size, checksum, appProperties, drive) before it is reported.
 *
 * The session URI is a short-lived secret kept only in the encrypted transfer journal.
 */
final class GoogleDriveBroker implements StorageBroker
{
    private const API = 'https://www.googleapis.com/drive/v3';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3';

    private const SESSION_PREFIX = 'https://www.googleapis.com/upload/drive/';

    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private const FIELDS = 'id,name,size,mimeType,sha256Checksum,parents,driveId,trashed,appProperties,createdTime';

    private const QUANTUM = 262144; // 256 KiB

    private const MAX_RETRIES = 5;

    private const MAX_SESSIONS = 3;

    private const BLOCK = 1048576;

    private const OUTAGE = 'Google Drive is unavailable. The transfer will resume automatically.';

    public function __construct(private readonly GoogleServiceAccount $account) {}

    public function name(): string
    {
        return 'drive';
    }

    /** @return list<string> the Shared Drives this application may touch */
    public static function approvedDriveIds(): array
    {
        return array_values(array_filter([
            config('portal.storage.drive.project_drive_id'),
            config('portal.storage.drive.sensitive_drive_id'),
            config('portal.storage.drive.hr_drive_id'),
        ], static fn ($id) => is_string($id) && $id !== ''));
    }

    /* ------------------------------------------------------------------ upload */

    public function put(MediaAsset $media, ByteSource $source, TransferJournal $journal): StoredObject
    {
        $location = MediaLocation::for($media);
        $driveId = $this->driveFor($location->pool);
        $total = $source->size();
        $state = $journal->load();
        $retrying = $state !== null;
        $sessions = 0;

        while (true) {
            $offset = 0;
            $uri = is_array($state) ? ($state['sessionUri'] ?? null) : null;

            if (is_string($uri) && str_starts_with($uri, self::SESSION_PREFIX) && ($state['driveId'] ?? null) === $driveId) {
                // An earlier attempt left a session: ask the provider what it already holds.
                $status = $this->sessionStatus($uri, $total);
                if (isset($status['file'])) {
                    return $this->finish($media, $status['file'], $driveId, $total, $journal);
                }
                if (isset($status['expired'])) {
                    $state = null;

                    continue;
                }
                $offset = $status['offset'];
            } else {
                if ($retrying && ($existing = $this->reconcile($media, $driveId, $total)) !== null) {
                    $journal->clear();

                    return $existing;
                }
                if (++$sessions > self::MAX_SESSIONS) {
                    throw new StorageUnavailable('The storage transfer session kept expiring. The transfer will be retried.');
                }
                $state = $this->startSession($media, $location, $driveId, $total);
                $journal->save($state);
                $retrying = true;
                $uri = $state['sessionUri'];
            }

            $result = $this->sendChunks($uri, $source, $offset, $total);
            if (isset($result['file'])) {
                return $this->finish($media, $result['file'], $driveId, $total, $journal);
            }
            // The session expired mid-transfer: reconcile, then a new attempt linked to the same logical asset.
            $state = null;
        }
    }

    /** @return array{attemptId:string, sessionUri:string, driveId:string, parentId:string, startedAt:string} */
    private function startSession(MediaAsset $media, MediaLocation $location, string $driveId, int $total): array
    {
        $attemptId = (string) Str::uuid();
        $mime = $media->mime_type ?: 'application/octet-stream';
        $fresh = false;

        while (true) {
            $parentId = $this->resolveFolder($driveId, $location->segments, $fresh);
            $response = $this->call(fn (PendingRequest $http) => $http
                ->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $total])
                ->post(self::UPLOAD.'/files?uploadType=resumable&supportsAllDrives=true', [
                    'name' => MediaLocation::objectName($media),
                    'mimeType' => $mime,
                    'parents' => [$parentId],
                    'appProperties' => ['logicalAssetId' => $media->id, 'attemptId' => $attemptId],
                ]));
            if ($response->status() === 404 && ! $fresh) {
                $fresh = true; // a cached folder id no longer exists: resolve the hierarchy again

                continue;
            }
            if (! $response->successful()) {
                throw $this->failure($response, 'transfer');
            }
            $uri = (string) $response->header('Location');
            if (! str_starts_with($uri, self::SESSION_PREFIX)) {
                throw new TransferFailed('Storage did not return a usable transfer session.');
            }

            return ['attemptId' => $attemptId, 'sessionUri' => $uri, 'driveId' => $driveId, 'parentId' => $parentId, 'startedAt' => now()->toIso8601String()];
        }
    }

    /**
     * Send the remaining bytes. Returns ['file' => metadata] when the provider completed the file or
     * ['expired' => true] when the session is gone.
     *
     * @return array{file?:array<string,mixed>, expired?:bool}
     */
    private function sendChunks(string $uri, ByteSource $source, int $offset, int $total): array
    {
        $chunk = $this->chunkBytes();
        $failures = 0;

        while (true) {
            if ($offset >= $total) {
                // Everything is acknowledged but the file was not reported yet.
                $status = $this->sessionStatus($uri, $total);
                if (isset($status['file']) || isset($status['expired'])) {
                    return $status;
                }
                throw new TransferFailed('Storage acknowledged every byte but did not finish the file.');
            }

            $length = min($chunk, $total - $offset);
            $end = $offset + $length - 1;
            $body = $source->read($offset, $length);
            if (strlen($body) !== $length) {
                throw new TransferFailed('The spooled bytes are shorter than expected.');
            }

            $response = $this->attempt(fn (PendingRequest $http) => $http
                ->withHeaders(['Content-Range' => "bytes {$offset}-{$end}/{$total}"])
                ->withBody($body, 'application/octet-stream')
                ->put($uri));

            $outcome = $response === null ? null : $this->interpret($response);
            if (isset($outcome['file']) || isset($outcome['expired'])) {
                return $outcome;
            }
            if (isset($outcome['offset']) && $outcome['offset'] > $offset) {
                $offset = $outcome['offset'];
                $failures = 0;

                continue;
            }
            if ($outcome === null && $response !== null && ! $this->transient($response)) {
                throw $this->failure($response, 'transfer');
            }

            // Throttled, failing, unreachable or not advancing: back off, then resume from what was acknowledged.
            if (++$failures > self::MAX_RETRIES) {
                throw new StorageUnavailable(self::OUTAGE);
            }
            $this->backoff($failures);
            $status = $this->sessionStatus($uri, $total);
            if (isset($status['file']) || isset($status['expired'])) {
                return $status;
            }
            $offset = $status['offset'];
        }
    }

    /** @return array{file?:array<string,mixed>, offset?:int, expired?:bool} */
    private function sessionStatus(string $uri, int $total): array
    {
        $response = $this->call(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Range' => "bytes */{$total}", 'Content-Length' => '0'])
            ->withBody('', 'application/octet-stream')
            ->put($uri));

        return $this->interpret($response) ?? throw $this->failure($response, 'transfer');
    }

    /** @return array{file?:array<string,mixed>, offset?:int, expired?:bool}|null */
    private function interpret(Response $response): ?array
    {
        return match ($response->status()) {
            200, 201 => ['file' => (array) $response->json()],
            308 => ['offset' => preg_match('/bytes=0-(\d+)/', (string) $response->header('Range'), $m) ? (int) $m[1] + 1 : 0],
            404, 410 => ['expired' => true],
            default => null,
        };
    }

    /** Validate what the provider stored before it is reported as the asset's object. */
    private function finish(MediaAsset $media, array $file, string $driveId, int $total, TransferJournal $journal): StoredObject
    {
        $id = (string) ($file['id'] ?? '');
        if (! $this->validId($id)) {
            throw new TransferFailed('Storage did not return a valid file reference.');
        }
        $metadata = $this->metadata($id);
        if ($metadata === null || ! $this->matches($media, $metadata, $driveId, $total)) {
            if ($metadata !== null) {
                $this->queueOrphan($media, $driveId, $id);
            }
            $journal->clear();
            throw new TransferFailed('The stored file could not be verified against the uploaded bytes.');
        }
        $journal->clear();

        return $this->stored($metadata, $driveId);
    }

    /**
     * Look for files already created for this logical asset. One verified file is selected (the oldest,
     * so repeated runs agree); every other copy is queued for orphan cleanup.
     */
    private function reconcile(MediaAsset $media, string $driveId, int $total): ?StoredObject
    {
        $files = $this->filesOf($media->id, $driveId);
        $verified = array_values(array_filter($files, fn (array $file) => $this->matches($media, $file, $driveId, $total)));
        usort($verified, static fn (array $a, array $b) => [$a['createdTime'] ?? '', $a['id']] <=> [$b['createdTime'] ?? '', $b['id']]);
        $selected = $verified[0] ?? null;

        foreach ($files as $file) {
            if (($selected === null || $file['id'] !== $selected['id']) && $this->validId((string) ($file['id'] ?? ''))) {
                $this->queueOrphan($media, $driveId, $file['id']);
            }
        }

        return $selected === null ? null : $this->stored($selected, $driveId);
    }

    private function queueOrphan(MediaAsset $media, string $driveId, string $fileId): void
    {
        Outbox::emit('media.cleanup-orphan', ['mediaId' => $media->id, 'driveId' => $driveId, 'fileId' => $fileId], $media->organization_id);
    }

    /** @param  array<string,mixed>  $file */
    private function matches(MediaAsset $media, array $file, string $driveId, int $total): bool
    {
        return $this->validId((string) ($file['id'] ?? ''))
            && isset($file['size']) && (int) $file['size'] === $total
            && empty($file['trashed'])
            && ($file['appProperties']['logicalAssetId'] ?? null) === $media->id
            && (! isset($file['driveId']) || $file['driveId'] === $this->root($driveId)['drive'])
            && (empty($file['sha256Checksum']) || $media->sha256 === null || hash_equals(strtolower($media->sha256), strtolower((string) $file['sha256Checksum'])));
    }

    /** @param  array<string,mixed>  $file */
    private function stored(array $file, string $driveId): StoredObject
    {
        return new StoredObject($driveId, (string) $file['id'], $file['parents'][0] ?? null, (int) ($file['size'] ?? 0), $file['sha256Checksum'] ?? null);
    }

    /* ------------------------------------------------------------------ read, stat, delete */

    public function open(MediaAsset $media, int $offset = 0, ?int $length = null): iterable
    {
        $fileId = $this->referenceOf($media);
        $ranged = $offset > 0 || $length !== null;
        $headers = $ranged ? ['Range' => 'bytes='.$offset.'-'.($length === null ? '' : (string) ($offset + $length - 1))] : [];

        $response = $this->call(fn (PendingRequest $http) => $http
            ->withHeaders($headers)
            ->withOptions(['stream' => true, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']]])
            ->get(self::API.'/files/'.$fileId, ['alt' => 'media', 'supportsAllDrives' => 'true']));

        if ($response->status() === 404) {
            throw new StorageObjectMissing('The stored file is missing.');
        }
        if (! in_array($response->status(), [200, 206], true)) {
            throw $this->failure($response, 'download');
        }

        $body = $response->toPsrResponse()->getBody();
        // A provider that ignored the Range header sent the whole file: cut the requested window here.
        $skip = $ranged && $response->status() === 200 ? $offset : 0;

        return (static function () use ($body, $skip, $length) {
            $remaining = $length;
            while (! $body->eof() && ($remaining === null || $remaining > 0)) {
                $block = $body->read(self::BLOCK);
                if ($block === '') {
                    break;
                }
                if ($skip > 0) {
                    $drop = min($skip, strlen($block));
                    $skip -= $drop;
                    $block = substr($block, $drop);
                    if ($block === '') {
                        continue;
                    }
                }
                if ($remaining !== null) {
                    $block = substr($block, 0, $remaining);
                    $remaining -= strlen($block);
                }
                yield $block;
            }
        })();
    }

    public function stat(MediaAsset $media): ?StoredObject
    {
        $metadata = $this->metadata($this->referenceOf($media));

        return $metadata === null || ! empty($metadata['trashed']) ? null : $this->stored($metadata, (string) $media->drive_id);
    }

    public function delete(MediaAsset $media): void
    {
        $this->remove($this->referenceOf($media));
    }

    public function cleanupOrphans(MediaAsset $media): int
    {
        if (in_array($media->state, MediaAsset::PENDING_STATES, true)) {
            return 0; // a transfer may be in flight
        }
        $driveId = $this->driveFor(MediaLocation::for($media)->pool);
        $keep = $media->state === 'AVAILABLE' ? $media->file_id : null;
        $removed = 0;
        foreach ($this->filesOf($media->id, $driveId) as $file) {
            if ($file['id'] !== $keep && $this->validId((string) $file['id'])) {
                $this->remove($file['id']);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Delete one file, but only if it carries this asset's logical id and is not the selected copy.
     * Used by the orphan cleanup handler.
     */
    public function removeOrphan(MediaAsset $media, string $driveId, string $fileId): bool
    {
        if (! in_array($driveId, self::approvedDriveIds(), true) || ! $this->validId($fileId) || $media->file_id === $fileId) {
            return false;
        }
        $metadata = $this->metadata($fileId);
        if ($metadata === null) {
            return true; // already gone
        }
        if (($metadata['appProperties']['logicalAssetId'] ?? null) !== $media->id) {
            return false;
        }
        $this->remove($fileId);

        return true;
    }

    private function remove(string $fileId): void
    {
        $response = $this->call(fn (PendingRequest $http) => $http->delete(self::API.'/files/'.$fileId.'?supportsAllDrives=true'));
        if ($response->status() === 403) {
            // The uploader role may not delete permanently in a Shared Drive: move the file to the trash instead.
            $response = $this->call(fn (PendingRequest $http) => $http->patch(self::API.'/files/'.$fileId.'?supportsAllDrives=true', ['trashed' => true]));
        }
        if (! $response->successful() && $response->status() !== 404) {
            throw $this->failure($response, 'deletion');
        }
    }

    /** @return array<string,mixed>|null */
    private function metadata(string $fileId): ?array
    {
        $response = $this->call(fn (PendingRequest $http) => $http->get(self::API.'/files/'.$fileId, ['fields' => self::FIELDS, 'supportsAllDrives' => 'true']));
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw $this->failure($response, 'lookup');
        }

        return (array) $response->json();
    }

    /** @return list<array<string,mixed>> non-trashed files carrying the logical asset id */
    private function filesOf(string $mediaId, string $driveId): array
    {
        $scope = $this->scope($driveId);
        $response = $this->call(fn (PendingRequest $http) => $http->get(self::API.'/files', [
            'q' => "appProperties has { key='logicalAssetId' and value='".$this->escape($mediaId)."' } and trashed = false",
            ...$scope,
            'fields' => 'files('.self::FIELDS.')', 'pageSize' => 100,
        ]));
        if (! $response->successful()) {
            throw $this->failure($response, 'lookup');
        }

        return array_values(array_filter((array) $response->json('files', []), 'is_array'));
    }

    /* ------------------------------------------------------------------ folders */

    /**
     * Folder id for a hierarchy below the drive root, creating missing folders. Ids are cached; a stale
     * cache entry is rebuilt when the provider no longer knows the folder.
     *
     * @param  list<string>  $segments
     */
    private function resolveFolder(string $driveId, array $segments, bool $fresh = false): string
    {
        $parent = $driveId;
        $path = '';
        foreach ($segments as $segment) {
            $path .= '/'.$segment;
            $key = 'media:drive:folder:'.sha1($driveId.$path);
            $id = $fresh ? null : Cache::get($key);
            if (! is_string($id) || ! $this->validId($id)) {
                $id = $this->findFolder($driveId, $parent, $segment) ?? $this->createFolder($parent, $segment);
                Cache::forever($key, $id);
            }
            $parent = $id;
        }

        return $parent;
    }

    private function findFolder(string $driveId, string $parentId, string $name): ?string
    {
        $scope = $this->scope($driveId);
        $response = $this->call(fn (PendingRequest $http) => $http->get(self::API.'/files', [
            'q' => "'".$this->escape($parentId)."' in parents and name = '".$this->escape($name)."' and mimeType = '".self::FOLDER_MIME."' and trashed = false",
            ...$scope,
            'fields' => 'files(id,name)', 'orderBy' => 'createdTime', 'pageSize' => 10,
        ]));
        if (! $response->successful()) {
            throw $this->failure($response, 'folder lookup');
        }
        $id = $response->json('files.0.id');

        return is_string($id) && $this->validId($id) ? $id : null;
    }

    private function createFolder(string $parentId, string $name): string
    {
        $response = $this->call(fn (PendingRequest $http) => $http->post(self::API.'/files?supportsAllDrives=true&fields=id', [
            'name' => $name, 'mimeType' => self::FOLDER_MIME, 'parents' => [$parentId],
        ]));
        $id = $response->json('id');
        if (! $response->successful() || ! is_string($id) || ! $this->validId($id)) {
            throw $this->failure($response, 'folder creation');
        }

        return $id;
    }

    /* ------------------------------------------------------------------ plumbing */

    /**
     * The configured id is either a Shared Drive id or a folder inside one (a folder link pasted from
     * Drive). Returns the folder new hierarchies are created under and the Shared Drive that holds it
     * (null for a folder in someone's My Drive, where a service account cannot own files).
     *
     * @return array{root:string, drive:?string}
     */
    public function root(string $configuredId): array
    {
        $key = 'media:drive:root:'.sha1($configuredId);
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['root'])) {
            return $cached;
        }

        $response = $this->call(fn (PendingRequest $http) => $http->get(self::API.'/files/'.$configuredId, [
            'fields' => 'id,name,mimeType,driveId,trashed,capabilities(canAddChildren)', 'supportsAllDrives' => 'true',
        ]));
        if (in_array($response->status(), [403, 404], true) && preg_match('/^0A[A-Za-z0-9_-]{17}$/', $configuredId)) {
            // A Shared Drive id under the narrow drive.file scope, which cannot read the drive's root folder.
            $root = ['root' => $configuredId, 'drive' => $configuredId];
            Cache::put($key, $root, now()->addDay());

            return $root;
        }
        if ($response->status() === 404) {
            throw new StorageUnavailable('The configured Drive folder was not found. Share it (or its Shared Drive) with the service account as a Content manager.');
        }
        if (! $response->successful()) {
            throw $this->failure($response, 'folder lookup');
        }
        if ($response->json('mimeType') !== self::FOLDER_MIME || $response->json('trashed') === true) {
            throw new StorageUnavailable('The configured Drive id is not a folder or Shared Drive.');
        }
        $drive = $response->json('driveId');
        $root = ['root' => $configuredId, 'drive' => is_string($drive) && $this->validId($drive) ? $drive : null];
        Cache::put($key, $root, now()->addDay());

        return $root;
    }

    /** @return array<string,string> list parameters scoped to the drive that holds the configured root */
    private function scope(string $configuredId): array
    {
        $drive = $this->root($configuredId)['drive'];

        return $drive === null
            ? ['corpora' => 'user', 'includeItemsFromAllDrives' => 'true', 'supportsAllDrives' => 'true']
            : ['corpora' => 'drive', 'driveId' => $drive, 'includeItemsFromAllDrives' => 'true', 'supportsAllDrives' => 'true'];
    }

    /**
     * End-to-end check of the configured storage for operators: token, every configured root, and a
     * small file written, read back and removed in the project root.
     *
     * @return list<array{check:string, ok:bool, detail:string}>
     */
    public function selfTest(): array
    {
        $results = [];
        $add = function (string $check, bool $ok, string $detail) use (&$results): bool {
            $results[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];

            return $ok;
        };

        try {
            $this->account->token(true);
            $add('credentials', true, 'Service account '.$this->account->email().' signed in.');
        } catch (\Throwable $e) {
            $add('credentials', false, $e->getMessage());

            return $results;
        }

        $roots = array_filter([
            'project' => config('portal.storage.drive.project_drive_id'),
            'sensitive' => config('portal.storage.drive.sensitive_drive_id'),
            'hr' => config('portal.storage.drive.hr_drive_id'),
        ], static fn ($id) => is_string($id) && $id !== '');
        if ($roots === []) {
            $add('folders', false, 'DRIVE_PROJECT_MEDIA_ID is empty.');

            return $results;
        }
        foreach ($roots as $pool => $id) {
            try {
                Cache::forget('media:drive:root:'.sha1($id));
                $root = $this->root($id);
                $add("{$pool} folder", $root['drive'] !== null, $root['drive'] === null
                    ? 'Found, but it is in a My Drive: a service account cannot store files there. Use a Shared Drive (or a folder inside one).'
                    : 'Found inside Shared Drive '.$root['drive'].'.');
            } catch (\Throwable $e) {
                $add("{$pool} folder", false, $e->getMessage());
            }
        }

        $target = $this->driveFor(MediaLocation::PROJECT);
        $bytes = 'Legacy Pixels storage self-test '.now()->toIso8601String();
        try {
            $parent = $this->resolveFolder($target, ['_selftest']);
            $created = $this->call(fn (PendingRequest $http) => $http
                ->withBody(json_encode(['name' => 'selftest.txt', 'parents' => [$parent]]), 'application/json')
                ->post(self::API.'/files?supportsAllDrives=true&fields=id'));
            $fileId = $created->json('id');
            if (! $created->successful() || ! is_string($fileId)) {
                throw $this->failure($created, 'test file creation');
            }
            $upload = $this->call(fn (PendingRequest $http) => $http
                ->withBody($bytes, 'text/plain')
                ->patch(self::UPLOAD.'/files/'.$fileId.'?uploadType=media&supportsAllDrives=true'));
            if (! $upload->successful()) {
                $this->remove($fileId);
                throw $this->failure($upload, 'test upload');
            }
            $add('write', true, 'Uploaded a test file.');
            $read = $this->call(fn (PendingRequest $http) => $http->get(self::API.'/files/'.$fileId, ['alt' => 'media', 'supportsAllDrives' => 'true']));
            $add('read', $read->successful() && $read->body() === $bytes, $read->successful() ? 'Read the test file back.' : 'Download failed ('.$read->status().').');
            $this->remove($fileId);
            $add('delete', true, 'Removed the test file.');
        } catch (\Throwable $e) {
            $add('write', false, $e->getMessage());
        }

        return $results;
    }

    private function driveFor(string $pool): string
    {
        $id = match ($pool) {
            MediaLocation::PROJECT => config('portal.storage.drive.project_drive_id'),
            MediaLocation::HR => config('portal.storage.drive.hr_drive_id') ?: config('portal.storage.drive.sensitive_drive_id') ?: config('portal.storage.drive.project_drive_id'),
            default => config('portal.storage.drive.sensitive_drive_id') ?: config('portal.storage.drive.project_drive_id'),
        };
        if (! is_string($id) || ! $this->validId($id)) {
            throw new StorageUnavailable('Drive storage is not configured.');
        }

        return $id;
    }

    /** File id recorded for the asset, accepted only inside an approved Shared Drive. */
    private function referenceOf(MediaAsset $media): string
    {
        $fileId = (string) $media->file_id;
        if (! in_array($media->drive_id, self::approvedDriveIds(), true) || ! $this->validId($fileId)) {
            throw new StorageObjectMissing('The stored file is missing.');
        }

        return $fileId;
    }

    private function validId(string $id): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{6,128}$/', $id);
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    private function chunkBytes(): int
    {
        $configured = (int) config('portal.storage.drive.chunk_bytes', 8 * 1024 * 1024);

        return max(self::QUANTUM, intdiv($configured, self::QUANTUM) * self::QUANTUM);
    }

    private function client(): PendingRequest
    {
        return Http::withToken($this->account->token())
            ->acceptJson()->timeout(300)->connectTimeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    /** One request: null when the provider could not be reached. A rejected token is refreshed once. */
    private function attempt(callable $request): ?Response
    {
        try {
            $response = $request($this->client());
            if ($response->status() === 401) {
                $this->account->token(true);
                $response = $request($this->client());
            }

            return $response;
        } catch (ConnectionException) {
            return null;
        }
    }

    /** A request that is safe to repeat: transient failures are retried with exponential backoff and jitter. */
    private function call(callable $request): Response
    {
        for ($failures = 0; ; ) {
            $response = $this->attempt($request);
            if ($response !== null && ! $this->transient($response)) {
                return $response;
            }
            if (++$failures > self::MAX_RETRIES) {
                Log::warning('media.drive.unavailable', ['status' => $response?->status()]);
                throw new StorageUnavailable(self::OUTAGE);
            }
            $this->backoff($failures);
        }
    }

    private function transient(Response $response): bool
    {
        return in_array($response->status(), [408, 429, 500, 502, 503, 504], true)
            || ($response->status() === 403 && in_array($this->reason($response), ['rateLimitExceeded', 'userRateLimitExceeded'], true));
    }

    private function reason(Response $response): ?string
    {
        $reason = $response->json('error.errors.0.reason');

        return is_string($reason) ? $reason : null;
    }

    private function failure(?Response $response, string $what): \RuntimeException
    {
        $status = $response?->status();
        $reason = $response ? $this->reason($response) : null;
        Log::warning('media.drive.request_failed', ['operation' => $what, 'status' => $status, 'reason' => $reason]);

        if ($response === null || $this->transient($response)) {
            return new StorageUnavailable(self::OUTAGE);
        }
        if ($status === 403 && in_array($reason, ['storageQuotaExceeded', 'teamDriveFileLimitExceeded', 'quotaExceeded'], true)) {
            return new StorageUnavailable('The storage quota is exhausted. The file stays pending until space is available.');
        }
        if (in_array($status, [401, 403], true)) {
            return new StorageUnavailable('Storage credentials or permissions were not accepted. The file stays pending.');
        }

        return new TransferFailed("Storage rejected the {$what}.");
    }

    private function backoff(int $failures): void
    {
        Sleep::for(min(32000, 500 * (2 ** ($failures - 1))) + random_int(0, 500))->milliseconds();
    }
}
