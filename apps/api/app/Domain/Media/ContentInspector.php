<?php

namespace App\Domain\Media;

/**
 * Verifies the real leading bytes of an upload (specification sections 7 and 25): executables, scripts,
 * active HTML and unapproved archives are refused whatever the file is called, and when the declared
 * MIME type or the extension names a format with a known signature, the bytes must carry that signature.
 * Unknown design-tool formats declared as generic binary are accepted; they are only ever downloaded.
 */
final class ContentInspector
{
    /** How many leading bytes are inspected. */
    public const HEAD_BYTES = 4096;

    /** Extension -> acceptable signature families. */
    private const EXTENSION_FAMILIES = [
        'png' => ['png'], 'jpg' => ['jpeg'], 'jpeg' => ['jpeg'], 'jpe' => ['jpeg'], 'jfif' => ['jpeg'],
        'gif' => ['gif'], 'webp' => ['webp'], 'bmp' => ['bmp'], 'tif' => ['tiff'], 'tiff' => ['tiff'],
        'psd' => ['psd'], 'psb' => ['psd'],
        'pdf' => ['pdf'], 'ai' => ['pdf', 'postscript'], 'eps' => ['postscript'], 'ps' => ['postscript'],
        'zip' => ['zip'], 'docx' => ['zip'], 'xlsx' => ['zip'], 'pptx' => ['zip'], 'odt' => ['zip'], 'ods' => ['zip'],
        'odp' => ['zip'], 'epub' => ['zip'],
        'mp4' => ['isobmff'], 'm4v' => ['isobmff'], 'mov' => ['isobmff'], 'm4a' => ['isobmff'],
        'avi' => ['avi'], 'wav' => ['wave'], 'mkv' => ['matroska'], 'webm' => ['matroska'],
        'mp3' => ['mp3'], 'ogg' => ['ogg'], 'flac' => ['flac'],
        'txt' => ['text'], 'csv' => ['text'], 'json' => ['text'], 'md' => ['text'], 'svg' => ['text'], 'xml' => ['text'],
        'srt' => ['text'], 'vtt' => ['text'],
    ];

    /** Declared MIME type -> acceptable signature families. */
    private const MIME_FAMILIES = [
        'image/png' => ['png'], 'image/jpeg' => ['jpeg'], 'image/pjpeg' => ['jpeg'], 'image/gif' => ['gif'],
        'image/webp' => ['webp'], 'image/bmp' => ['bmp'], 'image/tiff' => ['tiff'],
        'image/vnd.adobe.photoshop' => ['psd'], 'image/x-photoshop' => ['psd'], 'application/x-photoshop' => ['psd'],
        'application/pdf' => ['pdf'], 'application/postscript' => ['pdf', 'postscript'], 'application/illustrator' => ['pdf', 'postscript'],
        'application/zip' => ['zip'], 'application/x-zip-compressed' => ['zip'], 'application/x-zip' => ['zip'],
        'application/epub+zip' => ['zip'],
        'video/mp4' => ['isobmff'], 'video/quicktime' => ['isobmff'], 'video/x-m4v' => ['isobmff'], 'audio/mp4' => ['isobmff'],
        'audio/x-m4a' => ['isobmff'],
        'video/x-msvideo' => ['avi'], 'video/avi' => ['avi'], 'audio/wav' => ['wave'], 'audio/x-wav' => ['wave'], 'audio/wave' => ['wave'],
        'video/x-matroska' => ['matroska'], 'video/webm' => ['matroska'], 'audio/webm' => ['matroska'],
        'audio/mpeg' => ['mp3'], 'audio/ogg' => ['ogg'], 'video/ogg' => ['ogg'], 'application/ogg' => ['ogg'],
        'audio/flac' => ['flac'], 'audio/x-flac' => ['flac'],
        'application/json' => ['text'], 'application/xml' => ['text'], 'image/svg+xml' => ['text'],
    ];

    private const ZIP_MIME_PREFIXES = ['application/vnd.openxmlformats-officedocument.', 'application/vnd.oasis.opendocument.'];

    /**
     * Null when the bytes are acceptable for the declared name and type, otherwise the reason shown to
     * the uploader.
     */
    public static function refusal(string $head, string $name, string $declaredMime): ?string
    {
        $detected = self::detect($head);

        if (in_array($detected, ['executable', 'script', 'html'], true)) {
            return 'Executable or active content is not allowed, whatever the file is named.';
        }
        if ($detected === 'archive') {
            return 'This archive type is not approved. Use .zip for archives.';
        }

        $extension = UploadPolicy::extension($name);
        $byExtension = self::EXTENSION_FAMILIES[$extension] ?? null;
        if ($byExtension !== null && ! in_array($detected, $byExtension, true)) {
            return "The file content does not match its .{$extension} extension.";
        }

        $mime = UploadPolicy::normalizeMime($declaredMime);
        $byMime = self::familiesForMime($mime);
        if ($byMime !== null && ! in_array($detected, $byMime, true)) {
            return "The file content does not match its declared type ({$mime}).";
        }

        return null;
    }

