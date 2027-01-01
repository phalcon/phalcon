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

use Phalcon\Config\ConfigInterface;
use Phalcon\Contracts\Translate\TranslateTypes;
use Phalcon\Contracts\Translate\Translator;
use Phalcon\Factory\AbstractFactory;
use Phalcon\Factory\Traits\ConfigTrait;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Translate\Adapter\Csv;
use Phalcon\Translate\Adapter\Gettext;
use Phalcon\Translate\Adapter\NativeArray;
use Phalcon\Translate\Exceptions\TranslatorNotRegistered;

/**
 * @phpstan-import-type translate_factory_config from TranslateTypes
 */
class TranslateFactory extends AbstractFactory
{
    use ConfigTrait;
    use WeakTypesTrait;

    /**
     * @phpstan-param array<string, string> $services
     */
    public function __construct(
        private InterpolatorFactory $interpolator,
        array $services = []
    ) {
        $this->init($services);
    }

    /**
     * Factory to create an instance from a Config object
     *
     * @phpstan-param ConfigInterface|translate_factory_config $config
     *
     * @throws Exception
     */
    public function load(mixed $config): Translator
    {
        /** @var Translator */
        return self::weakCallMethod($this, 'newInstance', $this->getNameAndOptions($config));
    }

    /**
     * Create a new instance of the adapter
     *
     * @phpstan-param array<string, mixed> $options
     */
    public function newInstance(string $name, array $options = []): Translator
    {
        /** @var class-string<Translator> $definition */
        $definition = $this->getService($name);

        // The services are class names. A contract cannot tell what the constructor of an adapter accepts.
        // @mago-expect analysis:unsafe-instantiation,too-many-arguments
        return new $definition($this->interpolator, $options);
    }

    /**
     * @return class-string<\Exception>
     */
    protected function getExceptionClass(): string
    {
        return TranslatorNotRegistered::class;
    }

    /**
     * Returns the available adapters
     *
     * @return array<string, string>
     */
    protected function getServices(): array
    {
        return [
            'csv'     => Csv::class,
            'gettext' => Gettext::class,
            'array'   => NativeArray::class,
        ];
    }
}
