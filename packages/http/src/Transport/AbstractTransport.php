<?php

declare(strict_types=1);

namespace Windwalker\Http\Transport;

use Psr\Http\Message\RequestInterface;
use Windwalker\Http\CaBundleFinder;
use Windwalker\Http\Response\HttpClientResponse;
use Windwalker\Http\Transport\Options\TransportOptions;
use Windwalker\Utilities\Options\OptionAccessTrait;

/**
 * The AbstractTransport class.
 *
 * @since  2.1
 */
abstract class AbstractTransport implements TransportInterface
{
    use OptionAccessTrait;

    /**
     * Whether the string starts with a URL scheme, `://` appearing later (e.g. in query) does not count.
     */
    public static function isAbsoluteUrl(string $url): bool
    {
        return preg_match('#^[a-z][a-z\d+.\-]*://#i', $url) === 1;
    }

    /**
     * Send a request to the server and return a Response object with the response.
     *
     * @param  RequestInterface        $request  The request object to send.
     * @param  array|TransportOptions  $options
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function request(RequestInterface $request, array|TransportOptions $options = []): HttpClientResponse
    {
        $target = $request->getRequestTarget();

        // An absolute target is already the full URL.
        if (!static::isAbsoluteUrl($target)) {
            $base = (string) $request
                ->getUri()
                ?->withPath('')
                ?->withQuery('')
                ?->withFragment('');

            // The base may or may not end with a slash, only keep one between base and target.
            if ($base !== '') {
                $target = rtrim($base, '/') . '/' . (str_starts_with($target, '/') ? substr($target, 1) : $target);
            }
        }

        $request = $request->withRequestTarget($target);

        return $this->doRequest($request, $options);
    }

    /**
     * Send a request to the server and return a Response object with the response.
     *
     * @param  RequestInterface        $request  The request object to store request params.
     * @param  array|TransportOptions  $options
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    abstract protected function doRequest(
        RequestInterface $request,
        array|TransportOptions $options = [],
    ): HttpClientResponse;

    /**
     * @return  ?string
     */
    protected function findCAPathOrFile(): ?string
    {
        return CaBundleFinder::find();
    }
}
