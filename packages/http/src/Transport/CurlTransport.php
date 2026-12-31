<?php

declare(strict_types=1);

namespace Windwalker\Http\Transport;

use CurlHandle;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use UnexpectedValueException;
use Windwalker\Http\Exception\HttpNetworkException;
use Windwalker\Http\Exception\HttpRequestException;
use Windwalker\Http\File\HttpUploadFileInterface;
use Windwalker\Http\Helper\HeaderHelper;
use Windwalker\Http\HttpClientInterface;
use Windwalker\Http\Response\HttpClientResponse;
use Windwalker\Http\Response\Response;
use Windwalker\Http\Stream\RequestBodyStream;
use Windwalker\Http\Transport\Options\CurlOptions;
use Windwalker\Http\Transport\Options\TransportOptions;
use Windwalker\Stream\Stream;
use Windwalker\Utilities\Arr;

use const Windwalker\Stream\READ_WRITE_RESET;

/**
 * The CurlTransport class.
 *
 * @since  2.1
 */
class CurlTransport extends AbstractTransport implements CurlTransportInterface
{
    use ResponseStreamingTrait;

    /**
     * @param  array|TransportOptions  $options
     *
     * @return  CurlOptions
     */
    public function prepareRequestOptions(array|TransportOptions $options): CurlOptions
    {
        return CurlOptions::wrap($options)->withDefaults($this->options, true);
    }

    /**
     * Send a request to the server and return a Response object with the response.
     *
     * @param  RequestInterface  $request  The request object to store request params.
     *
     * @param  array|TransportOptions  $options
     *
     * @return  HttpClientResponse
     *
     * @since    2.1
     */
    protected function doRequest(RequestInterface $request, array|TransportOptions $options = []): HttpClientResponse
    {
        /** @var CurlOptions $options */
        $options = $this->prepareRequestOptions($options);

        $downloadedSize = 0;
        $ch = $this->createHandle($request, $options, $headers, $content, $downloadedSize);

        // Execute the request and close the connection.
        curl_exec($ch);

        $error = curl_error($ch);
        $errno = curl_errno($ch);

        if ($errno === CURLE_WRITE_ERROR && $options->maxResponseSize !== null) {
            $this->assertResponseSizeWithinLimit($downloadedSize, $options->maxResponseSize);
        }

        if ($error !== '' && !$options->ignoreCurlError) {
            throw static::createCurlException($request, $error, $errno);
        }

        // Get the request information.
        $info = (array) curl_getinfo($ch);

        // Close the connection.
        unset($ch);

        $content->rewind();

        return $this->injectHeadersToResponse(
            new HttpClientResponse($content)->withInfo($info),
            (array) $headers,
            $options->allowEmptyStatusCode,
        );
    }

    /**
     * Create the exception for a failed cURL transfer, network failures are reported as PSR-18 network errors.
     */
    public static function createCurlException(
        RequestInterface $request,
        string $error,
        int $errno,
    ): HttpRequestException {
        $isNetworkError = in_array(
            $errno,
            [
                CURLE_COULDNT_RESOLVE_PROXY,
                CURLE_COULDNT_RESOLVE_HOST,
                CURLE_COULDNT_CONNECT,
                16, // CURLE_HTTP2 (not exposed by PHP)
                CURLE_PARTIAL_FILE,
                CURLE_OPERATION_TIMEOUTED,
                CURLE_SSL_CONNECT_ERROR,
                CURLE_SSL_PEER_CERTIFICATE,
                CURLE_GOT_NOTHING,
                CURLE_SEND_ERROR,
                CURLE_RECV_ERROR,
                92, // CURLE_HTTP2_STREAM (not exposed by PHP)
            ],
            true,
        );

        return $isNetworkError
            ? new HttpNetworkException($request, $error, $errno)
            : new HttpRequestException($error, $errno);
    }

    /**
     * Method to get a response object from a server response.
     *
     * @param  string  $content  The complete server response, including headers
     *                           as a string if the response has no errors.
     * @param  array   $info     The cURL request information.
     *
     * @return  Response|ResponseInterface
     *
     * @throws  UnexpectedValueException
     * @since       2.0
     *
     * @deprecated  Use toResponse()
     */
    public function getResponse(string $content, array $info): Response|ResponseInterface
    {
        // Create the response object.
        $return = $this->createResponse();

        return $this->contentToResponse($content, $info, $return, (bool) $this->getOption('allow_empty_status_code'));
    }

