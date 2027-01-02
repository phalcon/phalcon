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

use Closure;
use Phalcon\Mvc\Router\Exceptions\BeforeMatchNotCallable;
use Phalcon\Mvc\RouterInterface;

use function is_callable;

/**
 * The before-match condition of a route that is in a group with its own
 * condition. Both conditions must accept the request.
 */
final class GroupBeforeMatch
{
    /**
     * @param mixed $group The condition of the group
     * @param mixed $route The condition of the route
     */
    public function __construct(
        private mixed $group,
        private mixed $route
    ) {
    }

    /**
     * @throws BeforeMatchNotCallable
     */
    public function __invoke(string $uri, RouteInterface $route, RouterInterface $router): bool
    {
        // A cache can have a condition that is not callable any more.
        // @mago-expect analysis:mixed-assignment
        foreach ([$this->group, $this->route] as $beforeMatch) {
            if (!is_callable($beforeMatch)) {
                throw new BeforeMatchNotCallable();
            }

            if (!$beforeMatch($uri, $route, $router)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks if one of the conditions is a closure. A closure cannot be cached.
     */
    public function hasClosure(): bool
    {
        return $this->group instanceof Closure || $this->route instanceof Closure;
    }

    /**
     * Returns the two conditions. A cache of the router has no objects.
     *
     * @return array{group: mixed, route: mixed}
     */
    public function toArray(): array
    {
        return [
            'group' => $this->group,
            'route' => $this->route,
        ];
    }
}
