<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phalcon\Http;

use DateTime;
use DateTimeZone;
use Phalcon\Di\Di;
use Phalcon\Di\DiInterface;
use Phalcon\Di\InjectionAwareInterface;
use Phalcon\Events\EventsAwareInterface;
use Phalcon\Events\Traits\EventsAwareTrait;
use Phalcon\Http\Message\ResponseStatusCodeInterface;
use Phalcon\Http\Response\CookiesInterface;
use Phalcon\Http\Response\Exception;
use Phalcon\Http\Response\Exceptions\NonStandardStatusCodeRequiresMessage;
use Phalcon\Http\Response\Exceptions\ResponseAlreadySent;
use Phalcon\Http\Response\Exceptions\UrlServiceUnavailable;
use Phalcon\Http\Response\Headers;
use Phalcon\Http\Response\HeadersInterface;
use Phalcon\Http\Traits\StatusPhrasesTrait;
use Phalcon\Mvc\Url\UrlInterface;
use Phalcon\Mvc\ViewInterface;
use Phalcon\Support\Helper\File\Basename;
use Phalcon\Support\Helper\Json\Encode;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\InfoTrait;
use Phalcon\Traits\Php\UrlTrait;
use Stringable;

use function addcslashes;
use function array_keys;
use function is_string;
use function mb_detect_encoding;
use function mb_detect_order;
use function preg_match;
use function readfile;
use function strlen;
use function substr;

// @todo this will also be removed when traits are available

/**
 * Part of the HTTP cycle is return responses to the clients.
 * Phalcon\HTTP\Response is the Phalcon component responsible to achieve this
 * task. HTTP responses are usually composed by headers and body.
 *
 *```php
 * $response = new \Phalcon\Http\Response();
 *
 * $response->setStatusCode(200, "OK");
 * $response->setContent("<html><body>Hello</body></html>");
 *
 * $response->send();
 *```
 */
class Response implements ResponseInterface, InjectionAwareInterface, EventsAwareInterface, ResponseStatusCodeInterface
{
    use EventsAwareTrait;
    use InfoTrait;
    use StatusPhrasesTrait;
    use UrlTrait;
    use WeakTypesTrait;

    private const DATETIME_FORMAT = 'D, d M Y H:i:s';

    protected DiInterface | null $container = null;

    protected string | null $content        = null;

    protected ?CookiesInterface $cookies    = null;

    protected Encode $encode;

    protected string | null $file = null;

    protected Headers $headers;

    protected bool $sent = false;

    /**
     * Constructor
     *
     * @throws Exception
     */
    public function __construct(
        string | null $content = null,
        mixed $code = null,
        mixed $status = null
    ) {
        // A Phalcon\Http\Response\Headers bag is temporary used to manage
        // the headers before sent them to the client
        $this->headers = new Headers();
        $this->encode  = new Encode();

        if (null !== $content) {
            $this->setContent($content);
        }

        /**
         * As in cphalcon: the code is given to setStatusCode() in weak mode,
         * and a status that is not null is cast to string
         */
        if (null !== $code) {
            /** @var scalar|Stringable|null $message */
            $message = $status;

            self::weakCallMethod(
                $this,
                'setStatusCode',
                [$code, null === $message ? null : (string) $message]
            );
        }
    }

    /**
     * Appends a string to the HTTP response body
     */
    public function appendContent(mixed $content): ResponseInterface
    {
        /** @var scalar|Stringable|null $appended */
        $appended = $content;

        $this->content = $this->getContent() . $appended;

        return $this;
    }

    /**
     * Gets the HTTP response body
     */
    public function getContent(): string
    {
        // Type cast is required here to satisfy the interface
        return (string) $this->content;
    }

    /**
     * Returns cookies set by the user
     */
    public function getCookies(): CookiesInterface
    {
        /** @var CookiesInterface $cookies */
        $cookies = $this->cookies;

        return $cookies;
    }

    /**
     * Returns the internal dependency injector
     */
    public function getDI(): DiInterface
    {
        $container = $this->container;

        if (null === $container) {
            /** @var DiInterface|null $container */
            $container = Di::getDefault();

            if (null === $container) {
                throw new UrlServiceUnavailable();
            }

            $this->container = $container;
        }

        return $container;
    }

    /**
     * Returns headers set by the user
     */
    public function getHeaders(): HeadersInterface
    {
        return $this->headers;
    }

