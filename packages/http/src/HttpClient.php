<?php

declare(strict_types=1);

namespace Windwalker\Http;

use DomainException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use RangeException;
use ReflectionMethod;
use Stringable;
use Windwalker\Event\EventAwareTrait;
use Windwalker\Http\Event\HttpClient\AfterRequestEvent;
use Windwalker\Http\Event\HttpClient\BeforeRequestEvent;
use Windwalker\Http\Exception\HttpRequestException;
use Windwalker\Http\File\HttpUploadFile;
use Windwalker\Http\File\HttpUploadStream;
use Windwalker\Http\File\HttpUploadStringFile;
use Windwalker\Http\Helper\HeaderHelper;
use Windwalker\Http\Request\Request;
use Windwalker\Http\Response\HttpClientResponse;
use Windwalker\Http\Stream\RequestBodyStream;
use Windwalker\Http\Transport\AbstractTransport;
use Windwalker\Http\Transport\AsyncTransportInterface;
use Windwalker\Http\Transport\CurlTransport;
use Windwalker\Http\Transport\MultiCurlTransport;
use Windwalker\Http\Transport\Options\TransportOptions;
use Windwalker\Http\Transport\TransportInterface;
use Windwalker\Promise\PromiseInterface;
use Windwalker\Stream\Stream;
use Windwalker\Uri\Uri;
use Windwalker\Uri\UriHelper;
use Windwalker\Utilities\Exception\ExceptionFactory;
use Windwalker\Utilities\Options\OptionAccessTrait;

use function Windwalker\Uri\uri_prepare;

/**
 * The HttpClient class.
 *
 * @method  PromiseInterface|mixed  optionsAsync(Stringable|string $url, array $options = [])
 * @method  PromiseInterface|mixed  headAsync(Stringable|string $url, array $options = [])
 * @method  PromiseInterface|mixed  getAsync(Stringable|string $url, array $options = [])
 * @method  PromiseInterface|mixed  postAsync(Stringable|string $url, mixed $body, array $options = [])
 * @method  PromiseInterface|mixed  putAsync(Stringable|string $url, mixed $body, array $options = [])
 * @method  PromiseInterface|mixed  queryAsync(Stringable|string $url, mixed $body = null, array $options = [])
 * @method  PromiseInterface|mixed  deleteAsync(Stringable|string $url, mixed $body, array $options = [])
 * @method  PromiseInterface|mixed  patchAsync(Stringable|string $url, mixed $body, array $options = [])
 * @method  PromiseInterface|mixed  traceAsync(Stringable|string $url, array $options = [])
 * @method  HttpClientResponse      mustGet(Stringable|string $url, HttpClientOptions $options = new HttpClientOptions())
 * @method  HttpClientResponse      mustOptions(Stringable|string $url, HttpClientOptions $options = new HttpClientOptions())
 * @method  HttpClientResponse      mustHead(Stringable|string $url, HttpClientOptions $options = new HttpClientOptions())
 * @method HttpClientResponse mustPost(Stringable|string $url, mixed $body = null, HttpClientOptions $options = new
 *         HttpClientOptions())
 * @method HttpClientResponse mustPut(Stringable|string $url, mixed $body = null, HttpClientOptions $options = new
 *         HttpClientOptions())
 * @method HttpClientResponse mustQuery(Stringable|string $url, mixed $body = null, HttpClientOptions $options = new
 *         HttpClientOptions())
 * @method HttpClientResponse mustDelete(Stringable|string $url, mixed $body = null, HttpClientOptions $options = new
 *         HttpClientOptions())
 * @method HttpClientResponse mustPatch(Stringable|string $url, mixed $body = null, HttpClientOptions $options = new
 *         HttpClientOptions())
 * @method    HttpClientResponse  mustTrace(Stringable|string $url, HttpClientOptions $options = new HttpClientOptions())
 * @property  HttpClientOptions   $options
 *
 * @since  2.1
 */
