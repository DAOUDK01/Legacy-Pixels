<?php

namespace Tests\Feature\Media;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * In-memory stand-in for the Google OAuth token endpoint and the Drive v3 API, used through Http::fake.
 * It keeps resumable sessions and files so tests can check the stored bytes, and can be scripted to
 * throttle, fail, acknowledge partially or expire a session.
 */
final class FakeDrive
{
    /** @var array<string,array{name:string,parent:string}> */
    public array $folders = [];

    /** @var array<string,array<string,mixed>> file id => metadata + 'bytes' */
    public array $files = [];

    /** @var array<string,array<string,mixed>> upload id => session */
    public array $sessions = [];

    /** @var list<array{method:string,url:string,headers:array,body:string}> */
    public array $log = [];

    /** @var list<int> statuses returned for the next data chunks instead of storing them */
    public array $failChunks = [];

    /** Store only this many bytes of the next data chunk, then answer 503. */
    public ?int $partialThenFail = null;

    /** Acknowledge at most this many bytes of every data chunk (308 with a shorter Range). */
    public ?int $ackLimit = null;

    /** Expire the current session when this many data chunks have been stored. */
    public ?int $expireAfterChunks = null;

    /** Store a truncated file when the next upload completes. */
    public bool $corruptNext = false;

    /** @var list<int> statuses for the next requests of any kind (after the token) */
    public array $failNext = [];

    public ?array $failBody = null;

    public int $tokens = 0;

    public ?string $lastAssertion = null;

    public bool $rejectFirstToken = false;

    private int $sequence = 0;

    public static function install(): self
    {
        $drive = new self;
        Http::fake(fn (Request $request) => $drive->handle($request));

        return $drive;
    }

    public function handle(Request $request)
    {
        $url = $request->url();
        $method = $request->method();
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->log[] = ['method' => $method, 'url' => $url, 'headers' => $request->headers(), 'body' => $request->body()];

        if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
            parse_str($request->body(), $form);
            $this->lastAssertion = $form['assertion'] ?? null;
            $this->tokens++;

            return Http::response(['access_token' => 'token-'.$this->tokens, 'expires_in' => 3600, 'token_type' => 'Bearer']);
        }
        if (! str_starts_with($url, 'https://www.googleapis.com/')) {
            return Http::response('unexpected host', 599);
        }
        if ($this->rejectFirstToken && $request->header('Authorization')[0] === 'Bearer token-1') {
            return Http::response(['error' => ['code' => 401]], 401);
        }
        if ($this->failNext !== []) {
            return Http::response($this->failBody ?? ['error' => ['code' => $this->failNext[0]]], array_shift($this->failNext));
        }

        if ($method === 'PATCH' && ($query['uploadType'] ?? null) === 'media' && isset($this->files[basename($path)])) {
            $id = basename($path);
            $this->files[$id]['bytes'] = $request->body();
            $this->files[$id]['size'] = (string) strlen($request->body());

            return Http::response($this->public($this->files[$id]));
        }
        if (str_starts_with($path, '/upload/drive/v3/files')) {
            return isset($query['upload_id']) ? $this->sessionRequest($request, $query['upload_id']) : $this->startSession($request, $query);
        }
        if ($path === '/drive/v3/files') {
            if ($method === 'POST' && ($request->data()['mimeType'] ?? null) !== 'application/vnd.google-apps.folder') {
                return Http::response(['id' => $this->addFile($request->data(), '')]);
            }

            return $method === 'POST' ? $this->createFolder($request) : $this->list((string) ($query['q'] ?? ''));
        }
        $id = basename($path);
        $file = $this->files[$id] ?? null;
        if ($file === null && $method === 'GET' && ($query['alt'] ?? null) !== 'media' && $this->isFolder($id)) {
            $drive = $this->driveOf($id);

            return Http::response(array_filter(['id' => $id, 'name' => $this->folders[$id]['name'] ?? $id, 'mimeType' => 'application/vnd.google-apps.folder',
                'driveId' => str_starts_with($drive, '0A') ? $drive : null, 'trashed' => false], static fn ($v) => $v !== null));
        }
        if ($file === null) {
            return Http::response(['error' => ['code' => 404]], 404);
        }
        if ($method === 'DELETE') {
            unset($this->files[$id]);

            return Http::response('', 204);
        }
        if ($method === 'PATCH') {
            $this->files[$id]['trashed'] = (bool) ($request->data()['trashed'] ?? false);

            return Http::response($this->public($this->files[$id]));
        }
        if (($query['alt'] ?? null) === 'media') {
            $range = $request->header('Range')[0] ?? null;
            if ($range !== null && preg_match('/bytes=(\d+)-(\d*)/', $range, $m)) {
                $end = $m[2] === '' ? strlen($file['bytes']) - 1 : (int) $m[2];

                return Http::response(substr($file['bytes'], (int) $m[1], $end - (int) $m[1] + 1), 206);
            }

            return Http::response($file['bytes'], 200);
        }

