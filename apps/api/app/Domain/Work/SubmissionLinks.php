<?php

namespace App\Domain\Work;

use App\Support\Api;
use Illuminate\Support\Str;

/**
 * Links attached to a submission draft (a Figma file, a cloud folder, a live preview...). Only
 * absolute http(s) URLs with a host are accepted; anything else (javascript:, data:, file:, a bare
 * word) is refused so a reviewer clicking a link can never run code in the portal.
 */
final class SubmissionLinks
{
    public const MAX = 50;

    /**
     * @param  array<int,mixed>  $input  list of {url, label?, id?}
     * @return list<array{id:string, url:string, label?:string}>
     */
    public static function normalize(array $input): array
    {
        $links = [];
        $errors = [];
        $seen = [];
        foreach (array_values($input) as $i => $row) {
            $url = trim((string) (is_array($row) ? ($row['url'] ?? '') : ''));
            $label = trim((string) (is_array($row) ? ($row['label'] ?? '') : ''));
            if (! self::valid($url)) {
                $errors["links.$i.url"] = 'Enter a full link starting with https:// or http://.';

                continue;
            }
            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $id = is_array($row) && is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : (string) Str::uuid();
            $links[] = array_filter(['id' => $id, 'url' => $url, 'label' => mb_substr($label, 0, 200)], static fn ($v) => $v !== '');
        }
        if ($errors) {
            Api::validation($errors + ['links' => 'Enter a full link starting with https:// or http://.'], 'One of the links is not a valid web address.');
        }
        if (count($links) > self::MAX) {
            Api::validation(['links' => 'Up to '.self::MAX.' links per version.']);
        }

        return $links;
    }

    public static function valid(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }
        $host = $parts['host'] ?? '';

        return $host !== '' && isset($parts['user']) === false && preg_match('/^[a-z0-9.\-\[\]:]+$/i', $host) === 1 && str_contains($host, '.');
    }
}
