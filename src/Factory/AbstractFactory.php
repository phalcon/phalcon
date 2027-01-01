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

namespace Phalcon\Factory;

use Exception;
use Phalcon\Contracts\Factory\FactoryTypes;

use function array_merge;
use function array_replace;

/**
 * @phpstan-import-type factory_services from FactoryTypes
 */
abstract class AbstractFactory
{
    /**
     * @phpstan-var factory_services
     */
    protected array $mapper = [];

    /**
     * Returns the exception class for the factory
     *
     * @return class-string<Exception>
     */
    abstract protected function getExceptionClass(): string;

    /**
     * Checks if a service exists and throws an exception
     */
    protected function getService(string $name): mixed
    {
        if (!isset($this->mapper[$name])) {
            $exception = $this->getExceptionClass();
            // The constructor of the exception class must accept the message.
            // @mago-expect analysis:unsafe-instantiation
            throw new $exception(
                "Service " . $name . " is not registered"
            );
        }

        return $this->mapper[$name];
    }

    /**
     * Returns the adapters for the factory
     *
     * @phpstan-return factory_services
     */
    abstract protected function getServices(): array;

    /**
     * Initialize services/add new services
     *
     * @phpstan-param factory_services $services
     */
    protected function init(array $services = []): void
    {
        $adapters     = array_merge($this->getServices(), $services);
        $this->mapper = array_replace($this->mapper, $adapters);
    }
}