    /**
     * Returns the reason phrase
     *
     *```php
     * echo $response->getReasonPhrase();
     *```
     */
    public function getReasonPhrase(): string | null
    {
        $statusReasonPhrase = substr((string) $this->headers->get('Status'), 4);

        return $statusReasonPhrase ?: null;
    }

    /**
     * Returns the status code
     *
     *```php
     * echo $response->getStatusCode();
     *```
     */
    public function getStatusCode(): int | null
    {
        $statusCode = substr((string) $this->headers->get('Status'), 0, 3);

        return $statusCode ? (int)$statusCode : null;
    }

    /**
     * Checks if a header exists
     *
     *```php
     * $response->hasHeader("Content-Type");
     *```
     */
    public function hasHeader(string $name): bool
    {
        return $this->headers->has($name);
    }

    /**
     * Check if the response is already sent
     */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * Redirect by HTTP to another action or URL
     *
     *```php
     * // Using a string redirect (internal/external)
     * $response->redirect("posts/index");
     * $response->redirect("https://en.wikipedia.org", true);
     * $response->redirect("http://www.example.com/new-location", true, 301);
     *
     * // Making a redirection based on a named route
     * $response->redirect(
     *     [
     *         "for"        => "index-lang",
     *         "lang"       => "jp",
     *         "controller" => "index",
     *     ]
     * );
     *```
     */
    public function redirect(
        mixed $location = null,
        bool $externalRedirect = false,
        int $statusCode = 302
    ): ResponseInterface {
        if (empty($location)) {
            $location = '';
        }

        $header = null;
        if (true === $externalRedirect) {
            $header = $location;
        } else {
            /**
             * A local redirect (externalRedirect = false) must not honor an
             * absolute or protocol-relative target, otherwise a request-derived
             * value such as "//evil.tld" or "http://evil.tld" becomes an open
             * redirect (CWE-601). Drop such a target and route through the local
             * url service instead. Browsers read a backslash as a slash, and
             * remove control characters and a space at the start.
             */
            if (
                is_string($location) &&
                preg_match('~^(?:[a-z][a-z0-9+.\-]*:|//| |[^?#]*[\\\\\x00-\x1F\x7F])~i', $location)
            ) {
                $location = '';
            }
        }

        $container = $this->getDI();

        if (empty($header)) {
            /** @var UrlInterface $url */
            $url    = $container->getShared('url');
            $header = $url->get($location);

            /**
             * A parameter of a named route can also have such a character
             */
            if (!$externalRedirect && preg_match('~^[^?#]*[\\\\\x00-\x1F\x7F]~', $header)) {
                $header = $url->get('');
            }
        }

        if (true === $container->has('view')) {
            $view = $container->getShared('view');

            if ($view instanceof ViewInterface) {
                $view->disable();
            }
        }

        /**
         * The HTTP status is 302 by default, a temporary redirection
         */
        if ($statusCode < 300 || $statusCode > 308) {
            $statusCode = 302;
        }

        $this->setStatusCode($statusCode);

        /**
         * Change the current location using 'Location'
         */
        $this->setHeader('Location', $header);

        return $this;
    }

    /**
     * Remove a header in the response
     *
     *```php
     * $response->removeHeader("Expires");
     *```
     */
    public function removeHeader(string $name): ResponseInterface
    {
        $this->headers->remove($name);

        return $this;
    }

    /**
     * Resets all the established headers
     */
    public function resetHeaders(): ResponseInterface
    {
        $this->headers->reset();

        return $this;
    }

    /**
     * Prints out HTTP response to the client
     */
    public function send(): ResponseInterface
    {
        if (true === $this->sent) {
            throw new ResponseAlreadySent();
        }

        /** @var ResponseInterface $response */
        $response = $this->sendHeaders();

        $response->sendCookies();

        /**
         * Output the response body
         */
        if (null !== $this->content) {
            echo $this->content;
        } else {
            if (is_string($this->file) && strlen($this->file)) {
                readfile($this->file);
            }
        }

        $this->sent = true;

        return $this;
    }

    /**
     * Sends cookies to the client
     */
    public function sendCookies(): ResponseInterface
    {
        $this->cookies?->send();

        return $this;
    }

