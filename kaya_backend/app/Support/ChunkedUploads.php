<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/*
    A file sent in pieces, put back together.

    The web server in front of KAYA refuses any request over 1 MB, and it is
    not ours to change. So the app sends a large file in pieces under that,
    then sends the form itself with "chunked:<id>" where the file would be.
    AssembleChunkedFiles turns that back into the uploaded file, so the
    endpoint reads it exactly as it always did.

    Pieces live under storage/app/chunks/<user>/<id>/ and are removed once
    used, or after a day if never used.
*/
final class ChunkedUploads
{
    /** Pieces per file; at the app's piece size, enough for the largest upload KAYA takes. */
    public const MAX_PARTS = 200;

    /** No file put together is larger than this, whatever the pieces say. */
    public const MAX_BYTES = 60 * 1024 * 1024;

    public const PREFIX = 'chunked:';

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{16,64}$/', $id);
    }

    public static function dir(int $userId, string $id): string
    {
        return storage_path("app/chunks/{$userId}/{$id}");
    }

    /** Keeps one piece, and what the whole file is called. */
    public static function store(int $userId, string $id, int $index, int $total, string $name, string $type, UploadedFile $part): void
    {
        $dir = self::dir($userId, $id);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $part->move($dir, "{$index}.part");
        file_put_contents("{$dir}/meta.json", json_encode(['total' => $total, 'name' => $name, 'type' => $type]));

        self::forgetOld($userId);
    }

    /**
     * The whole file, or null when a piece is missing or it is too large.
     */
    public static function assemble(int $userId, string $id): ?UploadedFile
    {
        $dir = self::dir($userId, $id);
        $meta = is_file("{$dir}/meta.json") ? json_decode((string) file_get_contents("{$dir}/meta.json"), true) : null;
        $total = (int) ($meta['total'] ?? 0);

        if ($total < 1 || $total > self::MAX_PARTS) {
            return null;
        }

        $size = 0;
        for ($i = 0; $i < $total; $i++) {
            if (! is_file("{$dir}/{$i}.part")) {
                return null;
            }
            $size += filesize("{$dir}/{$i}.part");
        }
        if ($size > self::MAX_BYTES) {
            self::remove($dir);

            return null;
        }

        $whole = tempnam(sys_get_temp_dir(), 'kaya-upload-');
        $out = fopen($whole, 'wb');
        for ($i = 0; $i < $total; $i++) {
            $in = fopen("{$dir}/{$i}.part", 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        self::remove($dir);

        // The copy in temp goes when the request ends.
        app()->terminating(fn () => @unlink($whole));

        $name = basename((string) ($meta['name'] ?? 'upload')) ?: 'upload';
        $type = (string) ($meta['type'] ?? '') ?: 'application/octet-stream';

        // test: true - it did not arrive as a PHP upload, but it is one.
        return new UploadedFile($whole, $name, $type, null, true);
    }

    private static function remove(string $dir): void
    {
        foreach (glob("{$dir}/*") ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Pieces never used, a day on. */
    private static function forgetOld(int $userId): void
    {
        foreach (glob(storage_path("app/chunks/{$userId}/*"), GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - 86400) {
                self::remove($dir);
            }
        }
    }
}
