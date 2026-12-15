<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ClientIpResolver;
use formflow\IpMatcher;
use formflow\WebhookUrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Boundary cases for the SSRF policy and trusted-proxy handling. */
final class SecurityBoundariesTest extends TestCase
{
    private const DENIED = 'Webhook destination is not allowed.';

    /** @return iterable<string, array{string}> */
    public static function blockedLiteralHosts(): iterable
    {
        yield 'loopback' => ['127.0.0.1'];
        yield 'loopback range' => ['127.255.255.254'];
        yield 'unspecified' => ['0.0.0.0'];
        yield 'rfc1918 10/8' => ['10.0.0.1'];
        yield 'rfc1918 172.16/12 low' => ['172.16.0.1'];
        yield 'rfc1918 172.16/12 high' => ['172.31.255.255'];
        yield 'rfc1918 192.168/16' => ['192.168.1.1'];
        yield 'cloud metadata' => ['169.254.169.254'];
        yield 'link local' => ['169.254.0.1'];
        yield 'benchmarking' => ['198.18.0.1'];
        yield 'broadcast' => ['255.255.255.255'];
        yield 'documentation' => ['192.0.2.1'];
        yield 'ipv6 loopback' => ['::1'];
        yield 'ipv6 unspecified' => ['::'];
        yield 'ipv6 unique local' => ['fc00::1'];
        yield 'ipv6 link local' => ['fe80::1'];
        yield 'ipv4-mapped loopback' => ['::ffff:127.0.0.1'];
        yield 'ipv4-mapped metadata' => ['::ffff:169.254.169.254'];
        yield 'ipv4-mapped rfc1918' => ['::ffff:10.0.0.1'];
    }

    #[DataProvider('blockedLiteralHosts')]
    public function testLiteralInternalAddressesAreBlocked(string $ip): void
    {
        $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

        $this->assertSame(self::DENIED, WebhookUrlPolicy::validate('https://' . $host . '/hook', static fn (): array => []), $ip);
    }

    /** @return iterable<string, array{string}> */
    public static function blockedHostnames(): iterable
    {
        yield 'localhost' => ['localhost'];
        yield 'uppercase localhost' => ['LOCALHOST'];
        yield 'localhost subdomain' => ['api.localhost'];
        yield 'nested localhost subdomain' => ['a.b.localhost'];
    }