    /**
     * Sends headers to the client
     */
    public function sendHeaders(): bool | ResponseInterface
    {
        /**
         * Fire the events only when an events manager is set. With no events
         * manager, fireManagerEvent() does nothing.
         */
        $eventsManager = $this->eventsManager;

        if (null !== $eventsManager && false === $this->fireManagerEvent('response:beforeSendHeaders')) {
            return false;
        }

        /**
         * Send headers
         */
        $result = $this->headers->send();

        if (true === $result && null !== $eventsManager) {
            $this->fireManagerEvent('response:afterSendHeaders');
        }

        return $this;
    }

    /**
     * Sets Cache headers to use HTTP cache
     *
     *```php
     * $this->response->setCache(60);
     *```
     */
    public function setCache(int $minutes): ResponseInterface
    {
        $date = new DateTime();

        $date->modify('+' . $minutes . ' minutes');

        $this->setExpires($date);
        $this->setHeader('Cache-Control', 'max-age=' . ($minutes * 60));

        return $this;
    }

    /**
     * Sets HTTP response body
     *
     *```php
     * $response->setContent("<h1>Hello!</h1>");
     *```
     */
    public function setContent(string $content): ResponseInterface
    {
        $this->content = $content;

        return $this;
    }

    /**
     * Sets the response content-length
     *
     *```php
     * $response->setContentLength(2048);
     *```
     */
    public function setContentLength(int $contentLength): ResponseInterface
    {
        $this->setHeader('Content-Length', $contentLength);

        return $this;
    }

    /**
     * Sets the response content-type mime, optionally the charset
     *
     *```php
     * $response->setContentType("application/pdf");
     * $response->setContentType("text/plain", "UTF-8");
     *```
     */
    public function setContentType(
        string $contentType,
        string | null $charset = null
    ): ResponseInterface {
        if (null !== $charset) {
            $contentType .= '; charset=' . $charset;
        }

        $this->setHeader('Content-Type', $contentType);

        return $this;
    }

    /**
     * Sets a cookies bag for the response externally
     */
    public function setCookies(CookiesInterface $cookies): ResponseInterface
    {
        $this->cookies = $cookies;

        return $this;
    }

    /**
     * Sets the dependency injector
     */
    public function setDI(DiInterface $container): void
    {
        $this->container = $container;
    }

    /**
     * Set a custom ETag
     *
     *```php
     * $response->setEtag(
     *     md5(
     *         time()
     *     )
     * );
     *```
     */
    public function setEtag(string $etag): ResponseInterface
    {
        $this->setHeader('Etag', $etag);

        return $this;
    }

    /**
     * Sets an Expires header in the response that allows to use the HTTP cache
     *
     *```php
     * $this->response->setExpires(
     *     new DateTime()
     * );
     *```
     */
    public function setExpires(DateTime $datetime): ResponseInterface
    {
        $date = clone $datetime;

        /**
         * All the expiration times are sent in UTC
         * Change the timezone to UTC
         */
        $date->setTimezone(new DateTimeZone('UTC'));

        /**
         * The 'Expires' header set this info
         */
        $this->setHeader(
            'Expires',
            $date->format(self::DATETIME_FORMAT) . ' GMT'
        );

        return $this;
    }

    /**
     * Sets an attached file to be sent at the end of the request
     */
    public function setFileToSend(
        string $filePath,
        mixed $attachmentName = null,
        bool $attachment = true
    ): ResponseInterface {
        $basePathEncoding = 'ASCII';

        if (!is_string($attachmentName)) {
            $basePath = (new Basename())($filePath);
        } else {
            $basePath = $attachmentName;
        }
        if (true === $attachment) {
            // mbstring is a non-default extension
            if ($this->phpFunctionExists('mb_detect_encoding')) {
                /** @var string $basePathEncoding */
                $basePathEncoding = mb_detect_encoding(
                    $basePath,
                    mb_detect_order(),
                    true
                );
            }

            $this
                ->setRawHeader('Content-Description: File Transfer')
                ->setRawHeader('Content-Type: application/octet-stream')
                ->setRawHeader('Content-Transfer-Encoding: binary')
            ;

            // According RFC2231 section-7, non-ASCII header param must add an
            // extended one to indicate charset
            if ('ASCII' !== $basePathEncoding) {
                $basePath = $this->phpRawUrlEncode($basePath);
                /** @var string $lowerEncoding */
                $lowerEncoding = self::weakCallArray('strtolower', [$basePathEncoding]);
                $this->setRawHeader(
                    'Content-Disposition: attachment; filename='
                    . $basePath
                    . "; filename*="
                    . $lowerEncoding
                    . "''"
                    . $basePath
                );
            } else {
                // According RFC2045 section-5.1, header param value contains
                // special chars must be as quoted-string. Always quote value
                // is accepted because the special chars is a large list.
                // According RFC822 appendix-D, CR "\" <"> must to be quoted
                // in syntax rule of quoted-string
                $basePath = addcslashes($basePath, "\15\17\\\"");
                $this->setRawHeader(
                    'Content-Disposition: attachment; filename="'
                    . $basePath . '"'
                );
            }
        }

        $this->file = $filePath;

        return $this;
    }

