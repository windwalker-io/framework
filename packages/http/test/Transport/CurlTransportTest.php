<?php

declare(strict_types=1);

namespace Windwalker\Http\Test\Transport;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\NetworkExceptionInterface;
use Windwalker\Http\HttpFactory;
use Windwalker\Http\Transport\AbstractTransport;
use Windwalker\Http\Transport\CurlTransport;

class CurlTransportTest extends AbstractTransportTestCase
{
    protected array $options = [
        'options' => [CURLOPT_SSL_VERIFYPEER => false],
    ];

    protected function createTransport(): AbstractTransport
    {
        return new CurlTransport();
    }

    #[Test]
    #[TestWith([16])]
    #[TestWith([92])]
    public function http2TransferErrorsAreNetworkExceptions(int $errno): void
    {
        $request = new HttpFactory()->createRequest('GET', 'https://example.test/');
        $exception = CurlTransport::createCurlException($request, 'HTTP/2 error', $errno);

        self::assertInstanceOf(NetworkExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
        self::assertSame($errno, $exception->getCode());
    }
}
