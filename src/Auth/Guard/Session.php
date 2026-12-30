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

use Phalcon\Auth\Exception;
use Phalcon\Auth\Exceptions\DoesNotImplement;
use Phalcon\Auth\Guard\Config\SessionGuardConfig;
use Phalcon\Auth\Internal\ContainerResolver;
use Phalcon\Auth\Internal\Options;
use Phalcon\Contracts\Auth\Adapter\Adapter;
use Phalcon\Contracts\Auth\Adapter\RememberAdapter;
use Phalcon\Contracts\Auth\AuthRemember;
use Phalcon\Contracts\Auth\AuthTypes;
use Phalcon\Contracts\Auth\AuthUser;
use Phalcon\Contracts\Auth\Guard\BasicAuth;
use Phalcon\Contracts\Auth\Guard\GuardStateful;
use Phalcon\Contracts\Auth\RememberToken;
use Phalcon\Contracts\Time\Clock\Clock;
use Phalcon\Http\RequestInterface;
use Phalcon\Http\Response\CookiesInterface;
use Phalcon\Session\ManagerInterface as SessionManagerInterface;
use Phalcon\Support\Helper\Json\Encode;
use Phalcon\Time\Clock\SystemClock;

/**
 * @phpstan-import-type auth_credentials from AuthTypes
 *
 * @extends AbstractGuard<SessionGuardConfig>
 */
class Session extends AbstractGuard implements GuardStateful, BasicAuth
{
    protected Clock $clock;

    protected bool $viaRemember = false;

    public function __construct(
        Adapter $adapter,
        protected RequestInterface $request,
        protected CookiesInterface $cookies,
        protected SessionManagerInterface $session,
        SessionGuardConfig | null $config = null,
        Clock | null $clock = null,
    ) {
        if (null === $config) {
            $config = new SessionGuardConfig();
        }

        if (null === $clock) {
            $clock = SystemClock::fromUTC();
        }

        $this->clock = $clock;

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
        $rememberTtl = $options['rememberTtl'] ?? null;

        $config = new SessionGuardConfig(
            Options::stringOrNull($options, 'suffix'),
            Options::stringOrNull($options, 'name'),
            Options::stringOrNull($options, 'rememberName'),
            is_scalar($rememberTtl) ? (int) $rememberTtl : null,
            (bool) ($options['rememberSecure'] ?? true),
        );

        /** @var Clock | null $clock */
        $clock = ContainerResolver::resolveOptional(
            $container,
            $options,
            'clock',
            Clock::class,
            'Session guard'
        );

        return new static(
            $adapter,
            ContainerResolver::resolveCandidate(
                $container,
                $options,
                'request',
                RequestInterface::class,
                'request',
                'Session guard'
            ),
            ContainerResolver::resolveCandidate(
                $container,
                $options,
                'cookies',
                CookiesInterface::class,
                'cookies',
                'Session guard'
            ),
            ContainerResolver::resolveCandidate(
                $container,
                $options,
                'session',
                SessionManagerInterface::class,
                'session',
                'Session guard'
            ),
            $config,
            $clock,
        );
    }

    /**
     * @phpstan-param auth_credentials $credentials
     *
     * @throws Exception
     */
    public function attempt(array $credentials = [], bool $remember = false): bool
    {
        if (!$this->validate($credentials)) {
            return false;
        }

        $this->login($this->lastUserAttempted, $remember);

        return true;
    }

    /**
     * @param array<string, mixed> $extraConditions
     *
     * @throws Exception
     */
    public function basic(string $field = 'email', array $extraConditions = []): bool
    {
        if ($this->check()) {
            return true;
        }

        return $this->attemptBasic($field, $extraConditions);
    }

    public function getName(): string
    {
        return $this->config->getName();
    }

    public function getRememberName(): string
    {
        return $this->config->getRememberName();
    }

    /**
     * @throws Exception
     */
    public function login(AuthUser $user, bool $remember = false): void
    {
        $this->fireManagerEvent('auth:beforeLogin', null, false);

        /**
         * Rotate the session id when the privilege level changes
         * (anonymous -> authenticated) to defeat session fixation (CWE-384).
         */
        $this->session->regenerateId();

        $this->session->set($this->getName(), $user->getAuthIdentifier());

        if ($remember) {
            DoesNotImplement::assert(
                $this->adapter,
                RememberAdapter::class,
                'Adapter',
                'RememberAdapter'
            );
            $this->rememberUser($user);
        }

        $this->setUser($user);

        $this->fireManagerEvent('auth:afterLogin', null, false);
    }

    /**
     * @throws Exception
     */
    public function loginById(int | string $id, bool $remember = false): AuthUser | false
    {
        $resolved = $this->adapter->retrieveById($id);
        if ($resolved === null) {
            return false;
        }

        $this->login($resolved, $remember);

        return $resolved;
    }