    /**
     * Overwrites a header in the response
     *
     *```php
     * $response->setHeader("Content-Type", "text/plain");
     *```
     */
    public function setHeader(string $name, mixed $value): ResponseInterface
    {
        /** @var scalar|Stringable|null $headerValue */
        $headerValue = $value;

        $this->headers->set($name, (string) $headerValue);

        return $this;
    }

    /**
     * Sets a headers bag for the response externally
     */
    public function setHeaders(HeadersInterface $headers): ResponseInterface
    {
        /** @var Headers $bag */
        $bag  = $headers;
        $data = $bag->toArray();

        foreach ($data as $name => $value) {
            self::weakCallMethod($this->headers, 'set', [$name, (string) $value]);
        }

        return $this;
    }

    /**
     * Sets HTTP response body. The parameter is automatically converted to JSON
     * and also sets default header: Content-Type: "application/json; charset=UTF-8"
     *
     *```php
     * $response->setJsonContent(
     *     [
     *         "status" => "OK",
     *     ]
     * );
     *```
     */
    public function setJsonContent(
        mixed $content,
        int $jsonOptions = 0,
        int $depth = 512
    ): ResponseInterface {
        /** @var int<1, max> $jsonDepth */
        $jsonDepth = $depth;

        $this
            ->setContentType('application/json')
            ->setContent($this->encode->__invoke($content, $jsonOptions, $jsonDepth))
        ;

        return $this;
    }

    /**
     * Sets Last-Modified header
     *
     *```php
     * $this->response->setLastModified(
     *     new DateTime()
     * );
     *```
     */
    public function setLastModified(DateTime $datetime): ResponseInterface
    {
        $date = clone $datetime;

        /**
         * All the Last-Modified times are sent in UTC
         * Change the timezone to UTC
         */
        $date->setTimezone(new DateTimeZone('UTC'));

        /**
         * The 'Last-Modified' header sets this info
         */
        $this->setHeader(
            'Last-Modified',
            $date->format(self::DATETIME_FORMAT) . ' GMT'
        );

        return $this;
    }

    /**
     * Sends a Not-Modified response
     */
    public function setNotModified(): ResponseInterface
    {
        $this->setStatusCode(304, 'Not modified');

        return $this;
    }

    /**
     * Send a raw header to the response
     *
     *```php
     * $response->setRawHeader("HTTP/1.1 404 Not Found");
     *```
     */
    public function setRawHeader(string $header): ResponseInterface
    {
        $this->headers->setRaw($header);

        return $this;
    }

    /**
     * Sets the HTTP response code
     *
     *```php
     * $response->setStatusCode(404, "Not Found");
     *```
     */
    public function setStatusCode(
        int $code,
        string | null $message = null
    ): ResponseInterface {
        $currentHeadersRaw = array_keys($this->headers->toArray());

        /**
         * We use HTTP/1.1 instead of HTTP/1.0
         *
         * Before that we would like to unset any existing HTTP/x.y headers
         */
        foreach ($currentHeadersRaw as $key) {
            if (self::weakCallArray('str_contains', [$key, 'HTTP/'])) {
                $this->headers->remove($key);
            }
        }

        // if an empty message is given we try and grab the default for this
        // status code. If a default does not exist, stop here.
        if (null === $message) {
            // See: https://www.iana.org/assignments/http-status-codes/http-status-codes.xhtml
            $statusCodes = $this->getPhrases();
            if (!isset($statusCodes[$code])) {
                throw new NonStandardStatusCodeRequiresMessage();
            }

            $message = $statusCodes[$code];
        }

        $this->headers->setRaw('HTTP/1.1 ' . $code . ' ' . $message);

        /**
         * We also define a 'Status' header with the HTTP status
         */
        $this->headers->set('Status', $code . ' ' . $message);

        return $this;
    }
}