    #[DataProvider('blockedHostnames')]
    public function testLocalhostNamesAreBlockedWithoutDnsLookup(string $host): void
    {
        $result = WebhookUrlPolicy::resolve('http://' . $host . '/hook', static function (): array {
            self::fail('Blocked names must not be resolved.');
        });

        $this->assertSame(self::DENIED, $result['error']);
        $this->assertSame([], $result['ips']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejectedUrls(): iterable
    {
        yield 'file scheme' => ['file:///etc/passwd', 'Webhook URL must use http or https.'];
        yield 'gopher' => ['gopher://example.com/', 'Webhook URL must use http or https.'];
        yield 'ftp' => ['ftp://example.com/file', 'Webhook URL must use http or https.'];
        yield 'javascript' => ['javascript:alert(1)', 'Webhook URL is invalid.'];
        yield 'no scheme' => ['example.com/hook', 'Webhook URL is invalid.'];
        yield 'empty' => ['', 'Webhook URL is invalid.'];
        yield 'userinfo' => ['https://user@example.com/', 'Webhook URL must not include credentials.'];
        yield 'userinfo trick' => ['https://example.com@127.0.0.1/', 'Webhook URL must not include credentials.'];
        yield 'whitespace' => ["https://exa mple.com/", 'Webhook URL is invalid.'];
    }

    #[DataProvider('rejectedUrls')]
    public function testMalformedOrUnsupportedUrlsAreRejected(string $url, string $message): void
    {
        $this->assertSame($message, WebhookUrlPolicy::validate($url, static fn (): array => ['93.184.216.34']));
    }

    public function testResolverFailureIsReportedAsUnresolvable(): void
    {
        $this->assertSame(
            'Webhook destination could not be resolved.',
            WebhookUrlPolicy::validate('https://nxdomain.example.test/', static fn (): array => [])
        );
    }

    public function testResolverGarbageIsDiscardedBeforeTheCheck(): void
    {
        $this->assertSame(
            'Webhook destination could not be resolved.',
            WebhookUrlPolicy::validate('https://example.test/', static fn (): array => ['not-an-ip', ''])
        );
    }

    public function testEveryResolvedAddressMustBePublicIncludingLaterIpv6(): void
    {
        $this->assertSame(
            self::DENIED,
            WebhookUrlPolicy::validate('https://example.test/', static fn (): array => ['93.184.216.34', '::1'])
        );
    }

    public function testValidationReturnsTheCheckedIpsForPinning(): void
    {
        $result = WebhookUrlPolicy::resolve(
            'https://example.test:8443/a?b=c#d',
            static fn (): array => ['93.184.216.34', '93.184.216.34', '2606:4700::1111']
        );

        $this->assertNull($result['error']);
        $this->assertSame(['93.184.216.34', '2606:4700::1111'], $result['ips']);
    }

    public function testAlternativeIpv4NotationsNeverReachAPublicVerdictWithoutResolution(): void
    {
        // PHP does not treat decimal, hex or octal forms as IP literals, so they must go through
        // the resolver, which is what lets the platform's inet_aton semantics be checked.
        foreach (['2130706433', '0x7f000001', '017700000001', '127.1'] as $host) {
            $seen = null;
            $error = WebhookUrlPolicy::validate('http://' . $host . '/', static function (string $h) use (&$seen): array {
                $seen = $h;

                return ['127.0.0.1'];
            });

            $this->assertSame($host, $seen, $host);
            $this->assertSame(self::DENIED, $error, $host);
        }
    }

    public function testResolverTrustsOnlyAddressesInsideIpv6Cidr(): void
    {
        $resolver = new ClientIpResolver(['fd00::/8', '10.0.0.0/8']);

        $this->assertSame('2001:db8::5', $resolver->resolve([
            'REMOTE_ADDR' => 'fd00::1',
            'HTTP_X_FORWARDED_FOR' => '2001:db8::5',
        ]));
        $this->assertSame('2001:db8::9', $resolver->resolve([
            'REMOTE_ADDR' => '2001:db8::9',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
        ]));
    }

    public function testForwardedForWalksPastEveryTrustedProxyFromTheRight(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);

        $this->assertSame('198.51.100.7', $resolver->resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.0.0.9, 10.0.0.5',
        ]));
    }

    public function testChainOfOnlyTrustedProxiesFallsBackToTheLeftmostEntry(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);

        $this->assertSame('10.0.0.9', $resolver->resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.9, 10.0.0.5',
        ]));
    }

    public function testNoTrustedProxiesMeansHeadersAreNeverUsed(): void
    {
        $resolver = new ClientIpResolver([]);

        $this->assertSame('203.0.113.10', $resolver->resolve([
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '1.1.1.1',
            'HTTP_CF_CONNECTING_IP' => '2.2.2.2',
            'HTTP_X_REAL_IP' => '3.3.3.3',
        ]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function badHeaderValues(): iterable
    {
        yield 'hostname' => ['evil.example.com'];
        yield 'with port' => ['1.2.3.4:80'];
        yield 'sql' => ["1.2.3.4'; DROP TABLE x;--"];
        yield 'array' => [['1.2.3.4']];
        yield 'int' => [12345];
        yield 'blank' => ['   '];
        yield 'leading zeros' => ['01.02.03.04'];
    }

    #[DataProvider('badHeaderValues')]
    public function testInvalidHeaderValuesNeverBecomeTheClientIp(mixed $value): void
    {
        $resolver = new ClientIpResolver(['127.0.0.1']);

        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $header) {
            $this->assertSame('127.0.0.1', $resolver->resolve(['REMOTE_ADDR' => '127.0.0.1', $header => $value]), $header);
        }
    }

    public function testIpMatcherHandlesCidrEdgesAndIgnoresMalformedEntries(): void
    {
        $matcher = new IpMatcher();

        $this->assertTrue($matcher->matches('10.0.0.0', ['10.0.0.0/24']));
        $this->assertTrue($matcher->matches('10.0.0.255', ['10.0.0.0/24']));
        $this->assertFalse($matcher->matches('10.0.1.0', ['10.0.0.0/24']));
        $this->assertTrue($matcher->matches('1.2.3.4', ['1.2.3.4/32']));
        $this->assertTrue($matcher->matches('9.9.9.9', ['0.0.0.0/0']));
        $this->assertFalse($matcher->matches('1.2.3.4', ['garbage', '1.2.3.0/99', '1.2.3.0/-1', '', '/24']));
        $this->assertFalse($matcher->matches('1.2.3.4', ['::/0']), 'IPv6 range must not match IPv4 addresses.');
        $this->assertFalse($matcher->matches('::1', ['127.0.0.1']));
        $this->assertFalse($matcher->matches('1.2.3.4', []));
    }
}
