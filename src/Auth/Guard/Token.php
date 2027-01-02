<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Implementation of this file has been influenced by sinbadxiii/cphalcon-auth
 * @link    https://github.com/sinbadxiii/cphalcon-auth
 */

declare(strict_types=1);

namespace Phalcon\Auth\Guard;

use Phalcon\Auth\Guard\Config\TokenGuardConfig;
use Phalcon\Auth\Internal\ContainerResolver;
use Phalcon\Auth\Internal\Options;
use Phalcon\Contracts\Auth\Adapter\Adapter;
use Phalcon\Contracts\Auth\AuthTypes;
use Phalcon\Contracts\Auth\AuthUser;
use Phalcon\Http\RequestInterface;

/**
 * @phpstan-import-type auth_credentials from AuthTypes
 *
 * @extends AbstractGuard<TokenGuardConfig>
 */
class Token extends AbstractGuard
{
    public function __construct(
        Adapter $adapter,
        protected RequestInterface $request,
        TokenGuardConfig $config,
    ) {
        parent::__construct($adapter, $config);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromOptions(
        Adapter $adapter,
        $container,
        array $options
    ): static {
        return new static(
            $adapter,
            ContainerResolver::resolveCandidate(
                $container,
                $options,
                'request',
                RequestInterface::class,
                'request',
                'Token guard'
            ),
            new TokenGuardConfig(
                Options::requireString($options, 'inputKey', 'token guard'),
                Options::requireString($options, 'storageKey', 'token guard')
            )
        );
    }

    /**
     * Returns the bearer token for the request.
     *
     * Security: for backward compatibility the configured input key is also
     * read from the query string / request body, and is checked before the
     * Authorization header. A token placed in a URL leaks through access logs,
     * browser history and the Referer header (CWE-598) - always send it in the
     * "Authorization: Bearer <token>" header and never as a query parameter.
     * A header-only opt-in is planned for a future major version.
     */
    public function getTokenForRequest(): string | null
    {
        $token = $this->request->get($this->config->getInputKey(), null, null);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $header = (string) $this->request->getHeader('Authorization');
        if ($header !== '' && str_starts_with($header, 'Bearer ')) {
            $bearer = mb_substr($header, 7, null, 'UTF-8');
            if ($bearer !== '') {
                return $bearer;
            }
        }

        return null;
    }

    public function setRequest(RequestInterface $request): static
    {
        $this->request = $request;
        $this->user    = null;

        return $this;
    }

    public function user(): AuthUser | null
    {
        if ($this->user !== null) {
            return $this->user;
        }

        $token = $this->getTokenForRequest();
        if ($token === null) {
            return null;
        }

        $found = $this->adapter->retrieveByCredentials([
            $this->config->getStorageKey() => $token,
        ]);

        if ($found !== null) {
            $this->user = $found;
        }

        return $this->user;
    }

    /**
     * @phpstan-param auth_credentials $credentials
     */
    public function validate(array $credentials = []): bool
    {
        $inputKey = $this->config->getInputKey();

        if (!isset($credentials[$inputKey])) {
            return false;
        }

        $token = $credentials[$inputKey];

        // The adapters compare text, and `false` is empty text
        if ($token === '' || $token === false) {
            return false;
        }

        return $this->adapter->retrieveByCredentials([
            $this->config->getStorageKey() => $token,
        ]) !== null;
    }
}