    /**
     * @template R
     *
     * @param  ResponseInterface|R  $response
     * @param  array|string         $headers
     * @param  bool                 $allowEmptyStatusCode
     *
     * @return  R
     */
    public function injectHeadersToResponse(
        ResponseInterface $response,
        array|string $headers,
        bool $allowEmptyStatusCode = false,
    ): ResponseInterface {
        if (is_string($headers)) {
            $headers = explode("\r\n", $headers);
        }

        // Get the response code from the first offset of the response headers.
        preg_match('/[0-9]{3}/', (string) array_shift($headers), $matches);

        $code = count($matches) ? $matches[0] : null;

        if (is_numeric($code)) {
            $response = $response->withStatus($code);
        } elseif (!$allowEmptyStatusCode) {
            // No valid response code was detected.
            throw new HttpRequestException('No HTTP response code found.');
        }

        // Add the response headers to the response object.
        foreach ($headers as $header) {
            [$name, $value] = explode(':', $header, 2);

            $response = $response->withHeader(trim($name), trim($value));
        }

        return $response;
    }

    public function contentToResponse(
        string $content,
        array $info = [],
        ?ResponseInterface $response = null,
        bool $allowEmptyStatusCode = false,
    ): ResponseInterface {
        $response ??= $this->createResponse();

        // Get the number of redirects that occurred.
        $redirects = $info['redirect_count'] ?? 0;

        /*
         * Split the response into headers and body. If cURL encountered redirects,
         * the headers for the redirected requests will
         * also be included. So we split the response into header + body + the number of redirects
         * and only use the last two sections which should be the last set of headers and the actual body.
         */
        $parts = explode("\r\n\r\n", $content, 2 + $redirects);

        // Set the body for the response.
        $response->getBody()->write(array_pop($parts));

        $response->getBody()->rewind();

        // Get the last set of response headers as an array.
        $headers = explode("\r\n", (string) array_pop($parts));

        return $this->injectHeadersToResponse(
            $response,
            $headers,
            $allowEmptyStatusCode,
        );
    }

    /**
     * @param  mixed  $body
     *
     * @return  ResponseInterface
     *
     * @since  3.5.19
     */
    protected function createResponse(mixed $body = 'php://memory'): ResponseInterface
    {
        $class = $this->getOption('response_class') ?? Response::class;

        return new $class($body);
    }

    /**
     * createHandle
     *
     * @param  RequestInterface      $request
     * @param  array                 $options
     * @param  array|null            $headers
     * @param  StreamInterface|null  $content
     * @param  int|null              $downloadedSize  Out-param: the actual number of bytes
     *                                                received before the transfer stopped.
     *
     * @return  CurlHandle|false
     *
     * @since  3.2
     */
    public function createHandle(
        RequestInterface $request,
        array|CurlOptions $options,
        ?array &$headers = null,
        ?StreamInterface &$content = null,
        ?int &$downloadedSize = null,
    ): CurlHandle|false {
        $options = CurlOptions::wrap($options);

        // Setup the cURL handle.
        $ch = curl_init();

        $opt = $this->prepareCurlOptions($request, $options);

        $content = Stream::wrap($options->writeStream, READ_WRITE_RESET);
        $headerItems = [];
        $maxResponseSize = $options->maxResponseSize;
        $downloadedSize = 0;

        $opt[CURLOPT_HEADERFUNCTION] ??= static function (
            CurlHandle $ch,
            string $header,
        ) use (
            &$headers,
            &$headerItems,
            &$downloadedSize,
            $maxResponseSize,
        ) {
            if ($header === "\r\n") {
                $headers = $headerItems;
                $headerItems = [];
            } else {
                $headerItems[] = $header;

                // Fail fast if the server already announces a too large body.
                if ($maxResponseSize !== null && stripos($header, 'content-length:') === 0) {
                    $length = (int) trim(substr($header, strlen('content-length:')));

                    if ($length > $maxResponseSize) {
                        // Record the advertised size so the caller can still detect
                        // and report the size violation even though no body byte
                        // was actually downloaded.
                        $downloadedSize = $length;

                        // Returning a size different from strlen($header) tells curl
                        // to abort the transfer with a CURLE_WRITE_ERROR.
                        return 0;
                    }
                }
            }

            return strlen($header);
        };

        $writeHandler = $options->writeHandler;
        $bufferBody = $writeHandler === null || $options->writeStream !== null;

        $opt[CURLOPT_WRITEFUNCTION] ??= static function ($ch, $str) use (
            $content,
            $maxResponseSize,
            $writeHandler,
            $bufferBody,
            &$downloadedSize,
        ) {
            $len = strlen($str);

            if ($maxResponseSize !== null) {
                $downloadedSize += $len;

                if ($downloadedSize > $maxResponseSize) {
                    // Returning a size different from $len tells curl to abort the
                    // transfer with a CURLE_WRITE_ERROR, so the body never fully
                    // buffers into memory.
                    return 0;
                }
            }

            if ($bufferBody) {
                $content->write($str);
            }

            if ($writeHandler !== null && $writeHandler($str) === false) {
                throw new HttpRequestException('Download aborted by writeHandler.');
            }

            return $len;
        };

        curl_setopt_array($ch, $opt);

        return $ch;
    }

