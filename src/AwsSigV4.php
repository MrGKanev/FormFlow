<?php

declare(strict_types=1);

namespace formflow;

/**
 * Minimal AWS Signature Version 4 request signer for S3-compatible object stores.
 *
 * Only what exports need: header based signing (no query-string presigning) of requests
 * without a query string, with the payload hash supplied by the caller so large files can
 * be hashed and streamed without loading them into memory.
 */
final class AwsSigV4
{
    /**
     * Returns the value of the Authorization header.
     *
     * @param string $canonicalUri URI-encoded absolute path, exactly as sent on the wire
     * @param array<string, string> $headers every header to sign (must include host, x-amz-date
     *     and x-amz-content-sha256); names are case-insensitive
     */
    public static function authorization(
        string $method,
        string $canonicalUri,
        array $headers,
        string $payloadHash,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey,
        int $timestamp
    ): string {
        $canonicalHeaders = [];
        foreach ($headers as $name => $value) {
            $canonicalHeaders[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        ksort($canonicalHeaders, SORT_STRING);
        $headerLines = '';
        foreach ($canonicalHeaders as $name => $value) {
            $headerLines .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($canonicalHeaders));

        $canonicalRequest = implode("\n", [strtoupper($method), $canonicalUri, '', $headerLines, $signedHeaders, $payloadHash]);
        $date = gmdate('Ymd', $timestamp);
        $scope = $date . '/' . $region . '/' . $service . '/aws4_request';
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', gmdate('Ymd\THis\Z', $timestamp), $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $secretKey, true), true), true), true);

        return 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ',SignedHeaders=' . $signedHeaders
            . ',Signature=' . hash_hmac('sha256', $stringToSign, $key);
    }
}
