<?php

declare(strict_types=1);

namespace formflow;

/** Shared low-level POST helper for the outbound cURL calls (captcha/Turnstile verification, webhooks). */
final class CurlHttpClient
{
    /**
     * @param list<string> $headers
     * @param array<int, mixed> $options
     * @param list<string> $pinnedIps When non-empty, the connection is pinned to these
     *     already-validated IPs via CURLOPT_RESOLVE instead of letting cURL re-resolve
     *     the host at request time (closes the DNS-rebinding gap between an SSRF check
     *     done against the hostname and the actual outbound connection).
     * @return array{statusCode: int, body: string|false, error: string}
     */
    public static function post(
        string $url,
        string $body,
        array $headers,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        array $options = [],
        array $pinnedIps = []
    ): array {
        if (!function_exists('curl_init')) {
            return ['statusCode' => 0, 'body' => false, 'error' => 'cURL is unavailable.'];
        }

        $handle = curl_init($url);

        if ($handle === false) {
            return ['statusCode' => 0, 'body' => false, 'error' => 'Unable to initialize cURL.'];
        }

        $curlOptions = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSeconds,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'formflow/1.0',
        ];

        if ($pinnedIps !== []) {
            $resolveEntry = self::buildResolveEntry($url, $pinnedIps);

            if ($resolveEntry !== null) {
                $curlOptions[CURLOPT_RESOLVE] = [$resolveEntry];
            }
        }

        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $curlOptions[CURLOPT_PROTOCOLS_STR] = 'http,https';
            $curlOptions[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        } else {
            $protocols = defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')
                ? CURLPROTO_HTTP | CURLPROTO_HTTPS
                : 3;
            $curlOptions[CURLOPT_PROTOCOLS] = $protocols;
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = $protocols;
        }

        $curlOptions = array_replace($curlOptions, $options);
        if ($pinnedIps !== []) {
            // A proxy can resolve the hostname itself and bypass CURLOPT_RESOLVE.
            // Keep pinned requests direct, including literal IP destinations.
            $curlOptions[CURLOPT_PROXY] = '';
        }
        curl_setopt_array($handle, $curlOptions);

        $response = curl_exec($handle);
        $error = curl_error($handle);
        $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [
            'statusCode' => $statusCode,
            'body' => $response,
            'error' => $error,
        ];
    }

    /** @param list<string> $ips @return string|null "host:port:ip[,ip...]" for CURLOPT_RESOLVE */
    private static function buildResolveEntry(string $url, array $ips): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return null;
        }

        // Literal IP URLs already identify the exact destination and need no
        // DNS override. IPv6 host entries also require very recent libcurl.
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT);

        if (!is_int($port)) {
            $port = $scheme === 'https' ? 443 : 80;
        }

        $addresses = array_map(
            static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
            $ips
        );

        return sprintf('%s:%d:%s', $host, $port, implode(',', $addresses));
    }
}
