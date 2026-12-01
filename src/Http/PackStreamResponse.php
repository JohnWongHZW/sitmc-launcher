<?php

namespace SITMinecraft\Launcher\Http;

use Illuminate\Http\Response;

/**
 * Streams a stored pack to the launcher without reading it into memory, with
 * RFC 9110 single-range (`Range: bytes=...`) support for resumable downloads.
 *
 * Blessing Skin runs a global middleware that calls `cookie()` on every
 * response, and only Laravel's own response classes offer that method, so the
 * controller cannot return a plain Symfony `StreamedResponse`. This subclass
 * keeps the Laravel response contract and sends the file in chunks, which is
 * what makes multi-hundred-megabyte packs safe to serve from PHP.
 */
final class PackStreamResponse extends Response
{
    private const CHUNK_SIZE = 262144;

    private string $path;

    private int $offset = 0;

    private int $length = 0;

    public function __construct(string $path, string $downloadName, ?string $rangeHeader = null)
    {
        $this->path = $path;
        $totalSize = max(0, (int) filesize($path));
        $headers = [
            'Content-Type' => 'application/zip',
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'attachment; filename="'.addslashes($downloadName).'"',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $parsed = self::parseRange($rangeHeader, $totalSize);

        if ($parsed['status'] === 416) {
            $this->offset = 0;
            $this->length = 0;
            parent::__construct('', 416, [
                'Accept-Ranges' => 'bytes',
                'Content-Range' => "bytes */{$totalSize}",
            ]);

            return;
        }

        if ($parsed['status'] === 206) {
            $this->offset = $parsed['start'];
            $this->length = $parsed['end'] - $parsed['start'] + 1;
            $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $parsed['start'], $parsed['end'], $totalSize);
            $headers['Content-Length'] = (string) $this->length;
            parent::__construct('', 206, $headers);

            return;
        }

        $this->offset = 0;
        $this->length = $totalSize;
        $headers['Content-Length'] = (string) $totalSize;
        parent::__construct('', 200, $headers);
    }

    /**
     * Parses a single HTTP `Range: bytes=...` header against a file of `$totalSize`
     * bytes. Multi-range requests fall back to `200` (full response), matching
     * RFC 9110 §14.2.
     *
     * @return array{status: 200|206|416, start: int, end: int}
     */
    public static function parseRange(?string $rangeHeader, int $totalSize): array
    {
        $full = ['status' => 200, 'start' => 0, 'end' => max(0, $totalSize - 1)];
        $header = trim((string) $rangeHeader);

        if ($header === '' || stripos($header, 'bytes=') !== 0) {
            return $full;
        }

        $spec = trim(substr($header, 6));
        if ($spec === '' || str_contains($spec, ',')) {
            return $full;
        }

        if ($totalSize <= 0) {
            return ['status' => 416, 'start' => 0, 'end' => 0];
        }

        if (preg_match('/^(\d*)-(\d*)$/', $spec, $matches) !== 1) {
            return ['status' => 416, 'start' => 0, 'end' => 0];
        }

        [$_, $startRaw, $endRaw] = $matches;
        if ($startRaw === '' && $endRaw === '') {
            return ['status' => 416, 'start' => 0, 'end' => 0];
        }

        if ($startRaw === '') {
            $suffix = (int) $endRaw;
            if ($suffix <= 0) {
                return ['status' => 416, 'start' => 0, 'end' => 0];
            }

            $start = max(0, $totalSize - $suffix);
            $end = $totalSize - 1;

            return ['status' => 206, 'start' => $start, 'end' => $end];
        }

        $start = (int) $startRaw;
        $end = $endRaw === '' ? $totalSize - 1 : min($totalSize - 1, (int) $endRaw);

        if ($start >= $totalSize || $start > $end) {
            return ['status' => 416, 'start' => 0, 'end' => 0];
        }

        return ['status' => 206, 'start' => $start, 'end' => $end];
    }

    public function sendContent(): static
    {
        if ($this->length <= 0) {
            return $this;
        }

        $handle = fopen($this->path, 'rb');

        if ($handle === false) {
            return $this;
        }

        try {
            if ($this->offset > 0 && fseek($handle, $this->offset) !== 0) {
                return $this;
            }

            $remaining = $this->length;

            while ($remaining > 0 && ! feof($handle)) {
                $chunk = fread($handle, min(self::CHUNK_SIZE, $remaining));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                echo $chunk;
                $remaining -= strlen($chunk);

                if (ob_get_level() === 0) {
                    flush();
                }
            }
        } finally {
            fclose($handle);
        }

        return $this;
    }
}
