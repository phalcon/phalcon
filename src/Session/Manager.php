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

namespace Phalcon\Session;

use Phalcon\Contracts\Session\SessionTypes;
use Phalcon\Di\AbstractInjectionAware;
use Phalcon\Session\Exceptions\InvalidSessionAdapter;
use Phalcon\Session\Exceptions\InvalidSessionId;
use Phalcon\Session\Exceptions\InvalidSessionName;
use Phalcon\Session\Exceptions\SessionAlreadyStarted;
use Phalcon\Session\Exceptions\SessionModificationDenied;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\HeaderTrait;
use Phalcon\Traits\Support\Helper\Arr\GetTrait;
use SessionHandlerInterface;

use function preg_match;
use function session_destroy;
use function session_id;
use function session_name;
use function session_regenerate_id;
use function session_start;
use function session_status;
use function session_write_close;

/**
 * Session manager class
 *
 * @phpstan-import-type session_options from SessionTypes
 */
class Manager extends AbstractInjectionAware implements ManagerInterface
{
    use GetTrait;
    use HeaderTrait;
    use WeakTypesTrait;

    /**
     * The id of the last request is not valid after reset(). The session
     * belongs to the process, so the mark is the same for all managers.
     */
    private static bool $isReset = false;

    private SessionHandlerInterface | null $adapter = null;

    private string $name                            = '';

    /**
     * @var array<string, mixed>
     *
     * @phpstan-var session_options
     */
    private array $options   = [];

    private string $uniqueId = '';

    /**
     * Manager constructor.
     *
     * @phpstan-param session_options $options
     */
    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * Alias: Gets a session variable from an application context
     */
    public function __get(string $key): mixed
    {
        return $this->get($key);
    }

    /**
     * Alias: Check whether a session variable is set in an application context
     */
    public function __isset(string $key): bool
    {
        return $this->has($key);
    }

    /**
     * Alias: Sets a session variable in an application context
     */
    public function __set(string $key, mixed $value): void
    {
        $this->set($key, $value);
    }

    /**
     * Alias: Removes a session variable from an application context
     */
    public function __unset(string $key): void
    {
        $this->remove($key);
    }

    /**
     * Destroy/end a session
     */
    public function destroy(): void
    {
        if (true === $this->exists()) {
            session_destroy();

            $_SESSION = [];
        }
    }

    /**
     * Check whether the session has been started
     */
    public function exists(): bool
    {
        return session_status() === self::SESSION_ACTIVE;
    }

    /**
     * Gets a session variable from an application context
     *
     * @return mixed|null
     */
    public function get(
        string $key,
        mixed $defaultValue = null,
        bool $remove = false
    ): mixed {
        $value = null;

        if ($this->exists()) {
            $uniqueKey = $this->getUniqueKey($key);
            $value     = $this->getArrVal($_SESSION, $uniqueKey, $defaultValue);

            if (true === $remove) {
                unset($_SESSION[$uniqueKey]);
            }
        }

        return $value;
    }

    /**
     * Returns the stored session adapter
     */
    public function getAdapter(): SessionHandlerInterface | null
    {
        return $this->adapter;
    }

    /**
     * Returns the session id
     */
    public function getId(): string
    {
        return self::$isReset ? '' : (string)session_id();
    }

    /**
     * Returns the name of the session
     */
    public function getName(): string
    {
        if ('' === $this->name) {
            $this->name = (string)session_name();
        }

        return $this->name;
    }

    /**
     * Get internal options
     *
     * @phpstan-return session_options
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Check whether a session variable is set in an application context
     */
    public function has(string $key): bool
    {
        if (false === $this->exists()) {
            // To use $_SESSION variable we need to start session first
            return false;
        }

        $uniqueKey = $this->getUniqueKey($key);

        return isset($_SESSION[$uniqueKey]);
    }

    /**
     * Regenerates the session id via `session_regenerate_id()` (when the
     * session is active). The registered save handler persists the data
     * under the new id.
     */
    public function regenerateId(bool $deleteOldSession = true): ManagerInterface
    {
        if (true === $this->exists()) {
            session_regenerate_id($deleteOldSession);
        }

        return $this;
    }

