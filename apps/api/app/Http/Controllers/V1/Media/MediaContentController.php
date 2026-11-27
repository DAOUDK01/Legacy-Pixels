<?php

namespace App\Http\Controllers\V1\Media;

use App\Domain\Media\Exceptions\DependencyUnavailable;
use App\Domain\Media\Exceptions\StorageObjectMissing;
use App\Domain\Media\MediaAccess;
use App\Domain\Media\Storage\StorageBrokers;
use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\MediaTicket;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /media/{id}/content (specification section 18).
 *
 * Without parameters it returns the asset's metadata and a short-lived download ticket. With
 * `?ticket=<token>` (bound to the signed-in user, single use) or `?download=1` the bytes are streamed
 * through the backend with Range support. Access is re-checked on every call, every access is audited,
 * and no provider link or public URL is ever produced.
 */
class MediaContentController extends Controller
{
    private const TICKET_SECONDS = 60;

    /** Types a browser may render inline; everything else is a forced download. */
    private const PREVIEWABLE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'];

    public function show(Request $request, string $id): Response
    {
        $media = MediaAccess::resolve($id);
        if ($media->state !== 'AVAILABLE') {
            Api::invalidTransition('This file is '.strtolower($media->state)." and can't be opened.");
        }

        $ticket = $request->query('ticket');
        if (is_string($ticket) && $ticket !== '') {
            $this->redeem($media, $ticket);

            return $this->stream($request, $media, 'ticket');
        }
        if ($request->boolean('download')) {
            return $this->stream($request, $media, 'session');
        }

        $token = 'dl_'.Str::random(40);
        $expiresAt = now()->addSeconds(self::TICKET_SECONDS);
        MediaTicket::query()->create([
            'media_id' => $media->id, 'user_id' => Ctx::userId(), 'token_hash' => hash('sha256', $token), 'expires_at' => $expiresAt,
        ]);
        Audit::log('media.access', 'MediaAsset', $media->id);

        return response()->json([
            'media' => $media->toApi(),
            'ticket' => $token,
            'expiresAt' => Api::ts($expiresAt),
            'disposition' => $this->previewable($media) ? 'inline-sandboxed' : 'attachment',
        ]);
    }

    /** A ticket is valid once, for the user it was issued to, for this asset, until it expires. */
    private function redeem(MediaAsset $media, string $token): void
    {
        $ticket = MediaTicket::query()->where('token_hash', hash('sha256', $token))->first();
        $valid = $ticket !== null
            && $ticket->media_id === $media->id
            && $ticket->user_id === Ctx::userId()
            && $ticket->used_at === null
            && $ticket->expires_at->isFuture()
            // Claim it atomically so two simultaneous requests cannot both use it.
            && MediaTicket::query()->whereKey($ticket->id)->whereNull('used_at')->update(['used_at' => now()]) === 1;

        if (! $valid) {
            Audit::denied('media.download', 'MediaAsset', $media->id, 'Invalid, expired or reused download ticket');
            Api::forbidden('This download ticket is invalid or has expired. Open the file again.');
        }
    }

    private function stream(Request $request, MediaAsset $media, string $via): Response
    {
        if ($media->drive_id === null || $media->drive_id === 'demo' || $media->file_id === null) {
            // Demonstration records carry metadata only.
            Api::notFound('File bytes unavailable.');
        }

        $size = (int) ($media->actual_size ?? $media->size_bytes);
        [$start, $end, $partial] = $this->range((string) $request->headers->get('Range', ''), $size);

        try {
            $blocks = StorageBrokers::for($media)->open($media, $start, $partial ? $end - $start + 1 : null);
        } catch (StorageObjectMissing) {
            $this->reportMissing($media);
            Api::notFound('File bytes unavailable.');
        } catch (DependencyUnavailable) {
            Api::unavailable('Storage is unavailable. Try again shortly.');
        }

        Audit::log('media.download', 'MediaAsset', $media->id, ['after' => ['via' => $via, 'from' => $start, 'to' => $end]]);

        $inline = $this->previewable($media) && $request->query('disposition') !== 'attachment';
        $headers = [
            'Content-Type' => $inline ? $media->mime_type : 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $this->safeName($media->name, false), $this->safeName($media->name, true)),
            'Content-Length' => (string) ($end - $start + 1),
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        if ($media->sha256) {
            $headers['ETag'] = '"'.$media->sha256.'"';
        }
        if ($partial) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(static function () use ($blocks) {
            foreach ($blocks as $block) {
                echo $block;
                flush();
            }
        }, $partial ? 206 : 200, $headers);
    }

    /**
     * Single byte range ("bytes=a-b", "bytes=a-", "bytes=-n"). Anything else is served in full.
     *
     * @return array{0:int, 1:int, 2:bool} first byte, last byte, partial
     */
    private function range(string $header, int $size): array
    {
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return [0, max(0, $size - 1), false];
        }
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
            $satisfiable = (int) $m[2] > 0 && $size > 0;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            $satisfiable = $start < $size && $start <= $end;
        }
        if (! $satisfiable) {
            Api::fail(416, 'VALIDATION_ERROR', 'The requested byte range cannot be satisfied.', ['headers' => ['Content-Range' => "bytes */{$size}"]]);
        }

        return [$start, $end, true];
    }

    private function previewable(MediaAsset $media): bool
    {
        return in_array($media->mime_type, self::PREVIEWABLE, true);
    }

    /** File name that is safe in a Content-Disposition header. */
    private function safeName(string $name, bool $ascii): string
    {
        $name = preg_replace('#[\\\\/\x00-\x1F\x7F"]+#', '_', $name) ?? 'download';
        if ($ascii) {
            $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', Str::ascii($name)) ?? 'download';
        }
        $name = trim($name, " .\t");

        return $name === '' ? 'download' : $name;
    }

    /**
     * The stored object is gone (for example deleted outside the portal). The record and any approval
     * that refers to it are kept; the loss is flagged on the asset, audited and raised to administrators once.
     */
    private function reportMissing(MediaAsset $media): void
    {
        $message = 'The stored file is missing from storage. An administrator has been notified.';
        if ($media->last_error === $message) {
            return;
        }
        $media->forceFill(['last_error' => $message])->save();
        Audit::log('media.missing', 'MediaAsset', $media->id, ['result' => 'FAILED', 'reason' => 'Stored object not found at the storage provider']);
        foreach (['OWNER', 'ADMIN'] as $role) {
            Notifier::role($role, 'SECURITY', 'Stored file missing', 'A stored media file could not be found in storage. Check the storage provider and the backup copy.', null, true);
        }
    }
}