    /** @return list<string>|null */
    private static function familiesForMime(string $mime): ?array
    {
        if (isset(self::MIME_FAMILIES[$mime])) {
            return self::MIME_FAMILIES[$mime];
        }
        foreach (self::ZIP_MIME_PREFIXES as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return ['zip'];
            }
        }

        return str_starts_with($mime, 'text/') ? ['text'] : null;
    }

    /** Signature family of the leading bytes, or null for an unrecognized binary format. */
    public static function detect(string $head): ?string
    {
        $starts = static fn (string $magic, int $at = 0): bool => substr($head, $at, strlen($magic)) === $magic;

        // Executables and installers.
        if ($starts('MZ') || $starts("\x7FELF") || $starts("\xCA\xFE\xBA\xBE")
            || $starts("\xFE\xED\xFA\xCE") || $starts("\xFE\xED\xFA\xCF") || $starts("\xCE\xFA\xED\xFE") || $starts("\xCF\xFA\xED\xFE")
            || $starts("\x4C\x00\x00\x00\x01\x14\x02\x00") || $starts("dex\n")) {
            return 'executable';
        }
        // Unapproved archive containers.
        if ($starts("Rar!\x1A\x07") || $starts("7z\xBC\xAF\x27\x1C") || $starts("\x1F\x8B") || $starts('BZh')
            || $starts("\xFD7zXZ\x00") || $starts('MSCF') || $starts('ustar', 257)) {
            return 'archive';
        }

        if ($starts("\x89PNG\r\n\x1A\n")) {
            return 'png';
        }
        if ($starts("\xFF\xD8\xFF")) {
            return 'jpeg';
        }
        if ($starts('GIF87a') || $starts('GIF89a')) {
            return 'gif';
        }
        if ($starts('RIFF')) {
            return match (substr($head, 8, 4)) {
                'WEBP' => 'webp', 'WAVE' => 'wave', 'AVI ' => 'avi', default => null,
            };
        }
        if (strpos(substr($head, 0, 1024), '%PDF-') !== false) {
            return 'pdf';
        }
        if ($starts('%!PS') || $starts("\xC5\xD0\xD3\xC6")) {
            return 'postscript';
        }
        if ($starts("PK\x03\x04") || $starts("PK\x05\x06") || $starts("PK\x07\x08")) {
            return 'zip';
        }
        if (in_array(substr($head, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip', 'pnot'], true)) {
            return 'isobmff';
        }
        if ($starts('8BPS')) {
            return 'psd';
        }
        if ($starts("II*\x00") || $starts("MM\x00*")) {
            return 'tiff';
        }
        if ($starts("\x1A\x45\xDF\xA3")) {
            return 'matroska';
        }
        if ($starts('OggS')) {
            return 'ogg';
        }
        if ($starts('fLaC')) {
            return 'flac';
        }
        if ($starts('ID3') || (strlen($head) > 1 && $head[0] === "\xFF" && in_array($head[1], ["\xFB", "\xFA", "\xF3", "\xF2", "\xE3", "\xE2"], true))) {
            return 'mp3';
        }
        if ($starts('BM') && strlen($head) >= 14 && substr($head, 6, 4) === "\x00\x00\x00\x00") {
            return 'bmp';
        }

        return self::detectText($head);
    }

    private static function detectText(string $head): ?string
    {
        if ($head === '') {
            return null;
        }
        // UTF-16 text is identified by its byte order mark; everything else must be NUL-free.
        $utf16 = str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF");
        if (! $utf16 && str_contains($head, "\x00")) {
            return null;
        }
        $text = $utf16
            ? (string) @mb_convert_encoding(substr($head, 2), 'UTF-8', str_starts_with($head, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE')
            : $head;
        $text = ltrim(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text);

        if (str_starts_with($text, '#!') || stripos($text, '<?php') === 0) {
            return 'script';
        }
        foreach (['<!doctype html', '<html', '<head', '<body', '<script', '<iframe'] as $marker) {
            if (stripos($text, $marker) === 0) {
                return 'html';
            }
        }

        return 'text';
    }
}
