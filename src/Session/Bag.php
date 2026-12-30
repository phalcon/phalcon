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
use Phalcon\Di\DiInterface;
use Phalcon\Di\InjectionAwareInterface;
use Phalcon\Support\Collection;

use function is_array;

/**
 * This component helps to separate session data into "namespaces". Working by
 * this way you can easily create groups of session variables into the
 * application
 *
 * ```php
 * $user = new \Phalcon\Session\Bag("user");
 *
 * $user->name = "Kimbra Johnson";
 * $user->age  = 22;
 * ```
 *
 * @property DiInterface|null $container
 * @property string           $name
 * @property ManagerInterface $session;
 *
 * @extends Collection<mixed>
 *
 * @phpstan-import-type session_bag_data from SessionTypes
 */
class Bag extends Collection implements BagInterface, InjectionAwareInterface
{
    private DiInterface | null $container = null;

    private string $name;

    private ManagerInterface $session;

    public function __construct(ManagerInterface $session, string $name)
    {
        $this->session = $session;
        $this->name    = $name;

        /**
         * `getDI()` is not part of ManagerInterface; capture the container
         * only when the manager provides one
         */
        if (method_exists($session, 'getDI')) {
            /** @var DiInterface|null $container */
            $container       = $session->getDI();
            $this->container = $container;
        }

        $data = $session->get($name);
        if (!is_array($data)) {
            $data = [];
        }

        parent::__construct($data);
    }

    /**
     * Destroys the session bag
     */
    public function clear(): void
    {
        parent::clear();

        $this->session->remove($this->name);
    }

    /**
     * Returns the DependencyInjector container
     */
    public function getDI(): DiInterface | null
    {
        return $this->container;
    }

    /**
     * Initialize internal array
     *
     * @phpstan-param session_bag_data $data
     */
    public function init(array $data = []): void
    {
        parent::init($data);

        $this->session->set($this->name, $data);
    }

    /**
     * Removes a property from the internal bag
     */
    public function remove(string $element): void
    {
        parent::remove($element);

        $this->session->set($this->name, $this->data);
    }

    /**
     * Sets a value in the session bag
     */
    public function set(string $element, mixed $value): void
    {
        parent::set($element, $value);

        $this->session->set($this->name, $this->data);
    }

    /**
     * Sets the DependencyInjector container
     */
    public function setDI(DiInterface $container): void
    {
        $this->container = $container;
    }

    /**
     * Builds a new bag with the given data. It does not use `replace()`,
     * because `clear()` and `init()` write to the session.
     *
     * @param array<int|string, mixed> $data
     */
    protected function cloneEmpty(array $data = []): static
    {
        $copy            = clone $this;
        $copy->data      = [];
        $copy->lowerKeys = [];

        foreach ($data as $key => $value) {
            $copy->setData((string) $key, $value);
        }

        return $copy;
    }
}
