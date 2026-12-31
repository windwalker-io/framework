<?php

declare(strict_types=1);

namespace Windwalker\Http\Test\Transport;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Windwalker\Http\HttpClient;
use Windwalker\Http\HttpFactory;
use Windwalker\Http\Stream\RequestBodyStream;
use Windwalker\Http\Transport\AbstractTransport;
use Windwalker\Http\Transport\Options\StreamOptions;
use Windwalker\Http\Transport\StreamTransport;
use Windwalker\Stream\Stream;
use Windwalker\Uri\Uri;

class StreamTransportTest extends AbstractTransportTestCase
{
    protected array $options = [
        'options' => [CURLOPT_SSL_VERIFYPEER => false],
    ];

    protected function createTransport(): AbstractTransport
    {
        return new StreamTransport();
    }

    #[Test]
    public function requestSendsMultipartBodyWhenFormDataContainsUploadFile(): void
    {
        $request = $this
            ->createRequest()
            ->withBody(
                new RequestBodyStream(
                    [
                        'foo' => 'bar',
                        'file' => HttpClient::uploadFileData('file-content-123', 'text/plain', 'a.txt'),
                    ],
                ),
            )
            ->withUri(new Uri(static::getTestUrlFromConstant()))
            ->withMethod('POST');

        $response = $this->instance->request(
            $request,
            ['timeout' => 10, 'userAgent' => 'Windwalker-Test'],
        );
        $body = (string) $response->getBody();

        // The test server echoes $_POST, which PHP only fills by parsing a valid multipart body.
        self::assertSame('foo=bar', trim($body));
    }

    #[Test]
    public function requestEncodesArrayBodyAsFormUrlEncoded(): void
    {
        $request = $this
            ->createRequest()
            ->withBody(new RequestBodyStream(['foo' => ['bar' => 'baz']]))
            ->withUri(new Uri(static::getTestUrlFromConstant()))
            ->withMethod('POST');

        $body = (string) $this->instance->request($request)->getBody();

        self::assertStringContainsString('foo%5Bbar%5D=baz', $body);
    }

    #[Test]
    public function stalledBodyWithWriteHandlerThrowsNetworkException(): void
    {
        $request = new HttpFactory()->createRequest('GET', static::getTestUrlFromConstant() . '/sleep-body');

        $this->expectException(NetworkExceptionInterface::class);

        $this->instance->request(
            $request,
            ['timeout' => 1, 'writeHandler' => static fn(string $chunk) => null],
        );
    }

    #[Test]
    #[TestWith(['buffered'])]
    #[TestWith(['limited'])]
    #[TestWith(['handler'])]
    #[TestWith(['stream'])]
    #[TestWith(['limited-stream'])]
    #[TestWith(['limited-empty'])]
    public function timedOutSourceReadIsANetworkExceptionAndClosesSource(string $mode): void
    {
        $error = new RuntimeException('Source read failed');
        $source = $this->createMock(Stream::class);
        $source->method('eof')->willReturn(false);
        $source->method('getMetadata')->willReturn(true);
        if ($mode === 'limited-empty') {
            $source->method('read')->willReturn('');
        } else {
            $source->method('read')->willThrowException($error);
        }
        $source->method('getContents')->willThrowException($error);
        $source->expects(self::once())->method('close');
        $transport = $this->transportWithSource($source);
        $request = new HttpFactory()->createRequest('GET', 'http://example.test/');
        $options = match ($mode) {
            'limited', 'limited-empty' => ['maxResponseSize' => 100],
            'handler' => ['writeHandler' => static fn(string $chunk) => null],
            'stream' => ['writeStream' => new Stream()],
            'limited-stream' => ['writeStream' => new Stream(), 'maxResponseSize' => 100],
            default => [],
        };

        try {
            $transport->request($request, $options);
            self::fail('Expected network exception.');
        } catch (NetworkExceptionInterface $e) {
            self::assertSame($mode === 'limited-empty' ? null : $error, $e->getPrevious());
            self::assertSame((string) $request->getUri(), (string) $e->getRequest()->getUri());
        }
    }

    #[Test]
    public function sourceReadErrorWithoutTimeoutIsPreserved(): void
    {
        $error = new RuntimeException('Source read failed');
        $source = $this->createMock(Stream::class);
        $source->method('eof')->willReturn(false);
        $source->method('getMetadata')->willReturn(false);
        $source->method('read')->willThrowException($error);
        $source->expects(self::once())->method('close');
        $transport = $this->transportWithSource($source);
        $request = new HttpFactory()->createRequest('GET', 'http://example.test/');

        try {
            $transport->request($request, ['maxResponseSize' => 100]);
            self::fail('Expected source exception.');
        } catch (RuntimeException $e) {
            self::assertSame($error, $e);
        }
    }

    #[Test]
    #[TestWith(['handler'])]
    #[TestWith(['stream'])]
    public function callbackAndDestinationExceptionsArePreserved(string $mode): void
    {
        $error = new RuntimeException('Destination failed');
        $source = $this->createMock(Stream::class);
        $source->method('eof')->willReturn(false);
        $source->method('getMetadata')->willReturn(false);
        $source->method('read')->willReturn('body');
        $source->expects(self::once())->method('close');
        $transport = $this->transportWithSource($source);
        $request = new HttpFactory()->createRequest('GET', 'http://example.test/');

        if ($mode === 'handler') {
            $options = ['writeHandler' => static function () use ($error): void {
                throw $error;
            }];
        } else {
            $destination = $this->createMock(Stream::class);
            $destination->method('write')->willThrowException($error);
            $options = ['writeStream' => $destination, 'maxResponseSize' => 100];
        }

        try {
            $transport->request($request, $options);
            self::fail('Expected destination exception.');
        } catch (RuntimeException $e) {
            self::assertSame($error, $e);
        }
    }

    private function transportWithSource(Stream $source): StreamTransport
    {
        return new class ($source) extends StreamTransport {
            public function __construct(private Stream $source) {}

            protected function createStream(RequestInterface $request, StreamOptions $options): Stream
            {
                return $this->source;
            }
        };
    }
}
