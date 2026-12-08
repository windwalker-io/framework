<?php

declare(strict_types=1);

namespace Windwalker\Http\Test;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Windwalker\Http\HeadersBag;

class HeadersBagTest extends TestCase
{
    public function testSetAndGetCaseInsensitive(): void
    {
        $bag = new HeadersBag(['content-type' => 'text/html']);

        self::assertTrue($bag->has('CONTENT-TYPE'));
        self::assertSame(['text/html'], $bag->get('Content-Type'));
        self::assertSame(['content-type' => ['text/html']], $bag->all());
        self::assertSame(['X-Foo' => ['1']], new HeadersBag()->withHeader('x-foo', '1')->all());
    }

    public function testAddAndGetLine(): void
    {
        $bag = new HeadersBag()->withAddedHeader('x-foo', 'a')->withAddedHeader('X-Foo', ['b', 'c']);

        self::assertSame('a,b,c', $bag->getLine('x-foo'));
        self::assertSame('a', $bag->getFirst('x-foo'));
        self::assertSame([], $bag->get('none'));
    }

    public function testRemoveAndImmutableVariants(): void
    {
        $bag = new HeadersBag(['X-A' => '1']);
        $new = $bag->withHeader('x-a', '2')->withAddedHeader('X-B', '3');

        self::assertSame(['1'], $bag->getHeader('X-A'));
        self::assertSame(['2'], $new->getHeader('X-A'));
        self::assertFalse($new->withoutHeader('x-b')->hasHeader('X-B'));
        self::assertCount(1, $bag);
    }

    public function testParseRawString(): void
    {
        $bag = new HeadersBag("HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nX-Foo: a\r\nx-foo: b\r\nX-Long: 1\r\n 2\r\n\r\n");

        self::assertSame('text/html', $bag->getFirst('content-type'));
        self::assertSame(['a', 'b'], $bag->get('X-Foo'));
        self::assertSame('1 2', $bag->getLine('X-Long'));
        self::assertSame(['Accept' => ['*/*']], new HeadersBag()->withParsed(['Accept: */*'])->all());

        $list = new HeadersBag(['Accept: */*', 'X-A: 1', 'X-B' => ['2']]);
        self::assertSame(['Accept' => ['*/*'], 'X-A' => ['1'], 'X-B' => ['2']], $list->all());
    }

    public function testParseInvalidLine(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new HeadersBag('not a header');
    }

    public function testInvalidValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $bag = new HeadersBag()->withHeader('X-A', [1]);
    }

    public function testMessagesAcceptHeadersBag(): void
    {
        $bag = new HeadersBag(['X-A' => '1']);

        $res = new \Windwalker\Http\Response\Response('php://memory', 200, $bag);
        $changed = $bag->withHeader('X-A', '2');

        self::assertSame('2', $changed->getFirst('X-A'));
        self::assertSame('1', $res->getHeaderLine('x-a'));

        $json = new \Windwalker\Http\Response\JsonResponse('{}', 200, new HeadersBag(['X-B' => 'b']));
        self::assertSame('b', $json->getHeaderLine('X-B'));
        self::assertStringContainsString('application/json', $json->getHeaderLine('Content-Type'));

        $req = new \Windwalker\Http\Request\Request('http://a.b', 'GET', 'php://memory', $bag);
        self::assertSame('1', $req->getHeaderLine('X-A'));
    }

    public function testWithHeadersBag(): void
    {
        $res = new \Windwalker\Http\Response\Response('php://memory', 200, ['X-A' => '1', 'X-B' => '2']);

        $merged = $res->withHeaders(new HeadersBag(['x-a' => '9', 'X-C' => '3']));
        self::assertSame('9', $merged->getHeaderLine('X-A'));
        self::assertSame('2', $merged->getHeaderLine('X-B'));
        self::assertSame('3', $merged->getHeaderLine('X-C'));

        $replaced = $res->withHeaders(new HeadersBag(['X-C' => '3']), true);
        self::assertSame(['X-C' => ['3']], $replaced->getHeaders());
        self::assertSame('1', $res->getHeaderLine('X-A'));
    }
}
