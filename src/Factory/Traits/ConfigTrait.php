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

namespace Phalcon\Factory\Traits;

use Exception;
use Phalcon\Config\ConfigInterface;

use function is_array;

trait ConfigTrait
{
    /**
     * Normalizes the factory configuration. The parameter is `mixed` on
     * purpose: anything that is neither an array nor a `ConfigInterface` is
     * rejected here at runtime.
     *
     * @return array<string, mixed>
     */
    protected function checkConfig(mixed $config): array
    {
        if ($config instanceof ConfigInterface) {
            /** @var array<string, mixed> $converted */
            $converted = $config->toArray();

            return $converted;
        }

        if (!is_array($config)) {
            $exception = $this->getExceptionClass();
            // The constructor of the exception class must accept the message.
            // @mago-expect analysis:unsafe-instantiation
            throw new $exception(
                "Config must be array or Phalcon\\Config\\Config object"
            );
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * Checks if the config has a specific element
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    protected function checkConfigElement(array $config, string $element): array
    {
        if (!isset($config[$element])) {
            $exception = $this->getExceptionClass();
            // The constructor of the exception class must accept the message.
            // @mago-expect analysis:unsafe-instantiation
            throw new $exception(
                "You must provide the '" . $element . "' option in the factory config parameter."
            );
        }

        return $config;
    }

    /**
     * Returns the exception class for the factory
     *
     * @return class-string<Exception>
     */
    abstract protected function getExceptionClass(): string;

    /**
     * Returns the name and the options from the factory configuration. The
     * options are optional, but they must be an array.
     *
     * @return array{mixed, array<array-key, mixed>}
     */
    protected function getNameAndOptions(mixed $config, string $element = 'adapter'): array
    {
        $config = $this->checkConfigElement($this->checkConfig($config), $element);

        // The configuration comes from the user. The next lines check the type.
        // @mago-expect analysis:mixed-assignment
        $options = $config['options'] ?? [];

        if (!is_array($options)) {
            $exception = $this->getExceptionClass();
            // The constructor of the exception class must accept the message.
            // @mago-expect analysis:unsafe-instantiation
            throw new $exception(
                "The 'options' element of the factory config parameter must be an array."
            );
        }

        return [$config[$element], $options];
    }
}