class HttpClient implements HttpClientInterface, AsyncHttpClientInterface
{
    use EventAwareTrait;
    use OptionAccessTrait;

    protected ?AsyncTransportInterface $asyncTransport = null;

    protected TransportInterface $transport;

    /**
     * create
     *
     * @param  array|HttpClientOptions  $options
     * @param  TransportInterface|null  $transport
     *
     * @return  static
     *
     * @since  3.5.19
     */
    public static function create(
        array|HttpClientOptions $options = new HttpClientOptions(),
        ?TransportInterface $transport = null,
    ): static {
        $options = HttpClientOptions::wrap($options);

        return new static($options, $transport);
    }

    /**
     * Class init.
     *
     * @param  array|HttpClientOptions  $options    The options of this client object.
     * @param  TransportInterface|null  $transport  The Transport handler, default is CurlTransport.
     */
    public function __construct(
        array|HttpClientOptions $options = new HttpClientOptions(),
        ?TransportInterface $transport = null,
    ) {
        $this->prepareOptions(
            [],
            HttpClientOptions::wrap($options),
        );

        $this->transport = $transport ?? new CurlTransport();
    }

    /**
     * Download file to target path.
     *
     * @param  Stringable|RequestInterface|string  $url  The URL to request, may be string or Uri object.
     * @param  string|                             $dest     The dest file path can be a StreamInterface.
     * @param  mixed                    $body     The request body data, can be an array of POST data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  HttpClientResponse
     */
    public function download(
        Stringable|RequestInterface|string $url,
        string $dest,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        $options = $this->mergeOptions($options);

        if ($url instanceof RequestInterface) {
            $request = $this->hydrateRequest(
                $url,
                $url->getMethod(),
                $url->getRequestTarget(),
                $url->getBody() ?? $body,
                $options,
            );
        } else {
            $request = $this->hydrateRequest(new Request(), 'GET', $url, $body, $options);
        }

        $transport = $this->getTransport();

        if (!$transport::isSupported()) {
            throw new RangeException(get_class($transport) . ' driver not supported.');
        }

        return HttpClientResponse::from($transport->download($request, $dest));
    }

    /**
     * Send a request to remote.
     *
     * The client options are applied as defaults, headers already set on the request are not overridden.
     *
     * @param  RequestInterface        $request           The Psr Request object.
     * @param  array|TransportOptions  $transportOptions
     *
     * @return  HttpClientResponse
     *
     * @throws  HttpRequestException
     */
    public function sendRequest(
        RequestInterface $request,
        array|TransportOptions $transportOptions = new TransportOptions(),
    ): HttpClientResponse {
        $transportOptions = TransportOptions::wrap($transportOptions);

        $transport = $this->getTransport();

        if (!$transport::isSupported()) {
            throw new RangeException(get_class($transport) . ' driver not supported.');
        }

        // Already merged means the request and options were prepared by request().
        if (!$transportOptions->optionMerged) {
            $request = $this->applyRequestDefaults($request);
            $transportOptions = $this->applyTransportDefaults($transportOptions);
        }

        return $transport->request($request, $transportOptions);
    }

    protected function applyRequestDefaults(RequestInterface $request): RequestInterface
    {
        foreach ($this->options->headers ?? [] as $name => $value) {
            if (!$request->hasHeader((string) $name)) {
                $request = $request->withHeader((string) $name, $value);
            }
        }

        $baseUri = $this->getBaseUri();
        $target = $request->getRequestTarget();

        if ($baseUri !== '' && $request->getUri()->getHost() === '' && !AbstractTransport::isAbsoluteUrl($target)) {
            $url = rtrim($baseUri, '/') . '/' . ltrim($target, '/');

            $request = $request
                ->withUri(new Uri($url), $request->hasHeader('Host'))
                ->withRequestTarget($url);
        }

        return $request;
    }

