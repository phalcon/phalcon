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

namespace Phalcon\Logger;

use DateTimeZone;
use Exception as BaseException;
use Phalcon\Config\ConfigInterface;
use Phalcon\Contracts\Logger\LoggerTypes;
use Phalcon\Contracts\Time\Clock\Clock;
use Phalcon\Factory\AbstractConfigFactory;
use Phalcon\Support\Traits\WeakTypesTrait;

/**
 * Factory creating logger objects
 *
 * @phpstan-import-type logger_adapter_config from LoggerTypes
 * @phpstan-import-type logger_adapters from LoggerTypes
 * @phpstan-import-type logger_factory_config from LoggerTypes
 */
class LoggerFactory extends AbstractConfigFactory
{
    use WeakTypesTrait;

    private AdapterFactory $adapterFactory;

    /**
     * Constructor
     */
    public function __construct(AdapterFactory $factory)
    {
        $this->adapterFactory = $factory;
    }

    /**
     * Factory to create an instance from a Config object
     *
     * The adapter list lives under `options`, not at the top level. The
     * optional `timezone` and `clock` keys are at the top level, see
     * `newInstance()`.
     *
     * @phpstan-param ConfigInterface|logger_factory_config $config
     *
     * @param array|ConfigInterface $config = [
     *                                      'name'    => 'messages',
     *                                      'options' => [
     *                                      'adapters' => [
     *                                      'adapter-name' => [
     *                                      'adapter' => 'stream',
     *                                      'name'    => 'file.log',
     *                                      'options' => [
     *                                      'mode'     => 'ab',
     *                                      'option'   => null,
     *                                      'facility' => null
     *                                      ],
     *                                      ],
     *                                      ],
     *                                      ]
     *                                      ]
     */
    public function load(mixed $config): Logger
    {
        $data   = [];
        $config = $this->checkConfig($config);

        /** @phpstan-var logger_factory_config $config */
        $config = $this->checkConfigElement($config, "name");

        $name     = $config["name"];
        $timezone = $config["timezone"] ?? null;
        $clock    = $config["clock"] ?? null;
        $options = $config["options"] ?? [];
        $adapters = $options["adapters"] ?? [];

        foreach ($adapters as $adapterName => $adapter) {
            $adapterClass    = $adapter["adapter"];
            $adapterFileName = $adapter["name"];
            $adapterOptions  = $adapter["options"] ?? [];

            $data[$adapterName] = self::weakCallMethod(
                $this->adapterFactory,
                'newInstance',
                [$adapterClass, $adapterFileName, $adapterOptions]
            );
        }

        /** @var Logger */
        return self::weakCallMethod($this, 'newInstance', [$name, $data, $timezone, $clock]);
    }

    /**
     * Returns a Logger object
     *
     * The time zone is for the default clock. When a clock is given, the clock
     * sets the time zone.
     *
     * @phpstan-param logger_adapters $adapters
     *
     * @throws BaseException
     */
    public function newInstance(
        string $name,
        array $adapters = [],
        DateTimeZone | null $timezone = null,
        Clock | null $clock = null
    ): Logger {
        return new Logger($name, $adapters, $timezone, $clock);
    }

    /**
     * @return class-string<\Exception>
     */
    protected function getExceptionClass(): string
    {
        return Exception::class;
    }
}