    public function logout(): void
    {
        $current = $this->user();

        $this->fireManagerEvent('auth:beforeLogout', ['user' => $current], false);

        $recaller = $this->recaller();
        if ($recaller !== null) {
            if ($current instanceof AuthRemember) {
                $token    = $recaller->getToken();
                $tokenRow = $current->getRememberToken($token);
                $tokenRow?->delete();
            }

            /**
             * The cookie can belong to another account (account switch).
             * Remove it whatever the current user is, so the next request
             * cannot promote it back into a session.
             */
            if ($this->cookies->has($this->getRememberName())) {
                $this->cookies->delete($this->getRememberName());
            }
        }

        $this->session->remove($this->getName());

        /**
         * Rotate the session id on logout so the id that was authenticated
         * cannot be reused after sign-out (session fixation / reuse). Matches
         * the rotation done in login().
         */
        $this->session->regenerateId();

        $this->fireManagerEvent('auth:afterLogout', ['user' => $current], false);

        $this->user = null;
    }

    /**
     * @phpstan-param auth_credentials $credentials
     */
    public function once(array $credentials = []): bool
    {
        $this->fireManagerEvent('auth:beforeLogin', null, false);

        if ($this->validate($credentials)) {
            $this->setUser($this->lastUserAttempted);
            $this->fireManagerEvent('auth:afterLogin', null, false);

            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $extraConditions
     */
    public function onceBasic(
        string $field = 'email',
        array $extraConditions = []
    ): AuthUser | false {
        $credentials = $this->basicCredentials($field);
        if ($credentials === null) {
            return false;
        }

        if ($this->once(array_merge($credentials, $extraConditions))) {
            /** @var AuthUser $user (non-null after successful once()) */
            $user = $this->user;

            return $user;
        }

        return false;
    }

    public function user(): AuthUser | null
    {
        if ($this->user !== null) {
            return $this->user;
        }

        $id = $this->session->get($this->getName());
        if (is_int($id) || is_string($id)) {
            $this->user = $this->adapter->retrieveById($id);
        }

        $recaller = $this->recaller();
        if ($this->user === null && $recaller !== null) {
            $fromRecaller = $this->userFromRecaller($recaller);
            if ($fromRecaller !== null) {
                $this->user = $fromRecaller;

                /**
                 * Promotion from the remember cookie is also a privilege
                 * change, so rotate the session id here too (CWE-384).
                 */
                $this->session->regenerateId();
                $this->session->set($this->getName(), $fromRecaller->getAuthIdentifier());
            }
        }

        return $this->user;
    }

    /**
     * @phpstan-param auth_credentials $credentials
     *
     * @phpstan-assert-if-true !null $this->lastUserAttempted
     */
    public function validate(array $credentials = []): bool
    {
        $resolved                = $this->adapter->retrieveByCredentials($credentials);
        $this->lastUserAttempted = $resolved;

        return $this->hasValidCredentials($resolved, $credentials);
    }

    public function viaRemember(): bool
    {
        return $this->viaRemember;
    }

    /**
     * @param array<string, mixed> $extraConditions
     *
     * @throws Exception
     */
    protected function attemptBasic(string $field, array $extraConditions = []): bool
    {
        $credentials = $this->basicCredentials($field);
        if ($credentials === null) {
            return false;
        }

        return $this->attempt(array_merge($credentials, $extraConditions));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function basicCredentials(string $field): ?array
    {
        $basic = $this->request->getBasicAuth();
        if ($basic === null) {
            return null;
        }

        return [
            $field     => $basic['username'],
            'password' => $basic['password'],
        ];
    }

    protected function createRememberToken(AuthUser $user): RememberToken
    {
        /** @var RememberAdapter $adapter */
        $adapter = $this->adapter;

        return $adapter->createRememberToken($user);
    }

    protected function recaller(): ?UserRemember
    {
        if (!$this->cookies->has($this->getRememberName())) {
            return null;
        }

        $raw = $this->cookies->get($this->getRememberName())->getValue();
        if (empty($raw)) {
            return null;
        }

        if (is_string($raw)) {
            return new UserRemember($raw);
        }

        if (!is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        return new UserRemember($raw);
    }

    protected function rememberUser(AuthUser $user): void
    {
        $token = $this->createRememberToken($user);

        $agent   = (string) $this->request->getUserAgent();
        $payload = (new Encode())->__invoke(
            [
                'id'         => $user->getAuthIdentifier(),
                'token'      => $token->getToken(),
                'user_agent' => $agent,
            ],
            JSON_THROW_ON_ERROR
        );

        /**
         * The remember cookie is a bearer credential: keep it off JavaScript
         * (httpOnly) and off plaintext transports (secure) (CWE-1004 /
         * CWE-614). The Secure flag comes from the configuration, not from
         * the request scheme, so a TLS-terminating proxy that reports plain
         * HTTP to the backend cannot downgrade it.
         */
        $this->cookies->set(
            $this->getRememberName(),
            $payload,
            $this->clock->now()->getTimestamp() + $this->config->getRememberTtl(),
            '/',
            $this->config->getRememberSecure(),
            '',
            true
        );
    }

    protected function userFromRecaller(UserRemember $recaller): AuthUser | null
    {
        if (!($this->adapter instanceof RememberAdapter)) {
            return null;
        }

        $id = $recaller->getId();
        if ($id === null) {
            return null;
        }

        /**
         * Compare the stored user agent with the one of the current request,
         * not with the value carried by the cookie itself.
         */
        $resolved = $this->adapter->retrieveByToken(
            $id,
            $recaller->getToken(),
            (string) $this->request->getUserAgent()
        );

        $this->viaRemember = $resolved !== null;

        return $resolved;
    }
}
