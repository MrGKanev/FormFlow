<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\AwsSigV4;
use PHPUnit\Framework\TestCase;

final class AwsSigV4Test extends TestCase
{
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const ACCESS = 'AKIAIOSFODNN7EXAMPLE';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    public function testMatchesAwsDocumentedGetObjectExample(): void
    {
        // https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html (GET Object)
        $authorization = AwsSigV4::authorization('GET', '/test.txt', [
            'Host' => 'examplebucket.s3.amazonaws.com',
            'Range' => 'bytes=0-9',
            'x-amz-content-sha256' => self::EMPTY_HASH,
            'x-amz-date' => '20130524T000000Z',
        ], self::EMPTY_HASH, 'us-east-1', 's3', self::ACCESS, self::SECRET, 1369353600);

        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
            . 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,'
            . 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $authorization
        );
    }

    public function testMatchesAwsDocumentedPutObjectExample(): void
    {
        // Same page, PUT Object: "Welcome to Amazon S3." stored as test$file.text.
        $payloadHash = hash('sha256', 'Welcome to Amazon S3.');
        self::assertSame('44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', $payloadHash);
        $authorization = AwsSigV4::authorization('PUT', '/test%24file.text', [
            'Host' => 'examplebucket.s3.amazonaws.com',
            'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'x-amz-date' => '20130524T000000Z',
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
            'x-amz-content-sha256' => $payloadHash,
        ], $payloadHash, 'us-east-1', 's3', self::ACCESS, self::SECRET, 1369353600);

        self::assertStringEndsWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $authorization);
    }

    public function testHeaderNamesAreCaseInsensitiveAndValuesAreTrimmed(): void
    {
        $a = AwsSigV4::authorization('GET', '/x', ['HOST' => 'a.example', 'X-Amz-Date' => '20130524T000000Z'], self::EMPTY_HASH, 'r', 's3', 'k', 's', 1369353600);
        $b = AwsSigV4::authorization('get', '/x', ['host' => '  a.example  ', 'x-amz-date' => '20130524T000000Z'], self::EMPTY_HASH, 'r', 's3', 'k', 's', 1369353600);

        self::assertSame($a, $b);
    }
}