    protected function applyTransportDefaults(TransportOptions $options): TransportOptions
    {
        $client = $this->options;

        $defaults = TransportOptions::wrap($client->transport ?? [], true)
            ->merge(
                [
                    'files' => $client->files,
                    'timeout' => $client->timeout,
                    'userAgent' => $client->userAgent,
                    'certpath' => $client->certpath,
                    'progress' => $client->progress,
                    'maxResponseSize' => $client->maxResponseSize,
                    'writeStream' => $client->writeStream,
                    'writeHandler' => $client->writeHandler,
                ],
                ignoreNulls: true,
            );

        $merged = $options->withDefaults($defaults, true);

        // These are not nullable, so disabling them on any level takes effect.
        $merged->verifyPeer = $options->verifyPeer && $defaults->verifyPeer && $client->verifyPeer;
        $merged->followLocation = $options->followLocation && $defaults->followLocation && $client->followLocation;

        return $merged;
    }

    /**
     * Method to send the OPTIONS command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function options(
        Stringable|string $url,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('OPTIONS', $url, null, $options);
    }

    /**
     * Method to send the HEAD command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function head(
        Stringable|string $url,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('HEAD', $url, null, $options);
    }

    /**
     * Method to send the GET command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function get(
        Stringable|string $url,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('GET', $url, null, $options);
    }

    /**
     * Method to send the POST command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  mixed                    $body     Either an associative array or a string to be sent with the request.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function post(
        Stringable|string $url,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('POST', $url, $body, $options);
    }

    /**
     * Method to send the PUT command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  mixed                    $body     Either an associative array or a string to be sent with the request.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function put(
        Stringable|string $url,
        mixed $body,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('PUT', $url, $body, $options);
    }

    /**
     * Method to send the DELETE command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  mixed                    $body     Either an associative array or a string to be sent with the request.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function delete(
        Stringable|string $url,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('DELETE', $url, $body, $options);
    }

    /**
     * Method to send the TRACE command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function trace(
        Stringable|string $url,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('TRACE', $url, null, $options);
    }

    /**
     * Method to send the PATCH command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  mixed                    $body     Either an associative array or a string to be sent with the request.
     * @param  array|HttpClientOptions  $options  An array of name-value pairs to include in the header of the request.
     *
     * @return  HttpClientResponse
     *
     * @since   2.1
     */
    public function patch(
        Stringable|string $url,
        mixed $body,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('PATCH', $url, $body, $options);
    }

    /**
     * Method to send the QUERY command to the server.
     *
     * @param  Stringable|string        $url      Path to the resource.
     * @param  mixed                    $body     The query content.
     * @param  array|HttpClientOptions  $options  The request options.
     *
     * @return  HttpClientResponse
     */
    public function query(
        Stringable|string $url,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('QUERY', $url, $body, $options);
    }

    public function connect(
        Stringable|string $url,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        return $this->request('CONNECT', $url, null, $options);
    }

    /**
     * Send a request and throw an HttpRequestException if the response status is not successful.
     *
     * @param  string                   $method   The HTTP method.
     * @param  Stringable|string        $url      The URL to request.
     * @param  mixed                    $body     The request body data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  HttpClientResponse
     *
     * @throws  HttpRequestException
     */
    public function mustRequest(
        string $method,
        Stringable|string $url,
        mixed $body = null,
        HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        $response = $this->request($method, $url, $body, $options);
        $response->throwIfError();

        return $response;
    }

    /**
     * Method to get property Transport
     *
     * @return  TransportInterface
     */
    public function getTransport(): TransportInterface
    {
        foreach ($this->getOptions()['transport'] ?? [] as $key => $value) {
            $this->transport->setOption((string) $key, $value);
        }

        return $this->transport;
    }

    /**
     * Method to set property transport
     *
     * @param  TransportInterface  $transport
     *
     * @return  static  Return self to support chaining.
     * @codeCoverageIgnore
     */
    public function setTransport(TransportInterface $transport): static
    {
        $this->transport = $transport;

        return $this;
    }

