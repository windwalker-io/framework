<?php

declare(strict_types=1);

namespace Windwalker\Http\Exception;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Thrown when a request cannot be completed because of network issues, such as connection failures and timeouts.
 */
class HttpNetworkException extends HttpRequestException implements NetworkExceptionInterface
{
    public function __construct(
        protected RequestInterface $request,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }

    protected function newInstance(): static
    {
        return new static($this->request, $this->getMessage(), $this->getCode(), $this);
    }
}
