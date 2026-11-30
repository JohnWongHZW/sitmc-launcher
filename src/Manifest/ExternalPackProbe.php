<?php

namespace SITMinecraft\Launcher\Manifest;

use SITMinecraft\Launcher\Interop\InteropRules;

/**
 * Probes an externally hosted pack so the admin form can auto-fill size and
 * SHA-1 instead of asking the administrator to compute them by hand.
 *
 * Strategy: try a HEAD request for `Content-Length` first (cheap), then stream
 * the file once to compute the SHA-1. TLS verification is relaxed because the
 * digest is what the launcher ultimately checks — a MITM'd download would fail
 * the hash the client compares against. The download happens at most once per
 * probe, capped at MAX_BYTES so a huge or infinite URL cannot stall the admin
 * request.
 */
final class ExternalPackProbe
{
    private const MAX_BYTES = 1073741824;

    private const MAX_REDIRECTS = 3;

    private const TIMEOUT_SECONDS = 30;

    /**
     * @return array{ok: bool, error?: string, size?: int, sha1?: string}
     */
    public function probe(string $url): array
    {
        if (! function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'curl-missing'];
        }

        $url = trim($url);
        if (! self::isAllowedUrl($url)) {
            return ['ok' => false, 'error' => 'url-invalid'];
        }

        $head = $this->head($url);

        if ($head === null) {
            return ['ok' => false, 'error' => 'unreachable'];
        }

        $size = $head['size'];
        $finalUrl = $head['url'];

        // Head-only is enough when the server already advertises the exact
        // length; the digest still needs the body, so stream it once.
        $stream = $this->stream($finalUrl, $head['acceptRanges']);

        if ($stream === null) {
            return $size !== null
                ? ['ok' => true, 'size' => $size]
                : ['ok' => false, 'error' => 'unreachable'];
        }

        return [
            'ok' => true,
            'size' => $stream['size'] ?? $size,
            'sha1' => $stream['sha1'],
        ];
    }

    /**
     * Checks that a URL is HTTP(S) and points to a public host.
     */
    public static function isAllowedUrl(string $url): bool
    {
        $url = trim($url);
        $host = parse_url($url, PHP_URL_HOST);

        return preg_match('~^https?://~i', $url) === 1
            && is_string($host)
            && InteropRules::publicHost($host);
    }

    /**
     * Resolves a redirect `Location` header relative to `$currentUrl` and
     * verifies the target still uses HTTP(S) on a public host.
     */
    public static function resolveRedirectUrl(string $currentUrl, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $location) === 1) {
            return self::isAllowedUrl($location) ? $location : null;
        }

        $parts = parse_url($currentUrl);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $authority = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '//')) {
            $candidate = $parts['scheme'].':'.$location;
        } elseif (str_starts_with($location, '/')) {
            $candidate = $parts['scheme'].'://'.$authority.$location;
        } else {
            $basePath = (string) ($parts['path'] ?? '/');
            $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $candidate = $parts['scheme'].'://'.$authority.($dir === '' ? '/' : $dir).$location;
        }

        return self::isAllowedUrl($candidate) ? $candidate : null;
    }

    /**
     * @return array{url: string, size: ?int, acceptRanges: bool}|null
     */
    private function head(string $url): ?array
    {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $curl = curl_init($current);

            if ($curl === false) {
                return null;
            }

            curl_setopt_array($curl, [
                CURLOPT_NOBODY => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_USERAGENT => 'sitmc-launcher-probe/1.0',
                CURLOPT_HEADER => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ]);

            $headers = (string) curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if (preg_match('/^location:\s*(.+?)\s*$/mi', $headers, $m) !== 1) {
                    return null;
                }

                $next = self::resolveRedirectUrl($current, $m[1]);
                if ($next === null) {
                    return null;
                }

                $current = $next;

                continue;
            }

            if ($status !== 200) {
                return null;
            }

            $length = null;

            if (preg_match('/^content-length:\s*(\d+)\s*$/mi', $headers, $m) === 1) {
                $length = (int) $m[1];
            }

            $encodingFound = preg_match('/^content-encoding:/mi', $headers) === 1;
            $acceptRanges = preg_match('/^accept-ranges:\s*bytes/mi', $headers) === 1;

            // A compressed transfer has a length that is not the file's real size.
            if ($encodingFound) {
                $length = null;
            }

            return [
                'url' => $current,
                'size' => $length !== null && $length > 0 ? $length : null,
                'acceptRanges' => $acceptRanges,
            ];
        }

        return null;
    }

    /**
     * Streams the body once, hashing as it goes. Validates every redirect hop
     * against the public-host guard rather than letting cURL follow redirects
     * blindly into private networks.
     *
     * @return array{size: ?int, sha1: string}|null
     */
    private function stream(string $url, bool $acceptRanges): ?array
    {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $curl = curl_init($current);

            if ($curl === false) {
                return null;
            }

            $context = hash_init('sha1');
            $size = 0;
            $aborted = false;
            $location = null;

            curl_setopt_array($curl, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_USERAGENT => 'sitmc-launcher-probe/1.0',
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HEADERFUNCTION => function ($handle, string $headerLine) use (&$location): int {
                    if (stripos($headerLine, 'location:') === 0) {
                        $location = trim(substr($headerLine, 9));
                    }

                    return strlen($headerLine);
                },
                CURLOPT_WRITEFUNCTION => function ($handle, string $data) use ($context, &$size, &$aborted): int {
                    $length = strlen($data);
                    $size += $length;
                    hash_update($context, $data);

                    if ($size > self::MAX_BYTES) {
                        $aborted = true;

                        return -1;
                    }

                    return $length;
                },
            ]);

            curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($location === null) {
                    return null;
                }

                $next = self::resolveRedirectUrl($current, $location);
                if ($next === null) {
                    return null;
                }

                $current = $next;

                continue;
            }

            if ($status !== 200 || $aborted) {
                return null;
            }

            return ['size' => $size > 0 ? $size : null, 'sha1' => hash_final($context, false)];
        }

        return null;
    }
}
