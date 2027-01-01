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

namespace Phalcon\Translate;

use Phalcon\Contracts\Translate\Interpolator;
use Phalcon\Factory\AbstractFactory;
use Phalcon\Translate\Exceptions\InterpolatorNotRegistered;
use Phalcon\Translate\Interpolator\AssociativeArray;
use Phalcon\Translate\Interpolator\IndexedArray;

class InterpolatorFactory extends AbstractFactory
{
    /**
     * @phpstan-param array<string, string> $services
     */
    public function __construct(array $services = [])
    {
        $this->init($services);
    }

    /**
     * Create a new instance of the adapter
     */
    public function newInstance(string $name): Interpolator
    {
        /** @var class-string<Interpolator> $definition */
        $definition = $this->getService($name);

        // The services are class names. A name of an interface is an error of the application.
        // @mago-expect analysis:unsafe-instantiation
        return new $definition();
    }

    /**
     * @return class-string<\Exception>
     */
    protected function getExceptionClass(): string
    {
        return InterpolatorNotRegistered::class;
    }

    /**
     * Returns the available adapters
     *
     * @return array<string, string>
     */
    protected function getServices(): array
    {
        return [
            'associativeArray' => AssociativeArray::class,
            'indexedArray'     => IndexedArray::class,
        ];
    }
}