    /**
     * Create Request object.
     *
     * @param  string                   $method   The method type.
     * @param  Stringable|string        $url      The URL to request, may be string or Uri object.
     * @param  mixed                    $body     The request body data, can be an array of POST data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  RequestInterface
     *
     * @since  3.5.6
     */
    public static function createRequest(
        string $method,
        Stringable|string $url,
        mixed $body = '',
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): RequestInterface {
        return static::prepareRequest(new Request(), $method, $url, $body, $options);
    }

    /**
     * Prepare Request object.
     *
     * @param  RequestInterface         $request  The Psr Request object.
     * @param  string                   $method   The method type.
     * @param  Stringable|string        $url      The URL to request, may be string or Uri object.
     * @param  mixed                    $body     The request body data, can be an array of POST data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  RequestInterface
     *
     * @since  3.5.6
     */
    public static function prepareRequest(
        RequestInterface $request,
        string $method,
        Stringable|string $url,
        mixed $body = '',
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): RequestInterface {
        $options = HttpClientOptions::wrap($options);

        if ($options->vars) {
            $url = uri_prepare($url, $options->vars);
        }

        if ($options->params) {
            // Merge params into URL.
            $uri = Uri::wrap((string) $url);

            foreach ($options->params as $k => $v) {
                $uri = $uri->withVar($k, $v);
            }

            $url = (string) $uri;
        }

        $url = (string) $url;

        $request = $request
            ->withRequestTarget($url)
            ->withMethod($method);

        // Override with this method
        foreach ($options->headers ?? [] as $key => $value) {
            $request = $request->withHeader($key, $value);
        }

        // If not GET, convert data to query string.
        if (is_scalar($body) || $body === null) {
            $body = Stream::fromString((string) $body);
        } elseif (is_resource($body)) {
            $body = new Stream($body);
        } elseif ($body instanceof FormData) {
            $body = new RequestBodyStream($body->dump(true));
        } elseif (!$body instanceof StreamInterface) {
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/json; charset=utf-8');
            }

            $body = Stream::fromString(json_encode($body));
        }