    /**
     * @param  RequestInterface  $request
     * @param  CurlOptions       $options
     *
     * @return  array
     */
    protected function prepareCurlOptions(RequestInterface $request, CurlOptions $options): array
    {
        // Set the request method.
        $opt[CURLOPT_CUSTOMREQUEST] = $request->getMethod();

        // Don't wait for body when $method is HEAD
        $opt[CURLOPT_NOBODY] = ($request->getMethod() === 'HEAD');

        // Initialize the certificate store
        $opt = $this->setCABundleToOptions($opt, $options);

        $opt[CURLOPT_SSL_VERIFYPEER] = (bool) $options->verifyPeer;

        // Set HTTP Version
        switch ($request->getProtocolVersion()) {
            case '1.0':
                $opt[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_0;
                break;

            case '1.1':
                $opt[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
                break;

            case '2':
                if (defined('CURL_HTTP_VERSION_2_0')) {
                    $opt[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2_0;
                }
        }

        // Handle data
        $request = static::prepareBody($request, $forceMultipart);
        $data = (string) $request->getBody();

        if ($data !== '') {
            $opt[CURLOPT_POSTFIELDS] = $data;
        }

        $request = static::prepareHeaders($request, $forceMultipart);

        // Add the relevant headers.
        $calcLength = $options->autoCalcContentLength;

        if ($calcLength && isset($opt[CURLOPT_POSTFIELDS]) && $opt[CURLOPT_POSTFIELDS] !== '') {
            $request = $request->withHeader('Content-Length', (string) strlen($opt[CURLOPT_POSTFIELDS]));
        }

        // Build the headers string for the request.
        if ($headers = $request->getHeaders()) {
            // Add the headers string into the stream context options array.
            $opt[CURLOPT_HTTPHEADER] = (array) HeaderHelper::toHeaderLines($headers);
        }

        // If an explicit timeout is given user it.
        if ($timeout = $options->timeout) {
            $opt[CURLOPT_TIMEOUT] = $timeout;
            $opt[CURLOPT_CONNECTTIMEOUT] = $timeout;
        }

        // If an explicit user agent is given use it.
        if ($userAgent = $options->userAgent) {
            $opt[CURLOPT_USERAGENT] = (string) $userAgent;
        }

        // Set the request URL.
        $opt[CURLOPT_URL] = (string) $request->getRequestTarget();

        // Return it... echoing it would be tacky.
        $opt[CURLOPT_RETURNTRANSFER] = true;

        // Override the Expect header to prevent cURL from confusing itself in its own stupidity.
        // @see https://stackoverflow.com/questions/14158675/how-can-i-stop-curl-from-using-100-continue
        $opt[CURLOPT_HTTPHEADER][] = 'Expect:';

        /*
         * Follow redirects if server config allows
         */
        if (!ini_get('open_basedir')) {
            $opt[CURLOPT_FOLLOWLOCATION] = (bool) $options->followLocation;
        }

        if ($options->progress) {
            $opt[CURLOPT_NOPROGRESS] = false;
            $opt[CURLOPT_XFERINFOFUNCTION] = static function (
                CurlHandle $handle,
                float $dlTotal,
                float $dlNow,
                float $ulTotal,
                float $ulNow,
            ) use ($options) {
                $info = curl_getinfo($handle);

                return ($options->progress)(
                    new ProgressEvent(
                        handle: $handle,
                        downloadTotal: $dlTotal,
                        downloaded: $dlNow,
                        uploadTotal: $ulTotal,
                        uploaded: $ulNow,
                        info: $info,
                    ),
                );
            };
        }

        // Set any custom transport options
        $opt = array_replace($opt, $options->curl ?? [], $options->options ?? []);

        return $opt;
    }

    /**
     * @param  RequestInterface  $request
     * @param  bool|null         $forceMultipart
     *
     * @return  RequestInterface
     */
    public static function prepareBody(RequestInterface $request, ?bool &$forceMultipart = null): RequestInterface
    {
        $body = $request->getBody();

        $forceMultipart ??= false;

        if ($body instanceof RequestBodyStream) {
            $data = $body->getData();

            $data = Arr::mapRecursive($data, static function ($value) use (&$forceMultipart) {
                if ($value instanceof HttpUploadFileInterface) {
                    $value = $value->toCurlFile();
                    $forceMultipart = true;
                }

                return $value;
            });

            $body->setData($data);
        }

        return $request->withBody($body);
    }

    /**
     * @param  RequestInterface  $request
     * @param  bool              $forceMultipart
     *
     * @return  RequestInterface
     */
    public static function prepareHeaders(RequestInterface $request, bool $forceMultipart = false): RequestInterface
    {
        $contentType = $request->getHeaderLine('Content-Type');

        $postMethods = [
            'post',
            'put',
            'patch',
            'delete',
        ];

        if (in_array(strtolower((string) $request->getMethod()), $postMethods, true)) {
            if ($forceMultipart || str_starts_with($contentType, HttpClientInterface::MULTIPART_FORMDATA)) {
                // If no boundary, remove content-type and let CURL add it.
                if (!str_contains($contentType, 'boundary')) {
                    $request = $request->withoutHeader('Content-Type');
                }
            } elseif (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader(
                    'Content-Type',
                    'application/x-www-form-urlencoded; charset=utf-8',
                );
            }
        }

        return $request;
    }

    /**
     * Use stream to download file.
     *
     * @param  RequestInterface        $request  The request object to store request params.
     * @param  string|StreamInterface  $dest     The dest path to store file.
     *
     * @param  array|TransportOptions  $options
     *
     * @return  HttpClientResponse
     * @since   2.1
     */
    public function download(
        RequestInterface $request,
        string|StreamInterface $dest,
        array|TransportOptions $options = [],
    ): HttpClientResponse {
        $options = CurlOptions::wrap($options);

        if (!$dest) {
            throw new InvalidArgumentException('Target file path is empty.');
        }

        $options->writeStream = $dest;

        return $this->request(
            $request,
            $options,
        );
    }

    /**
     * Method to check if HTTP transport layer available for using
     *
     * @return  bool  True if available else false
     *
     * @since   2.1
     */
    public static function isSupported(): bool
    {
        return function_exists('curl_init') && is_callable('curl_init');
    }

    /**
     * @param  array  $curlOptions
     * @param  array  $options
     *
     * @return  array
     *
     * @since  3.4.2
     */
    protected function setCABundleToOptions(array $curlOptions, CurlOptions $options): array
    {
        if ($options->certpath) {
            $curlOptions[CURLOPT_CAINFO] = $options->certpath;

            return $curlOptions;
        }

        $caPathOrFile = $this->findCAPathOrFile();

        if ($caPathOrFile !== null) {
            if (is_dir($caPathOrFile) || (is_link($caPathOrFile) && is_dir(readlink($caPathOrFile)))) {
                $curlOptions[CURLOPT_CAPATH] = $caPathOrFile;
            } else {
                $curlOptions[CURLOPT_CAINFO] = $caPathOrFile;
            }
        }

        return $curlOptions;
    }
}
