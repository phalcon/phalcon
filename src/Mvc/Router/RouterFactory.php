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

namespace Phalcon\Mvc\Router;

use Phalcon\Config\ConfigInterface;
use Phalcon\Factory\Traits\ConfigTrait;
use Phalcon\Mvc\Router;
use Phalcon\Mvc\Router\Exceptions\InvalidRouterFactoryConfig;
use Phalcon\Mvc\RouterInterface;

/**
 * Phalcon\Mvc\Router\RouterFactory
 *
 * Builds a Router from an array or ConfigInterface and loads routes via
 * Router::loadFromConfig.
 *
 * ```php
 * use Phalcon\Mvc\Router\RouterFactory;
 *
 * $router = (new RouterFactory())->load(
 *     [
 *         'defaultRoutes' => false,
 *         'routes' => [
 *             ['method' => 'get', 'pattern' => '/users', 'paths' => 'Users::index']
 *         ]
 *     ]
 * );
 * ```
 */
class RouterFactory
{
    use ConfigTrait;

    /**
     * Builds a Router from a config array or ConfigInterface and loads routes.
     *
     * @param array|ConfigInterface $config
     *
     * @throws Exception
     *
     * @phpstan-param array<array-key, mixed>|ConfigInterface $config
     */
    public function load(mixed $config): RouterInterface
    {
        $config        = $this->checkConfig($config);
        $defaultRoutes = true;
        if (isset($config['defaultRoutes'])) {
            $defaultRoutes = (bool) $config['defaultRoutes'];
        }

        $router = $this->newInstance($defaultRoutes);
        $router->loadFromConfig($config);

        return $router;
    }

    /**
     * Returns a bare Router instance.
     */
    public function newInstance(bool $defaultRoutes = true): RouterInterface
    {
        return new Router($defaultRoutes);
    }

    /**
     * @return class-string<Exception>
     */
    protected function getExceptionClass(): string
    {
        return InvalidRouterFactoryConfig::class;
    }
}