        return Http::response($this->public($file));
    }

    private function startSession(Request $request, array $query)
    {
        if (($query['uploadType'] ?? '') !== 'resumable' || ($query['supportsAllDrives'] ?? '') !== 'true') {
            return Http::response(['error' => 'bad upload request'], 400);
        }
        $meta = $request->data();
        $parent = $meta['parents'][0] ?? '';
        if (! isset($this->folders[$parent])) {
            return Http::response(['error' => ['code' => 404]], 404);
        }
        $id = 's'.(++$this->sequence);
        $this->sessions[$id] = ['meta' => $meta, 'bytes' => '', 'chunks' => 0, 'expired' => false, 'fileId' => null,
            'total' => (int) ($request->header('X-Upload-Content-Length')[0] ?? 0)];

        return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id='.$id]);
    }

    private function sessionRequest(Request $request, string $id)
    {
        $session = &$this->sessions[$id];
        if ($session === null || $session['expired']) {
            return Http::response('', 404);
        }
        $range = $request->header('Content-Range')[0] ?? '';

        if (str_starts_with($range, 'bytes */')) {
            return $session['fileId'] !== null ? Http::response($this->public($this->files[$session['fileId']])) : $this->incomplete($session);
        }
        if (! preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', $range, $m)) {
            return Http::response('', 400);
        }
        if ($this->failChunks !== []) {
            return Http::response(['error' => ['code' => $this->failChunks[0]]], array_shift($this->failChunks));
        }
        [$start, $end, $total] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $body = $request->body();
        if ($start !== strlen($session['bytes']) || strlen($body) !== $end - $start + 1) {
            return Http::response('', 400);
        }
        if ($this->partialThenFail !== null) {
            $session['bytes'] .= substr($body, 0, $this->partialThenFail);
            $this->partialThenFail = null;

            return Http::response('', 503);
        }
        $session['bytes'] .= $this->ackLimit !== null && $end + 1 < $total ? substr($body, 0, $this->ackLimit) : $body;
        $session['chunks']++;
        if ($this->expireAfterChunks !== null && $session['chunks'] >= $this->expireAfterChunks) {
            $this->expireAfterChunks = null;
            $session['expired'] = true;

            return Http::response('', 404);
        }
        if (strlen($session['bytes']) < $total) {
            return $this->incomplete($session);
        }
        $fileId = $this->addFile($session['meta'], $this->corruptNext ? substr($session['bytes'], 0, -5) : $session['bytes']);
        $this->corruptNext = false;
        $session['fileId'] = $fileId;

        return Http::response($this->public($this->files[$fileId]));
    }

    private function incomplete(array $session)
    {
        $received = strlen($session['bytes']);

        return Http::response('', 308, $received > 0 ? ['Range' => 'bytes=0-'.($received - 1)] : []);
    }

    /** Add a file directly (for example a copy left by an earlier attempt). */
    public function addFile(array $meta, string $bytes): string
    {
        $id = 'file_'.str_pad((string) (++$this->sequence), 6, '0', STR_PAD_LEFT);
        $parent = $meta['parents'][0] ?? '';
        $this->files[$id] = [
            'id' => $id, 'name' => $meta['name'] ?? 'x', 'mimeType' => $meta['mimeType'] ?? 'application/octet-stream',
            'size' => (string) strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes), 'parents' => [$parent],
            'driveId' => $this->driveOf($parent), 'trashed' => false, 'appProperties' => $meta['appProperties'] ?? [],
            'createdTime' => gmdate('Y-m-d\TH:i:s', 1_800_000_000 + $this->sequence).'.000Z', 'bytes' => $bytes,
        ];

        return $id;
    }

    /** A created folder, or a Shared Drive root (ids starting with "0A", as Google issues them). */
    private function isFolder(string $id): bool
    {
        return isset($this->folders[$id]) || str_starts_with($id, '0A');
    }

    private function driveOf(string $folder): string
    {
        while (isset($this->folders[$folder])) {
            $folder = $this->folders[$folder]['parent'];
        }

        return $folder;
    }

    private function createFolder(Request $request)
    {
        $data = $request->data();
        $id = 'folder_'.str_pad((string) (++$this->sequence), 4, '0', STR_PAD_LEFT);
        $this->folders[$id] = ['name' => $data['name'], 'parent' => $data['parents'][0]];

        return Http::response(['id' => $id]);
    }

    private function list(string $q)
    {
        if (preg_match("/key='logicalAssetId' and value='([^']+)'/", $q, $m)) {
            $found = array_filter($this->files, fn ($f) => ! $f['trashed'] && ($f['appProperties']['logicalAssetId'] ?? null) === $m[1]);

            return Http::response(['files' => array_values(array_map(fn ($f) => $this->public($f), $found))]);
        }
        if (preg_match("/^'([^']+)' in parents and name = '([^']+)'/", $q, $m)) {
            $out = [];
            foreach ($this->folders as $id => $folder) {
                if ($folder['parent'] === $m[1] && $folder['name'] === $m[2]) {
                    $out[] = ['id' => $id, 'name' => $folder['name']];
                }
            }

            return Http::response(['files' => $out]);
        }

        return Http::response(['files' => []]);
    }

    private function public(array $file): array
    {
        unset($file['bytes']);

        return $file;
    }

    /** Folder path ("a/b/c") of a folder id, below its drive. */
    public function pathOf(string $folder): string
    {
        $names = [];
        while (isset($this->folders[$folder])) {
            array_unshift($names, $this->folders[$folder]['name']);
            $folder = $this->folders[$folder]['parent'];
        }

        return implode('/', $names);
    }

    /** @return list<array{method:string,url:string,headers:array,body:string}> */
    public function requests(string $method, string $urlContains): array
    {
        return array_values(array_filter($this->log, fn ($r) => $r['method'] === $method && str_contains($r['url'], $urlContains)));
    }

    /** Data chunks sent to resumable sessions (status queries excluded). */
    public function dataChunks(): array
    {
        return array_values(array_filter($this->requests('PUT', 'upload_id='), fn ($r) => ! str_starts_with($r['headers']['Content-Range'][0] ?? '', 'bytes */')));
    }

    public function statusQueries(): array
    {
        return array_values(array_filter($this->requests('PUT', 'upload_id='), fn ($r) => str_starts_with($r['headers']['Content-Range'][0] ?? '', 'bytes */')));
    }
}
