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

namespace Phalcon\Config;

use Phalcon\Config\Exceptions\InvalidMergeData;
use Phalcon\Contracts\Config\ConfigTypes;
use Phalcon\Support\Collection;

use function count;
use function explode;
use function is_array;
use function is_object;
use function method_exists;

/**
 * `Phalcon\Config` is designed to simplify the access to, and the use of,
 * configuration data within applications. It provides a nested object property
 * based user interface for accessing this configuration data within application
 * code.
 *
 *```php
 * $config = new \Phalcon\Config\Config(
 *     [
 *         "database" => [
 *             "adapter"  => "Mysql",
 *             "host"     => "localhost",
 *             "username" => "scott",
 *             "password" => "cheetah",
 *             "dbname"   => "test_db",
 *         ],
 *         "phalcon" => [
 *             "controllersDir" => "../app/controllers/",
 *             "modelsDir"      => "../app/models/",
 *             "viewsDir"       => "../app/views/",
 *         ],
 *     ]
 * );
 *```
 *
 * @extends Collection<mixed>
 *
 * @phpstan-import-type config_data from ConfigTypes
 */
class Config extends Collection implements ConfigInterface
{
    public const DEFAULT_PATH_DELIMITER = ".";

    protected string $pathDelimiter = self::DEFAULT_PATH_DELIMITER;

    /**
     * Gets the default path delimiter
     */
    public function getPathDelimiter(): string
    {
        return $this->pathDelimiter;
    }

    /**
     * Merges a configuration into the current one
     *
     *```php
     * $appConfig = new \Phalcon\Config\Config(
     *     [
     *         "database" => [
     *             "host" => "localhost",
     *         ],
     *     ]
     * );
     *
     * $globalConfig->merge($appConfig);
     *```
     *
     * @phpstan-param config_data|ConfigInterface $toMerge
     *
     * @throws Exception
     */
    public function merge(mixed $toMerge): ConfigInterface
    {
        if (is_array($toMerge)) {
            $target = $toMerge;
        } elseif ($toMerge instanceof ConfigInterface) {
            $target = $toMerge->toArray();
        } else {
            throw new InvalidMergeData();
        }

        $source = $this->toArray();

        $this->clear();

        $result = $this->internalMerge($source, $target);

        $this->init($result);

        return $this;
    }

    /**
     * Returns a value from current config using a dot separated path.
     *
     *```php
     * echo $config->path("unknown.path", "default", ".");
     *```
     */
    public function path(
        string $path,
        mixed $defaultValue = null,
        string | null $delimiter = null
    ): mixed {
        if (true === $this->has($path)) {
            return $this->get($path);
        }

        if (empty($delimiter)) {
            $delimiter = $this->pathDelimiter;
        }

        /** @var non-empty-string $delimiter */
        $config = clone $this;
        $index  = 0;
        $keys   = explode($delimiter, $path);
        $last   = count($keys) - 1;

        /**
         * get() gives null for a missing key. Before the last key, a
         * missing key or an empty value gives the default value.
         */
        while ($index < $last) {
            /**
             * A leaf value here means the path goes deeper than the data;
             * it fails the same way in the Zephir implementation.
             *
             * @var ConfigInterface|null $config
             */
            $config = $config->get($keys[$index]);

            if (empty($config)) {
                return $defaultValue;
            }

            $index++;
        }

        $key   = $keys[$last];
        $value = $config->get($key);

        /**
         * get() gives null for a missing key and for a null value. Only a
         * missing key gives the default value.
         */
        if (null === $value && null !== $defaultValue && true !== $config->has($key)) {
            return $defaultValue;
        }

        return $value;
    }

    /**
     * Sets the default path delimiter
     */
    public function setPathDelimiter(string | null $delimiter = null): ConfigInterface
    {
        $this->pathDelimiter = (string) $delimiter;

        return $this;
    }

    /**
     * Converts recursively the object to an array
     *
     *```php
     * print_r(
     *     $config->toArray()
     * );
     *```
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        $results = [];
        $data    = parent::toArray();

        foreach ($data as $key => $value) {
            if (is_object($value) && method_exists($value, 'toArray')) {
                $value = $value->toArray();
            }

            $results[$key] = $value;
        }

        return $results;
    }

    /**
     * Builds a new collection with the given data, carrying over the
     * configuration of the current one. Clone-based instead of
     * constructor-based: adapter subclasses (Ini, Json, Php, Yaml, Grouped)
     * define file-loading constructors that are incompatible with the
     * parent's `(array $data, ...)` signature, so `filter()`, `map()`,
     * `sort()` and `where()` would otherwise fail on any adapter instance.
     *
     * @param array<int|string, mixed> $data
     */
    protected function cloneEmpty(array $data = []): static
    {
        $copy = clone $this;

        if (null === $this->type) {
            $copy->replace($data);

            return $copy;
        }

        $copy->clear();

        /**
         * A nested config checked its values when it was built. Thus only the
         * other values need the type check.
         */
        foreach ($data as $key => $value) {
            $copy->type = $value instanceof ConfigInterface ? null : $this->type;

            $copy->setData((string) $key, $value);
        }

        $copy->type = $this->type;

        return $copy;
    }

    /**
     * Performs a merge recursively
     *
     * @param array<array-key, mixed> $source
     * @param array<array-key, mixed> $target
     *
     * @return array<array-key, mixed>
     */
    final protected function internalMerge(array $source, array $target): array
    {
        foreach ($target as $key => $value) {
            if (
                is_array($value) &&
                isset($source[$key]) &&
                is_array($source[$key])
            ) {
                $source[$key] = $this->internalMerge($source[$key], $value);

                continue;
            }

            $source[$key] = $value;
        }

        return $source;
    }

    /**
     * Sets the collection data
     *
     * Array values become nested Config objects carrying the `insensitive`,
     * `strictNull` and `type` flags of this instance. The `type` guard is
     * applied to leaf values only - arrays are not validated themselves;
     * the nested Config validates its own leaves.
     */
    protected function setData(mixed $element, mixed $value): void
    {
        /**
         * The mixed signature mirrors the untyped Zephir parameter; a
         * collection key is always an int or a string.
         *
         * validateType() does nothing when there is no type.
         *
         * @var int|string $element
         */
        if (!is_array($value) && null !== $this->type) {
            $this->validateType($value);
        }

        $element = (string)$element;
        $key     = ($this->insensitive) ? mb_strtolower($element) : $element;

        $this->lowerKeys[$key] = $element;

        if (is_array($value)) {
            $this->data[$element] = new Config(
                $value,
                $this->insensitive,
                $this->strictNull,
                $this->type
            );
        } else {
            $this->data[$element] = $value;
        }
    }
}
