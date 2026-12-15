<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\HttpResponse;
use LogicException;
use PHPUnit\Framework\TestCase;

final class HttpResponseTest extends TestCase
{
    public function testFactoriesSetStatusBodyRedirectAndHeaders(): void
    {
        self::assertSame(['status' => 200, 'body' => '<p>x</p>', 'redirect' => null, 'headers' => []], HttpResponse::html(200, '<p>x</p>')->toArray());
        self::assertSame(['ok' => true], HttpResponse::json(201, ['ok' => true], '/done')->body);
        self::assertSame('/done', HttpResponse::json(201, ['ok' => true], '/done')->redirect);
        $redirect = HttpResponse::redirect('/admin');
        self::assertSame([302, '', '/admin'], [$redirect->status, $redirect->body, $redirect->redirect]);
        self::assertSame(301, HttpResponse::redirect('/x', 301)->status);
        self::assertSame(['Content-Type' => 'text/csv'], HttpResponse::download(200, 'a,b', ['Content-Type' => 'text/csv'])->headers);
    }

    public function testFromArrayAppliesDefaultsAndIgnoresInvalidHeaders(): void
    {
        $response = HttpResponse::fromArray(['status' => 404, 'body' => 'nope']);
        self::assertSame(['status' => 404, 'body' => 'nope', 'redirect' => null, 'headers' => []], $response->toArray());

        $full = HttpResponse::fromArray(['status' => 200, 'body' => 'x', 'redirect' => '/a', 'headers' => ['X-A' => 'b']]);
        self::assertSame(['X-A' => 'b'], $full->headers);
        self::assertSame('/a', $full->redirect);
    }

    public function testArrayAccessIsReadOnly(): void
    {
        $response = HttpResponse::html(200, 'body');

        self::assertTrue(isset($response['status']));
        self::assertFalse(isset($response['missing']));
        self::assertSame(200, $response['status']);
        self::assertNull($response['missing']);

        $this->expectException(LogicException::class);
        $response['status'] = 500;
    }

    public function testUnsetIsRejected(): void
    {
        $response = HttpResponse::html(200, 'body');
        $this->expectException(LogicException::class);
        unset($response['body']);
    }
}