        return $request->withBody($body);
    }

    public function prepareRequestUri(Stringable|string $url): string
    {
        $url = (string) $url;

        if (UriHelper::isAbsolute($url)) {
            return $url;
        }

        if ($base = $this->getBaseUri()) {
            $url = $base . $url;
        }

        return $url;
    }

    /**
     * Request a remote server.
     *
     * This method will build a Request object and use send() method to send request.
     *
     * @param  string                   $method   The method type.
     * @param  Stringable|string        $url      The URL to request, may be string or Uri object.
     * @param  mixed                    $body     The request body data, can be an array of POST data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  HttpClientResponse
     */
    public function request(
        string $method,
        Stringable|string $url,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): HttpClientResponse {
        $options = $this->mergeOptions($options);

        $request = $this->hydrateRequest(new Request(), $method, $url, $body, $options);

        $transportOptions = TransportOptions::fromHttpClientOptions($options);

        try {
            $response = $this->sendRequest($request, $transportOptions);

            $httpClient = $this;

            $event = $this->emit(
                new AfterRequestEvent(
                    httpClient: $httpClient,
                    request: $request,
                    response: $response,
                ),
            );

            return HttpClientResponse::fromHttpClient($request, $event->response, fn() => $this->toCurlCmd($request));
        } catch (HttpRequestException $e) {
            $e->setCurlCmdCallback(fn() => $this->toCurlCmd($request));

            throw $e;
        }
    }

    public function hydrateRequest(
        RequestInterface $request,
        string $method,
        Stringable|string $url,
        mixed $body = '',
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): RequestInterface {
        $options = HttpClientOptions::wrap($options);

        $url = (string) $url;

        $event = $this->emit(
            new BeforeRequestEvent(
                httpClient: $this,
                method: $method,
                url: $url,
                body: $body,
                options: $options,
            ),
        );

        $options = $event->options->withDefaults($this->options, true);
        $url = $this->prepareRequestUri($event->url);

        $method = $event->method;
        $body = $event->body;

        return static::prepareRequest($request, $method, $url, $body, $options);
    }

    /**
     * Request a remote server.
     *
     * This method will build a Request object and use send() method to send request.
     *
     * @param  string                   $method   The method type.
     * @param  Stringable|string        $url      The URL to request, may be string or Uri object.
     * @param  mixed                    $body     The request body data, can be an array of POST data.
     * @param  array|HttpClientOptions  $options  The options array.
     *
     * @return  PromiseInterface|mixed
     */
    public function requestAsync(
        string $method,
        Stringable|string $url,
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): mixed {
        $request = $this->hydrateRequest(new Request(), $method, $url, $body, $options);

        return $this->sendAsyncRequest($request);
    }

    #[\NoDiscard]
    public function withBaseUri(string|Stringable $uri): static
    {
        $new = clone $this;
        $new->options->baseUri = (string) $uri;

        return $new;
    }

    public function getBaseUri(): string
    {
        return (string) $this->options->baseUri;
    }

    #[\NoDiscard]
    public function withOptions(array|HttpClientOptions $options = new HttpClientOptions(), bool $merge = false): static
    {
        $options = HttpClientOptions::wrap($options);

        $new = clone $this;

        if ($merge) {
            $new->options = $options->withDefaults($new->options, true);
        } else {
            $new->options = $options;
        }

        return $new;
    }

    #[\NoDiscard]
    public function withDefaultHeader(string $name, string|array $value): static
    {
        $new = clone $this;

        $new->options->headers[$name] = $value;

        return $new;
    }

    #[\NoDiscard]
    public function withDefaultHeaders(array $headers, bool $merge = false): static
    {
        $new = clone $this;

        if ($merge) {
            $new->options->headers = array_merge(
                $new->options->headers ?? [],
                $headers,
            );
        } else {
            $new->options->headers = $headers;
        }

        return $new;
    }

    #[\NoDiscard]
    public function withOption(string $key, mixed $value): static
    {
        $new = clone $this;
        $new->options->merge([$key => $value]);

        return $new;
    }

    public function __clone()
    {
        $this->transport = clone $this->getTransport();
        $this->dispatcher = clone $this->getEventDispatcher();
        $this->options = clone $this->options;
    }

    public function __call(string $name, array $args)
    {
        if (str_ends_with(strtolower($name), 'async')) {
            $method = substr($name, 0, -5);

            if (method_exists($this, $method)) {
                $ref = new ReflectionMethod($this, $method);

                if (count($ref->getParameters()) >= 3) {
                    $promise = $this->requestAsync(strtoupper($method), ...$args);
                } else {
                    $promise = $this->requestAsync(strtoupper($method), $args[0] ?? '', null, $args[1] ?? []);
                }

                return $promise;
            }
        }

        if (str_starts_with($name, 'must')) {
            $method = lcfirst(substr($name, 4));

            if (method_exists($this, $method)) {
                $ref = new ReflectionMethod($this, $method);

                if (count($ref->getParameters()) >= 3) {
                    // Methods with body: post, put, delete, patch …
                    return $this->mustRequest(
                        strtoupper($method),
                        $args[0] ?? '',
                        $args[1] ?? null,
                        HttpClientOptions::wrap($args[2] ?? []),
                    );
                } else {
                    // Methods without body: get, head, options, trace …
                    return $this->mustRequest(
                        strtoupper($method),
                        $args[0] ?? '',
                        null,
                        HttpClientOptions::wrap($args[1] ?? []),
                    );
                }
            }
        }

        throw ExceptionFactory::badMethodCall($name);
    }

    /**
     * sendAsyncRequest
     *
     * @param  RequestInterface  $request
     *
     * @return  PromiseInterface|mixed
     */
    public function sendAsyncRequest(RequestInterface $request): mixed
    {
        return $this->getAsyncTransport()->sendRequest($request);
    }

    /**
     * @return  AsyncTransportInterface
     */
    public function getAsyncTransport(): AsyncTransportInterface
    {
        $transport = $this->getTransport();

        if (!$transport instanceof CurlTransport) {
            throw new DomainException('Async request only support CurlTransport now.');
        }

        return $this->asyncTransport
            ??= new MultiCurlTransport([], $transport);
    }

    /**
     * @param  AsyncTransportInterface|null  $asyncTransport
     *
     * @return  static  Return self to support chaining.
     * @codeCoverageIgnore
     */
    public function setAsyncTransport(?AsyncTransportInterface $asyncTransport): static
    {
        $this->asyncTransport = $asyncTransport;

        return $this;
    }

    public static function uploadFile(
        string $filename,
        ?string $mimeType = null,
        ?string $postname = null,
    ): HttpUploadFile {
        return new HttpUploadFile($filename, $mimeType, $postname);
    }

    public static function uploadFileData(
        string $data,
        ?string $mimeType = null,
        ?string $postname = null,
    ): HttpUploadStringFile {
        return new HttpUploadStringFile($data, $mimeType, $postname);
    }

    /**
     * @param  mixed        $stream
     * @param  string|null  $mimeType
     * @param  string|null  $postname
     *
     * @return  HttpUploadStream
     */
    public static function uploadFileStream(
        mixed $stream,
        ?string $mimeType = null,
        ?string $postname = null,
    ): HttpUploadStream {
        return new HttpUploadStream($stream, $mimeType, $postname);
    }

    public static function formData(
        mixed $data,
    ): FormData {
        return FormData::wrap($data);
    }

    public function toCurlCmd(
        string|RequestInterface $requestOrMethod,
        Stringable|string $url = '',
        mixed $body = null,
        array|HttpClientOptions $options = new HttpClientOptions(),
    ): string {
        $options = HttpClientOptions::wrap($options);

        if (!$requestOrMethod instanceof RequestInterface) {
            $request = $this->hydrateRequest(new Request(), $requestOrMethod, $url, $body, $options);
        } else {
            $request = $requestOrMethod;
        }

        $forceMultipart = false;
        $request = CurlTransport::prepareBody($request, $forceMultipart);
        $request = CurlTransport::prepareHeaders($request, $forceMultipart);

        $quote = static fn(string $str): string => "'" . str_replace("'", "'\\''", $str) . "'";

        $curl[] = sprintf(
            'curl --location --request %s %s',
            $request->getMethod(),
            $quote($request->getRequestTarget() ?: (string) $request->getUri()),
        );

        $contentType = $request->getHeaderLine('Content-Type');
        $isFormUrlEncode = str_contains($contentType, 'application/x-www-form-urlencoded');

        foreach (HeaderHelper::toHeaderLines($request->getHeaders()) as $headerLine) {
            if (str_starts_with(strtolower($headerLine), 'host:')) {
                continue;
            }

            $curl[] = '--header ' . $quote($headerLine);
        }

        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $data = (string) $body;

        if ($data !== '') {
            if (is_json($data)) {
                $curl[] = '--data-raw ' . $quote($data);
            } elseif ($isFormUrlEncode) {
                foreach (explode('&', $data) as $value) {
                    $curl[] = '--data-urlencode ' . $quote(urldecode($value));
                }
            } else {
                foreach (explode('&', $data) as $value) {
                    $curl[] = '--form ' . $quote(urldecode($value));
                }
            }
        }

        return implode(
            " \\\n",
            $curl,
        );
    }

    public function mergeOptions(HttpClientOptions|array $options): HttpClientOptions
    {
        return HttpClientOptions::wrap($options)->withDefaults($this->options, true);
    }
}
