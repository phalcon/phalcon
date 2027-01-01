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

namespace Phalcon\Image;

use Exception as BaseException;
use Phalcon\Config\ConfigInterface;
use Phalcon\Contracts\Image\ImageTypes;
use Phalcon\Factory\AbstractFactory;
use Phalcon\Factory\Traits\ConfigTrait;
use Phalcon\Image\Adapter\AdapterInterface;
use Phalcon\Image\Adapter\Gd;
use Phalcon\Image\Adapter\Imagick;
use Phalcon\Support\Traits\WeakTypesTrait;

/**
 * Factory to create adapters for image manipulation
 *
 * @phpstan-import-type image_factory_config from ImageTypes
 * @phpstan-import-type image_factory_services from ImageTypes
 */
class ImageFactory extends AbstractFactory
{
    use ConfigTrait;
    use WeakTypesTrait;

    /**
     * Constructor
     *
     * @phpstan-param image_factory_services $services
     */
    public function __construct(array $services = [])
    {
        $this->init($services);
    }

    /**
     * Factory to create an instance from a Config object
     *
     * @phpstan-param ConfigInterface|image_factory_config $config
     *
     * @param array|ConfigInterface $config = [
     *                                      'adapter'   => 'gd',
     *                                      'file'      => 'image.jpg',
     *                                      'height'    => null,
     *                                      'maxPixels' => 0,
     *                                      'width'     => null
     *                                      ]
     */
    public function load(mixed $config): AdapterInterface
    {
        $config = $this->checkConfig($config);
        $config = $this->checkConfigElement($config, "adapter");

        /** @phpstan-var image_factory_config $config */
        $config = $this->checkConfigElement($config, "file");

        $name = $config["adapter"];

        unset($config["adapter"]);

        $file      = $config["file"];
        $height    = $config["height"] ?? null;
        $maxPixels = $config["maxPixels"] ?? 0;
        $width     = $config["width"] ?? null;

        /** @var AdapterInterface */
        return self::weakCallMethod(
            $this,
            'newInstance',
            [$name, $file, $width, $height, $maxPixels]
        );
    }

    /**
     * Creates a new instance. Zero for `maxPixels` is the default limit of the
     * adapter.
     *
     * @throws BaseException
     */
    public function newInstance(
        string $name,
        string $file,
        int | null $width = null,
        int | null $height = null,
        int $maxPixels = 0
    ): AdapterInterface {
        $definition = $this->getService($name);
        $arguments  = [$file, $width, $height];

        /**
         * An adapter of an application can have a different fourth parameter
         */
        if ($maxPixels > 0) {
            $arguments[] = $maxPixels;
        }

        /** @var AdapterInterface $adapter */
        $adapter = new $definition(...$arguments);

        return $adapter;
    }

    /**
     * @return class-string<\Exception>
     */
    protected function getExceptionClass(): string
    {
        return Exception::class;
    }

    /**
     * Returns the available adapters
     *
     * @phpstan-return image_factory_services
     *
     * @return string[]
     */
    protected function getServices(): array
    {
        return [
            "gd"      => Gd::class,
            "imagick" => Imagick::class,
        ];
    }
}
