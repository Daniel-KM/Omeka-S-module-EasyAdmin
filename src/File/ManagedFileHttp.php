<?php declare(strict_types=1);

namespace EasyAdmin\File;

/**
 * Read only URIs returned by the active store. Omeka's Downloader follows
 * redirects and logs URLs on failure, and cannot bound a range probe.
 */
class ManagedFileHttp
{
    protected array $options;

    public function __construct(array $options = [])
    {
        $this->options = $options;
    }

    public function exists(string $uri): bool
    {
        $status = $this->request($uri, 'HEAD');
        if (in_array($status, [405, 501], true)) {
            $status = $this->request($uri, 'RANGE');
        }
        if ($status === 404) {
            return false;
        }
        if ($status !== 200 && $status !== 206) {
            throw new ManagedFileException('Derivative check failed (HTTP ' . $status . ').');
        }
        return true;
    }

    public function download(string $uri, string $path, ?int $size, ?string $sha256): void
    {
        $stream = fopen($path, 'wb');
        if (!$stream) {
            throw new ManagedFileException('Cannot write the temporary file.');
        }

        $bytes = 0;
        $hash = $sha256 ? hash_init('sha256') : null;
        $write = static function ($handle, string $data) use ($stream, $size, $hash, &$bytes) {
            $bytes += strlen($data);
            if ($size !== null && $bytes > $size) {
                return 0;
            }
            if ($hash) {
                hash_update($hash, $data);
            }
            return fwrite($stream, $data);
        };
        try {
            $status = $this->request($uri, 'GET', $write);
            if ($status !== 200) {
                throw new ManagedFileException('Managed file download failed (HTTP ' . $status . ').', $status);
            }
            if (!fflush($stream) || !$bytes || ($size !== null && $bytes !== $size)
                || ($hash && !hash_equals(strtolower($sha256), hash_final($hash)))
            ) {
                throw new ManagedFileException('Empty, incomplete or incorrect managed file.');
            }
        } finally {
            fclose($stream);
        }
    }

    protected function request(string $uri, string $method, ?callable $write = null): int
    {
        if (!extension_loaded('curl')) {
            throw new ManagedFileException('Remote thumbnail regeneration requires PHP cURL.');
        }
        $parts = parse_url($uri);
        if (empty($parts['host']) || isset($parts['user'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        ) {
            throw new ManagedFileException('Invalid managed file URI.');
        }

        // Preserve the exact signed URI and inherit only transport settings.
        $options = array_intersect_key($this->options, array_flip([
            CURLOPT_CAINFO, CURLOPT_CAPATH, CURLOPT_PROXY, CURLOPT_PROXYPORT,
            CURLOPT_PROXYTYPE, CURLOPT_PROXYUSERPWD, CURLOPT_NOPROXY, CURLOPT_HTTP_VERSION,
        ]));
        $options += [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $method === 'GET' ? 1800 : 30,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
            CURLOPT_FAILONERROR => true,
        ];
        $aborted = false;
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($method === 'RANGE') {
            $options[CURLOPT_RANGE] = '0-0';
            // Some servers ignore Range. Stop at the first body chunk.
            $options[CURLOPT_WRITEFUNCTION] = static function () use (&$aborted) {
                $aborted = true;
                return 0;
            };
        } else {
            $options[CURLOPT_WRITEFUNCTION] = $write;
        }

        $handle = curl_init($uri);
        try {
            if (!curl_setopt_array($handle, $options)) {
                throw new ManagedFileException('Cannot configure remote file request.');
            }
            $result = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_errno($handle);
            if ($result === false && $error !== CURLE_HTTP_RETURNED_ERROR
                && !($aborted && $error === CURLE_WRITE_ERROR)
            ) {
                throw new ManagedFileException('Managed file transfer failed (cURL ' . $error . ').');
            }
            if ($status < 300 && preg_match('~^(text/html|application/xhtml\+xml)\b~i', (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE))) {
                throw new ManagedFileException('Unexpected HTML response from file store.');
            }
            return $status;
        } finally {
            curl_close($handle);
        }
    }
}