    /**
     * Removes a session variable from an application context
     */
    public function remove(string $key): void
    {
        // To use $_SESSION variable we need to start session first
        if (true === $this->exists()) {
            $uniqueKey = $this->getUniqueKey($key);

            unset($_SESSION[$uniqueKey]);
        }
    }

    /**
     * Ends the session of a request, in a process that serves more than one
     * request. It writes and closes the session. The next start() uses the id
     * of the cookie of the next request, or a new id.
     */
    public function reset(): void
    {
        try {
            session_write_close();
        } finally {
            // Also after an error: the data is not for the next request
            $_SESSION      = [];
            self::$isReset = true;
        }
    }

    /**
     * Sets a session variable in an application context
     */
    public function set(string $key, mixed $value): void
    {
        // To use $_SESSION variable we need to start session first
        if (true === $this->exists()) {
            $uniqueKey = $this->getUniqueKey($key);

            $_SESSION[$uniqueKey] = $value;
        }
    }

    /**
     * Set the adapter for the session
     */
    public function setAdapter(SessionHandlerInterface $adapter): ManagerInterface
    {
        $this->adapter = $adapter;

        return $this;
    }

    /**
     * Set session Id
     *
     * @throws InvalidSessionId
     * @throws SessionAlreadyStarted
     */
    public function setId(string $sessionId): ManagerInterface
    {
        if (true === $this->exists()) {
            throw new SessionAlreadyStarted();
        }

        if (!preg_match('/^[a-zA-Z0-9,-]+$/D', $sessionId)) {
            throw new InvalidSessionId();
        }

        session_id($sessionId);

        self::$isReset = false;

        return $this;
    }

    /**
     * Set the session name. Throw exception if the session has started
     * and do not allow poop names
     *
     * @throws InvalidSessionName
     * @throws SessionModificationDenied
     */
    public function setName(string $name): ManagerInterface
    {
        if (true === $this->exists()) {
            throw new SessionModificationDenied();
        }

        if (
            !preg_match('/^[\p{L}\p{N}_-]+$/u', $name) ||
            preg_match('/^[0-9]+$/', $name)
        ) {
            throw new InvalidSessionName();
        }

        $this->name = $name;

        session_name($name);

        return $this;
    }

    /**
     * Sets session's options
     *
     * @phpstan-param session_options $options
     */
    public function setOptions(array $options): void
    {
        self::weakWrite($this, 'uniqueId', $this->getArrVal($options, 'uniqueId', ''));
        $this->options = $options;
    }

    /**
     * Starts the session (if headers are already sent the session will not be
     * started)
     */
    public function start(): bool
    {
        /**
         * Check if the session exists
         */
        if (true === $this->exists()) {
            return true;
        }

        /**
         * Cannot start this - headers already sent
         */
        if (true === $this->phpHeadersSent()) {
            return false;
        }

        /**
         * Verify that the session cookie value uses the PHP session ID
         * alphabet ([a-zA-Z0-9,-], depending on session.sid_bits_per_character),
         * otherwise we unset the cookie to allow it to be created by
         * session_start().
         */
        $name = $this->getName();
        if (isset($_COOKIE[$name])) {
            /** @var string $value */
            $value = $_COOKIE[$name];
            if (!preg_match("/^[a-zA-Z0-9,-]+$/D", $value)) {
                unset($_COOKIE[$name]);
            }
        }

        if (!($this->adapter instanceof SessionHandlerInterface)) {
            throw new InvalidSessionAdapter();
        }

        /**
         * Register the adapter
         */
        session_set_save_handler($this->adapter);

        /**
         * PHP keeps the id of the last request of this process
         */
        if (true === self::$isReset) {
            /** @var string $sessionId */
            $sessionId = $_COOKIE[$name] ?? '';

            session_id($sessionId);

            self::$isReset = false;
        }

        /**
         * Start the session
         */
        return session_start();
    }

    /**
     * Returns the status of the current session.
     */
    public function status(): int
    {
        return match (session_status()) {
            PHP_SESSION_DISABLED => self::SESSION_DISABLED,
            PHP_SESSION_ACTIVE   => self::SESSION_ACTIVE,
            default              => self::SESSION_NONE,
        };
    }

    /**
     * Returns the key prefixed
     */
    private function getUniqueKey(string $key): string
    {
        $prefix = (!empty($this->uniqueId)) ? $this->uniqueId . '#' : '';

        return $prefix . $key;
    }
}
