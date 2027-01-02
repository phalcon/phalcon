<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Additional enhancements inspired by FastRoute and Symfony
 *
 * @link    https://github.com/nikic/FastRoute
 * @license https://github.com/nikic/FastRoute/blob/master/LICENSE
 * @link    https://github.com/symfony/routing
 * @license https://github.com/symfony/routing/blob/8.1/LICENSE
 * @link    https://github.com/Jurigag/fast-micro-router-phalcon
 */

declare(strict_types=1);

namespace Phalcon\Mvc;

use Closure;
use Phalcon\Cache\Adapter\AdapterInterface as CacheAdapterInterface;
use Phalcon\Config\ConfigInterface;
use Phalcon\Contracts\Mvc\MvcTypes;
use Phalcon\Di\AbstractInjectionAware;
use Phalcon\Events\EventsAwareInterface;
use Phalcon\Events\Exception as EventsException;
use Phalcon\Events\ManagerInterface;
use Phalcon\Events\Traits\EventsAwareTrait;
use Phalcon\Http\RequestInterface;
use Phalcon\Mvc\Router\Exception;
use Phalcon\Mvc\Router\Exceptions\BeforeMatchNotCallable;
use Phalcon\Mvc\Router\Exceptions\ConfigKeyMustBeArray;
use Phalcon\Mvc\Router\Exceptions\EmptyGroupOfRoutes;
use Phalcon\Mvc\Router\Exceptions\GroupRoutesMustBeArray;
use Phalcon\Mvc\Router\Exceptions\InvalidConfigSource;
use Phalcon\Mvc\Router\Exceptions\InvalidNotFoundPaths;
use Phalcon\Mvc\Router\Exceptions\InvalidRoutePosition;
use Phalcon\Mvc\Router\Exceptions\MissingGroupRouteKey;
use Phalcon\Mvc\Router\Exceptions\MissingRouteConfigKey;
use Phalcon\Mvc\Router\Exceptions\RequestServiceUnavailable;
use Phalcon\Mvc\Router\Exceptions\UnknownHttpMethod;
use Phalcon\Mvc\Router\Exceptions\WrongPathsKey;
use Phalcon\Mvc\Router\Group;
use Phalcon\Mvc\Router\GroupBeforeMatch;
use Phalcon\Mvc\Router\GroupInterface;
use Phalcon\Mvc\Router\Route;
use Phalcon\Mvc\Router\RouteInterface;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\FileTrait;
use WeakMap;

use function array_key_exists;
use function array_merge;
use function array_reverse;
use function explode;
use function is_array;
use function is_callable;
use function is_int;
use function is_string;
use function preg_match;
use function rtrim;
use function strtolower;
use function trim;
use function ucfirst;

/**
 * Phalcon\Mvc\Router is the standard framework router. Routing is the
 * process of taking a URI endpoint (that part of the URI which comes after the
 * base URL) and decomposing it into parameters to determine which module,
 * controller, and action of that controller should receive the request
 *
 * ```php
 * use Phalcon\Mvc\Router;
 *
 * $router = new Router();
 *
 * $router->add(
 *     "/documentation/{chapter}/{name}\.{type:[a-z]+}",
 *     [
 *         "controller" => "documentation",
 *         "action"     => "show",
 *     ]
 * );
 *
 * $router->handle(
 *     "/documentation/1/examples.html"
 * );
 *
 * echo $router->getControllerName();
 * ```
 *
 * @phpstan-import-type mvc_router_defaults from MvcTypes
 * @phpstan-import-type mvc_router_http_methods from MvcTypes
 * @phpstan-import-type mvc_router_config_group from MvcTypes
 * @phpstan-import-type mvc_router_config_route from MvcTypes
 * @phpstan-import-type mvc_router_dump from MvcTypes
 * @phpstan-import-type mvc_router_dumped_route from MvcTypes
 * @phpstan-import-type mvc_router_hostname_buckets from MvcTypes
 * @phpstan-import-type mvc_router_index_buckets from MvcTypes
 * @phpstan-import-type mvc_router_matches from MvcTypes
 * @phpstan-import-type mvc_router_method_buckets from MvcTypes
 * @phpstan-import-type mvc_router_mounted_route from MvcTypes
 * @phpstan-import-type mvc_router_params from MvcTypes
 * @phpstan-import-type mvc_router_paths from MvcTypes
 * @phpstan-import-type mvc_router_regex_chunks from MvcTypes
 * @phpstan-import-type mvc_router_regex_disabled from MvcTypes
 * @phpstan-import-type mvc_router_regex_mark_map from MvcTypes
 * @phpstan-import-type mvc_router_route_meta from MvcTypes
 * @phpstan-import-type mvc_router_shadow_buckets from MvcTypes
 * @phpstan-import-type mvc_router_static_buckets from MvcTypes
 */
class Router extends AbstractInjectionAware implements RouterInterface, EventsAwareInterface
{
    use EventsAwareTrait;
    use FileTrait;
    use WeakTypesTrait;

    public const POSITION_FIRST = 0;

    public const POSITION_LAST  = 1;

    /**
     * Number of alternatives per combined-regex chunk. Empirically derived
     * (FastRoute uses ~10) - keeps each chunk below PCRE's optimizer cliff.
     */
    public const REGEX_CHUNK_SIZE = 10;

    public const URI_SOURCE_GET_URL            = 0;

    public const URI_SOURCE_SERVER_REQUEST_URI = 1;

    protected string $action = "";

    /**
     * Pre-merged per-method candidate buckets in attach order. For each HTTP
     * method seen on any registered route, the bucket contains the
     * method-specific routes followed by the "*" (no-constraint) routes.
     * The "*" key itself holds only the no-constraint routes - used when the
     * request method has no specific bucket.
     *
     * Built in rebuildMethodIndex(); consumed by handle() in reverse.
     *
     * @phpstan-var mvc_router_method_buckets
     */
    protected array $candidatesByMethod = [];

    /**
     * Combined PCRE pattern per method bucket (chunked list of strings).
     * Each chunk uses (?|...) branch reset and (*:N) mark labels. Built
     * only when the bucket has no hostname routes and all patterns are
     * the standard `#^...$#u` shape.
     *
     * @phpstan-var mvc_router_regex_chunks
     */
    protected array $combinedRegexByMethod = [];

    /**
     * Boolean per method bucket: true when the combined regex cannot be
     * built (hostname route present, exotic pattern shape, etc.).
     *
     * @phpstan-var mvc_router_regex_disabled
     */
    protected array $combinedRegexDisabled = [];

    /**
     * Map from MARK label back to the route index in
     * candidatesByMethod[method]. One per chunk.
     *
     *   combinedRegexMarkMap[method][chunkIdx][markLabel] = routeIdx
     *
     * @phpstan-var mvc_router_regex_mark_map
     */
    protected array $combinedRegexMarkMap = [];

    protected string $controller = "";

    protected string $defaultAction = "";

    protected string $defaultController = "";

    protected string $defaultModule = "";

    protected string $defaultNamespace = "";

    /**
     * @phpstan-var mvc_router_params
     */
    protected array $defaultParams = [];

    /**
     * Per-method buckets of routes with hostname constraints, grouped by
     * raw hostname string. Routes are referenced by their index into
     * candidatesByMethod[method]. Built in rebuildMethodIndex().
     *
     * Shape: hostnameByMethod[method][hostname] = list of route indices.
     *
     * @phpstan-var mvc_router_hostname_buckets
     */
    protected array $hostnameByMethod = [];

    /**
     * Per-method indices of routes without a hostname constraint, in
     * attach order.
     *
     * Shape: hostnameLessByMethod[method] = list of route indices into
     * candidatesByMethod[method].
     * @phpstan-var mvc_router_index_buckets
     */
    protected array $hostnameLessByMethod = [];

    /**
     * @phpstan-var array<array-key, int|string>
     */
    protected array $keyRouteIds = [];

    /**
     * @phpstan-var array<string, int|string>
     */
    protected array $keyRouteNames = [];

    protected RouteInterface | null $matchedRoute = null;

    /**
     * @phpstan-var mvc_router_matches
     */
    protected array $matches = [];

    /**
     * @phpstan-var mvc_router_method_buckets
     */
    protected array $methodRoutes = [];

    protected bool $methodRoutesDirty = true;

    protected string $module = "";

    protected string $namespaceName = "";

    /**
     * @phpstan-var mvc_router_paths|string|null
     */
    protected array | string | null $notFoundPaths = null;

    /**
     * @phpstan-var mvc_router_params
     */
    protected array $params = [];

    /**
     * Lazy-write cache target set by useCache(). When non-null, handle()
     * writes buildDispatcherDump() to this cache after a successful
     * rebuild on cache miss, then clears the property to skip subsequent
     * writes.
     */
    protected CacheAdapterInterface | null $pendingCache = null;

    protected string $pendingCacheKey = "";

    protected bool $removeExtraSlashes = false;

    /**
     * Single-source per-route metadata cache. One entry per route, keyed
     * by the route's intrinsic id. Replaces the previous per-method-bucket
     * replication of metadata arrays. Built once in rebuildMethodIndex().
     *
     * Shape: routeMeta[routeId] = [
     *     "pattern":     string,        // compiled pattern
     *     "isRegex":     bool,
     *     "hostname":    string|null,
     *     "hostRegex":   string|null,
     *     "beforeMatch": callable|null
     *   ]
     *
     * @phpstan-var array<string, mvc_router_route_meta>
     */
    protected array $routeMeta = [];

    /**
     * @phpstan-var list<RouteInterface>
     */
    protected array $routes = [];

    /**
     * Static-route hash, populated by rebuildMethodIndex(). For each method
     * bucket (including "*"), maps URI => list of routes whose compiled
     * pattern is a literal string equal to that URI.
     *
     * @phpstan-var mvc_router_static_buckets
     */
    protected array $staticByMethod = [];

    /**
     * Shadow-detection map. If staticShadowedByMethod[method][uri] is set,
     * the static URI in that bucket is shadowed by a later-attached regex
     * route - the fast path MUST NOT be used; fall through to the dynamic
     * loop so the regex wins (reverse-iteration semantics).
     *
     * @phpstan-var mvc_router_shadow_buckets
     */
    protected array $staticShadowedByMethod = [];

    protected int $uriSource = self::URI_SOURCE_GET_URL;

    protected bool $wasMatched = false;

    /**
     * The values that mount() gave to the routes of a group, and the values of
     * the routes themselves. A group can be mounted again with new values.
     *
     * @phpstan-var WeakMap<RouteInterface, mvc_router_mounted_route>|null
     */
    private static ?WeakMap $mountedRoutes = null;

    /**
     * Phalcon\Mvc\Router constructor
     *
     * @throws Exception
     */
    public function __construct(bool $defaultRoutes = true)
    {
        if ($defaultRoutes) {
            /**
             * Two routes are added by default to match /:controller/:action and
             * /:controller/:action/:params
             */
            $this->attach(
                new Route(
                    "#^/([\\w0-9\\_\\-]+)[/]{0,1}$#u",
                    [
                        "controller" => 1,
                    ]
                )
            );

            $this->attach(
                new Route(
                    "#^/([\\w0-9\\_\\-]+)/([\\w0-9\\.\\_]+)(/.*)?$#u",
                    [
                        "controller" => 1,
                        "action"     => 2,
                        "params"     => 3,
                    ]
                )
            );
        }
    }

    /**
     * Adds a route to the router without any HTTP constraint
     *
     *```php
     * use Phalcon\Mvc\Router;
     *
     * $router->add("/about", "About::index");
     *
     * $router->add(
     *     "/about",
     *     "About::index",
     *     ["GET", "POST"]
     * );
     *
     * $router->add(
     *     "/about",
     *     "About::index",
     *     ["GET", "POST"],
     *     Router::POSITION_FIRST
     * );
     *```
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function add(
        string $pattern,
        mixed $paths = null,
        mixed $httpMethods = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        /**
         * Every route is internally stored as a Phalcon\Mvc\Router\Route
         */
        $route = new Route($pattern, $paths, $httpMethods);

        $this->attach($route, $position);

        return $route;
    }

    /**
     * Adds a route to the router that only match if the HTTP method is CONNECT
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addConnect(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "CONNECT", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is DELETE
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addDelete(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "DELETE", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is GET
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addGet(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "GET", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is HEAD
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addHead(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "HEAD", $position);
    }

    /**
     * Add a route to the router that only match if the HTTP method is OPTIONS
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addOptions(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "OPTIONS", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is PATCH
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addPatch(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "PATCH", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is POST
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addPost(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "POST", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is PURGE
     * (Squid and Varnish support)
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addPurge(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "PURGE", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is PUT
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addPut(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "PUT", $position);
    }

    /**
     * Adds a route to the router that only match if the HTTP method is TRACE
     *
     * @param mixed $paths = [
     *                     'module => '',
     *                     'controller' => '',
     *                     'action' => '',
     *                     'namespace' => ''
     *                     ]
     *
     * @throws Exception
     */
    public function addTrace(
        string $pattern,
        mixed $paths = null,
        int $position = Router::POSITION_LAST
    ): RouteInterface {
        return $this->add($pattern, $paths, "TRACE", $position);
    }

    /**
     * Attach Route object to the routes stack.
     *
     * ```php
     * use Phalcon\Mvc\Router;
     * use Phalcon\Mvc\Router\Route;
     *
     * class CustomRoute extends Route {
     *      // ...
     * }
     *
     * $router = new Router();
     *
     * $router->attach(
     *     new CustomRoute("/about", "About::index", ["GET", "HEAD"]),
     *     Router::POSITION_FIRST
     * );
     * ```
     *
     * @return RouterInterface
     * @throws Exception
     *
     * @phpstan-return static
     */
    public function attach(
        RouteInterface $route,
        int $position = Router::POSITION_LAST
    ): static {
        switch ($position) {
            case self::POSITION_LAST:
                $this->routes[] = $route;
                break;
            case self::POSITION_FIRST:
                $this->routes = array_merge([$route], $this->routes);
                break;
            default:
                throw new InvalidRoutePosition();
        }

        $this->methodRoutesDirty = true;

        return $this;
    }

    /**
     * Produces a pure-data array describing every piece of state needed
     * to reconstruct this router. The returned array is var_export-able
     * (no closures). Used by dumpDispatcher() and by
     * Phalcon\Cache integration via useCache().
     *
     * Throws when a route has a Closure beforeMatch or converter - those
     * cannot be cached.
     *
     * @throws \Phalcon\Mvc\Router\Exception
     *
     * @phpstan-return mvc_router_dump
     */
    public function buildDispatcherDump(): array
    {
        if ($this->methodRoutesDirty) {
            $this->rebuildMethodIndex();
        }

        $dumpedRoutes = [];
        $routeToIdx   = [];

        foreach ($this->routes as $scalarIdx => $route) {
            $routeToIdx[spl_object_id($route)] = $scalarIdx;

            $cb = $route->getBeforeMatch();
            if ($cb instanceof Closure || ($cb instanceof GroupBeforeMatch && $cb->hasClosure())) {
                throw new Exception(
                    "Cannot cache router: route id '" . $route->getRouteId()
                    . "' has a Closure beforeMatch - only string/array callables are cacheable"
                );
            }

            $converters = $route->getConverters();
            if (is_array($converters)) {
                foreach ($converters as $convName => $converter) {
                    if ($converter instanceof Closure) {
                        throw new Exception(
                            "Cannot cache router: route id '" . $route->getRouteId()
                            . "' has a Closure converter for '" . $convName
                            . "' - only string/array callables are cacheable"
                        );
                    }
                }
            }

            $dumpedRoutes[] = [
                "class"       => get_class($route),
                "pattern"     => $route->getPattern(),
                "paths"       => $route->getPaths(),
                "methods"     => $route->getHttpMethods(),
                "hostname"    => $route->getHostname(),
                "name"        => $route->getName(),
                "id"          => $route->getRouteId(),
                "beforeMatch" => $cb instanceof GroupBeforeMatch ? $cb->toArray() : $cb,
                "converters"  => $converters,
            ];
        }

        $methodRoutesScalar = [];
        foreach ($this->methodRoutes as $innerKey => $innerVal) {
            $mostInnerArr = [];
            foreach ($innerVal as $scalarVal) {
                $mostInnerArr[] = $routeToIdx[spl_object_id($scalarVal)];
            }
            $methodRoutesScalar[$innerKey] = $mostInnerArr;
        }

        $candidatesScalar = [];
        foreach ($this->candidatesByMethod as $innerKey => $innerVal) {
            $mostInnerArr = [];
            foreach ($innerVal as $scalarVal) {
                $mostInnerArr[] = $routeToIdx[spl_object_id($scalarVal)];
            }
            $candidatesScalar[$innerKey] = $mostInnerArr;
        }

        $staticScalar = [];
        foreach ($this->staticByMethod as $innerKey => $innerVal) {
            $staticScalar[$innerKey] = [];
            foreach ($innerVal as $scalarSubKey => $mostInnerVal) {
                $mostInnerArr = [];
                foreach ($mostInnerVal as $scalarVal) {
                    $mostInnerArr[] = $routeToIdx[spl_object_id($scalarVal)];
                }
                $staticScalar[$innerKey][$scalarSubKey] = $mostInnerArr;
            }
        }

        /**
         * The condition of a route is also in the data of the route
         */
        $routeMeta = $this->routeMeta;
        foreach ($routeMeta as $routeId => $meta) {
            if ($meta["beforeMatch"] instanceof GroupBeforeMatch) {
                $routeMeta[$routeId]["beforeMatch"] = $meta["beforeMatch"]->toArray();
            }
        }

        return [
            "version"                => 1,
            "routes"                 => $dumpedRoutes,
            "methodRoutes"           => $methodRoutesScalar,
            "candidatesByMethod"     => $candidatesScalar,
            "staticByMethod"         => $staticScalar,
            "staticShadowedByMethod" => $this->staticShadowedByMethod,
            "hostnameByMethod"       => $this->hostnameByMethod,
            "hostnameLessByMethod"   => $this->hostnameLessByMethod,
            "combinedRegexByMethod"  => $this->combinedRegexByMethod,
            "combinedRegexDisabled"  => $this->combinedRegexDisabled,
            "combinedRegexMarkMap"   => $this->combinedRegexMarkMap,
            "routeMeta"              => $routeMeta,
        ];
    }

    /**
     * Removes all the pre-defined routes
     */
    public function clear(): void
    {
        $this->routes                 = [];
        $this->methodRoutes           = [];
        $this->candidatesByMethod     = [];
        $this->routeMeta              = [];
        $this->staticByMethod         = [];
        $this->staticShadowedByMethod = [];
        $this->hostnameByMethod       = [];
        $this->hostnameLessByMethod   = [];
        $this->combinedRegexByMethod  = [];
        $this->combinedRegexDisabled  = [];
        $this->combinedRegexMarkMap   = [];
        $this->methodRoutesDirty      = true;
    }

    /**
     * File-shaped helper around buildDispatcherDump(). Writes the dump as
     * a `<?php return [...];` file, atomically (temp + rename) so concurrent
     * dumps don't corrupt the result.
     *
     * @throws \Phalcon\Mvc\Router\Exception
     */
    public function dumpDispatcher(string $path): void
    {
        $dump    = $this->buildDispatcherDump();
        $php     = "<?php\nreturn " . var_export($dump, true) . ";\n";
        $tmpPath = $path . ".tmp." . (string) getmypid();

        if ($this->phpFilePutContents($tmpPath, $php) === false) {
            throw new Exception("Failed to write router cache temp file: " . $tmpPath);
        }

        if (!rename($tmpPath, $path)) {
            $this->phpUnlink($tmpPath);
            throw new Exception("Failed to commit router cache: " . $path);
        }
    }

    /**
     * Returns the processed action name
     */
    public function getActionName(): string
    {
        return $this->action;
    }

    /**
     * Returns the processed controller name
     */
    public function getControllerName(): string
    {
        return $this->controller;
    }

    /**
     * Returns an array of default parameters
     *
     * @return array<string, array|string>
     *
     * @phpstan-return array<string, mixed>
     */
    public function getDefaults(): array
    {
        return [
            'namespace'  => $this->defaultNamespace,
            'module'     => $this->defaultModule,
            'controller' => $this->defaultController,
            'action'     => $this->defaultAction,
            'params'     => $this->defaultParams,
        ];
    }

    /**
     * @phpstan-return array<array-key, int|string>
     */
    public function getKeyRouteIds(): array
    {
        return $this->keyRouteIds;
    }

    /**
     * @phpstan-return array<string, int|string>
     */
    public function getKeyRouteNames(): array
    {
        return $this->keyRouteNames;
    }

    /**
     * Returns the route that matches the handled URI
     */
    public function getMatchedRoute(): RouteInterface | null
    {
        return $this->matchedRoute;
    }

    /**
     * Returns the sub expressions in the regular expression matched
     *
     * @phpstan-return mvc_router_matches
     */
    public function getMatches(): array
    {
        return $this->matches;
    }

    /**
     * Returns the routes indexed by HTTP method.
     * Routes with no HTTP constraint are stored under the "*" key.
     *
     * @phpstan-return mvc_router_method_buckets
     */
    public function getMethodRoutes(): array
    {
        if ($this->methodRoutesDirty) {
            $this->rebuildMethodIndex();
        }

        return $this->methodRoutes;
    }

    /**
     * Returns the processed module name
     */
    public function getModuleName(): string
    {
        return $this->module;
    }

    /**
     * Returns the processed namespace name
     */
    public function getNamespaceName(): string
    {
        return $this->namespaceName;
    }

    /**
     * Returns the processed parameters
     *
     * @phpstan-return mvc_router_params
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * Get rewrite info. This info is read from $_GET["_url"].
     * This returns '/' if the rewrite information cannot be read
     */
    public function getRewriteUri(): string
    {
        /**
         * By default we use $_GET["url"] to obtain the rewrite information
         */
        if (empty($this->uriSource)) {
            /** @var string $url */
            $url = $_GET['_url'] ?? '';
            if (true !== empty($url)) {
                return $this->extractRealUri($url);
            }
        } else {
            /**
             * Otherwise use the standard $_SERVER["REQUEST_URI"]
             */
            /** @var string $url */
            $url = $_SERVER['REQUEST_URI'] ?? '';
            if (true !== empty($url)) {
                return $this->extractRealUri($url);
            }
        }

        return "/";
    }

    /**
     * Returns a route object by its id
     */
    public function getRouteById(mixed $routeId): bool | RouteInterface
    {
        /**
         * The route id is an integer or a string. The map uses it as a key.
         */
        /** @var array-key $routeKey */
        $routeKey = $routeId;

        if (isset($this->keyRouteIds[$routeKey])) {
            /**
             * The map is rebuilt with the routes list, so the index is
             * always present.
             */
            /** @var list<RouteInterface> $byId */
            $byId = $this->routes;
            /** @var int $indexById */
            $indexById = $this->keyRouteIds[$routeKey];

            return $byId[$indexById];
        }

        /**
         * @var int            $key
         * @var RouteInterface $route
         */
        foreach ($this->routes as $key => $route) {
            $id                     = $route->getRouteId();
            $this->keyRouteIds[$id] = $key;

            if ($id == $routeId) {
                return $route;
            }
        }

        return false;
    }

    /**
     * Returns a route object by its name
     */
    public function getRouteByName(string $name): bool | RouteInterface
    {
        if (isset($this->keyRouteNames[$name])) {
            /**
             * The map is rebuilt with the routes list, so the index is
             * always present.
             */
            /** @var non-empty-list<RouteInterface> $byName */
            $byName = $this->routes;
            /** @var int<0, max> $indexByName */
            $indexByName = $this->keyRouteNames[$name];

            return $byName[$indexByName];
        }

        foreach ($this->routes as $key => $route) {
            $routeName = $route->getName();

            if (!empty($routeName)) {
                $this->keyRouteNames[$routeName] = $key;

                if ($routeName === $name) {
                    return $route;
                }
            }
        }

        return false;
    }

    /**
     * Returns all the routes defined in the router
     *
     * @return RouteInterface[]
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * Handles routing information received from the rewrite engine
     *
     *```php
     * // Passing a URL
     * $router->handle("/posts/edit/1");
     *```
     *
     * @throws Exception
     * @throws EventsException
     */
    public function handle(string $uri): void
    {
        if (empty($uri)) {
            /**
             * If 'uri' isn't passed as parameter it reads _GET["_url"]
             */
            $uri = $this->getRewriteUri();
        } else {
            $uri = $this->extractRealUri($uri);
        }

        /**
         * Remove extra slashes in the route
         */
        if ($this->removeExtraSlashes && $uri !== "/") {
            $handledUri = rtrim($uri, "/");
        } else {
            $handledUri = $uri;
        }

        if (empty($handledUri)) {
            $handledUri = "/";
        }

        $currentHostName    = null;
        $routeFound         = false;
        $parts              = [];
        $params             = [];
        $vetoedRoutes       = [];
        $this->matches      = [];
        $this->wasMatched   = false;
        $this->matchedRoute = null;

        $this->fireManagerEvent('router:beforeCheckRoutes');

        /**
         * Retrieve the request service from the container
         */
        if (null === $this->container) {
            throw new RequestServiceUnavailable();
        }

        /** @var RequestInterface $request */
        $request = $this->container->get("request");

        /**
         * Build a candidate list of routes that match the request method.
         * Routes with no HTTP constraint are stored under "*" and are always
         * included. This avoids iterating the full route array per request.
         */
        if ($this->methodRoutesDirty) {
            $this->rebuildMethodIndex();
        }

        /**
         * Build candidate list: routes matching the request method (pre-merged
         * with "*" routes at rebuild time). Routes are traversed in reversed
         * order (last registered wins).
         */
        $requestMethod = $request->getMethod();

        /**
         * The combined-regex fast path below reads the bucket that gave the
         * candidates. A method with no bucket of its own uses the "*" bucket.
         */
        $candidateMethod = isset($this->candidatesByMethod[$requestMethod]) ? $requestMethod : "*";
        $candidateRoutes = $this->candidatesByMethod[$candidateMethod] ?? [];

        /**
         * Resolve the current hostname once if any hostname-constrained
         * route exists in the candidate bucket. Subsequent per-route
         * checks below see a non-null currentHostName and skip their own
         * lazy fetch.
         */
        if (
            (isset($this->hostnameByMethod[$requestMethod]) && !empty($this->hostnameByMethod[$requestMethod]))
            || (isset($this->hostnameByMethod["*"]) && !empty($this->hostnameByMethod["*"]))
        ) {
            $currentHostName = $request->getHttpHost();
        }

        /**
         * Static-route fast path: O(1) lookup for literal URIs that are not
         * shadowed by a later-attached regex in the same bucket. Disabled
         * when an events manager is attached, so per-route events fire from
         * the regular loop and preserve their existing semantics.
         */
        if ($this->eventsManager === null) {
            $staticBucketMethod = null;

            if (
                isset($this->staticByMethod[$requestMethod][$handledUri])
                && !isset($this->staticShadowedByMethod[$requestMethod][$handledUri])
            ) {
                $staticBucketMethod = $requestMethod;
            } elseif (
                !isset($this->candidatesByMethod[$requestMethod])
                && isset($this->staticByMethod["*"][$handledUri])
                && !isset($this->staticShadowedByMethod["*"][$handledUri])
            ) {
                /**
                 * Only a method with no bucket of its own uses the "*"
                 * bucket. A method bucket has the "*" routes too, and its
                 * shadow flags apply.
                 */
                $staticBucketMethod = "*";
            }

            if ($staticBucketMethod !== null) {
                $staticBucket = $this->staticByMethod[$staticBucketMethod][$handledUri];

                foreach (array_reverse($staticBucket) as $staticRoute) {
                    $staticHostname = $staticRoute->getHostName();

                    if (null !== $staticHostname) {
                        if (null === $currentHostName) {
                            $currentHostName = $request->getHttpHost();
                        }

                        if (!$currentHostName) {
                            continue;
                        }

                        $staticHostRegex = $staticRoute->getCompiledHostName();

                        if ($staticHostRegex !== null) {
                            $staticMatched = preg_match($staticHostRegex, $currentHostName);
                        } else {
                            $staticMatched = $currentHostName == $staticHostname;
                        }

                        if (!$staticMatched) {
                            continue;
                        }
                    }

                    $staticBeforeMatch = $staticRoute->getBeforeMatch();

                    if ($staticBeforeMatch !== null) {
                        if (!is_callable($staticBeforeMatch)) {
                            throw new BeforeMatchNotCallable();
                        }

                        $routeFound = $staticBeforeMatch($handledUri, $staticRoute, $this);

                        if (!$routeFound) {
                            /**
                             * The per-route loop does not call this
                             * beforeMatch again.
                             */
                            $vetoedRoutes[$staticRoute->getRouteId()] = true;

                            continue;
                        }
                    }

                    $routeFound         = true;
                    $matches            = null;
                    $parts              = $staticRoute->getPaths();
                    $this->matchedRoute = $staticRoute;

                    break;
                }
            }
        }

        /**
         * Combined-regex fast path: one preg_match per chunk replaces N
         * per-route preg_matches. Disabled when events are attached or the
         * bucket has hostname constraints, named groups or a "|" outside a
         * group.
         */
        if (
            !$routeFound
            && $this->eventsManager === null
            && !isset($this->combinedRegexDisabled[$candidateMethod])
            && isset($this->combinedRegexByMethod[$candidateMethod])
        ) {
            $combinedChunks   = $this->combinedRegexByMethod[$candidateMethod];
            $combinedMarkMaps = $this->combinedRegexMarkMap[$candidateMethod];

            foreach ($combinedChunks as $combinedChunkIdx => $combinedChunk) {
                $combinedMatchesLocal = [];

                if (!preg_match($combinedChunk, $handledUri, $combinedMatchesLocal)) {
                    continue;
                }

                $combinedMarkLabel = $combinedMatchesLocal["MARK"];

                /**
                 * The label is internal. The matches of the per-route loop
                 * do not have it.
                 */
                unset($combinedMatchesLocal["MARK"]);

                if (!isset($combinedMarkMaps[$combinedChunkIdx][$combinedMarkLabel])) {
                    continue;
                }

                $combinedRouteIdx  = $combinedMarkMaps[$combinedChunkIdx][$combinedMarkLabel];
                $combinedRoute     = $candidateRoutes[$combinedRouteIdx];
                $combinedRouteMeta = $this->routeMeta[$combinedRoute->getRouteId()];

                $combinedBeforeMatch = $combinedRouteMeta["beforeMatch"];

                if ($combinedBeforeMatch !== null) {
                    if (!is_callable($combinedBeforeMatch)) {
                        throw new BeforeMatchNotCallable();
                    }

                    /**
                     * A veto sends the request to the per-route loop. The
                     * next match can be an earlier-attached route of this
                     * chunk, which the next chunk does not have.
                     */
                    if (!$combinedBeforeMatch($handledUri, $combinedRoute, $this)) {
                        $vetoedRoutes[$combinedRoute->getRouteId()] = true;

                        break;
                    }
                }

                $combinedPaths      = $combinedRoute->getPaths();
                $parts              = $combinedPaths;
                $matches            = $combinedMatchesLocal;
                $combinedConverters = $combinedRoute->getConverters();
                $this->matches      = $combinedMatchesLocal;
                $this->matchedRoute = $combinedRoute;
                $routeFound         = true;

                foreach ($combinedPaths as $combinedPart => $combinedPosition) {
                    if (!is_string($combinedPart)) {
                        throw new WrongPathsKey((string) $combinedPart);
                    }

                    if (!is_string($combinedPosition) && !is_int($combinedPosition)) {
                        continue;
                    }

                    if (isset($combinedMatchesLocal[$combinedPosition])) {
                        $combinedMatchPosition = $combinedMatchesLocal[$combinedPosition];

                        if (is_array($combinedConverters) && array_key_exists($combinedPart, $combinedConverters)) {
                            $combinedConverter      = $combinedConverters[$combinedPart];
                            $parts[$combinedPart]   = self::weakInvoke(
                                $combinedConverter,
                                [$combinedMatchPosition]
                            );
                            continue;
                        }

                        $parts[$combinedPart] = $combinedMatchPosition;
                    } else {
                        if (is_array($combinedConverters) && array_key_exists($combinedPart, $combinedConverters)) {
                            $combinedConverter    = $combinedConverters[$combinedPart];
                            $parts[$combinedPart] = self::weakInvoke(
                                $combinedConverter,
                                [$combinedPosition]
                            );
                        } elseif (is_int($combinedPosition)) {
                            unset($parts[$combinedPart]);
                        }
                    }
                }

                break;
            }
        }

        if (!$routeFound) {
            foreach (array_reverse($candidateRoutes, true) as $routeIdx => $route) {
                $routeId = $route->getRouteId();

                /**
                 * A fast path called the beforeMatch of this route, and it
                 * returned false.
                 */
                if (isset($vetoedRoutes[$routeId])) {
                    continue;
                }

                $routeMeta = $this->routeMeta[$routeId];
                $params    = [];
                $matches   = null;

                /**
                 * Look for hostname constraints
                 */
                $hostname = $routeMeta["hostname"];
                if (null !== $hostname) {
                    /**
                     * Check if the current hostname is the same as the route
                     */
                    if (null === $currentHostName) {
                        $currentHostName = $request->getHttpHost();
                    }

                    /**
                     * No HTTP_HOST, maybe in CLI mode?
                     */
                    if (!$currentHostName) {
                        continue;
                    }

                    /**
                     * Check if the hostname restriction is the same as the current
                     * in the route
                     */
                    $regexHostName = $routeMeta["hostRegex"];

                    if ($regexHostName !== null) {
                        $matched = preg_match($regexHostName, $currentHostName);
                    } else {
                        $matched = $currentHostName == $hostname;
                    }

                    if (!$matched) {
                        continue;
                    }
                }

                $this->fireManagerEvent('router:beforeCheckRoute', $route);

                /**
                 * If the route has parentheses use preg_match
                 */
                $pattern = $routeMeta["pattern"];

                if ($routeMeta["isRegex"]) {
                    $routeFound = preg_match($pattern, $handledUri, $matches);
                } else {
                    $routeFound = $pattern === $handledUri;
                }

                /**
                 * Check for beforeMatch conditions
                 */
                if ($routeFound) {
                    $this->fireManagerEvent('router:matchedRoute', $route);

                    $beforeMatch = $routeMeta["beforeMatch"];
                    if ($beforeMatch !== null) {
                        /**
                         * Check first if the callback is callable
                         */
                        if (!is_callable($beforeMatch)) {
                            throw new BeforeMatchNotCallable();
                        }

                        $routeFound = $beforeMatch($handledUri, $route, $this);
                    }
                } else {
                    $this->fireManagerEvent('router:notMatchedRoute', $route);
                }

                if ($routeFound) {
                    /**
                     * Start from the default paths
                     */
                    $paths = $route->getPaths();
                    $parts = $paths;

                    /**
                     * Check if the matches has variables
                     */
                    if (is_array($matches)) {
                        /**
                         * Get the route converters if any
                         */
                        $converters = $route->getConverters();

                        foreach ($paths as $part => $position) {
                            if (!is_string($part)) {
                                throw new WrongPathsKey((string) $part);
                            }

                            if (!is_string($position) && !is_int($position)) {
                                continue;
                            }

                            if (isset($matches[$position])) {
                                $matchPosition = $matches[$position];
                                /**
                                 * Check if the part has a converter
                                 */
                                if (is_array($converters) && array_key_exists($part, $converters)) {
                                    $converter    = $converters[$part];
                                    $parts[$part] = self::weakInvoke(
                                        $converter,
                                        [$matchPosition]
                                    );

                                    continue;
                                }

                                /**
                                 * Update the parts if there is no converter
                                 */
                                $parts[$part] = $matchPosition;
                            } else {
                                /**
                                 * Apply the converters anyway
                                 */
                                if (is_array($converters) && array_key_exists($part, $converters)) {
                                    $converter    = $converters[$part];
                                    $parts[$part] = self::weakInvoke(
                                        $converter,
                                        [$position]
                                    );
                                } elseif (is_int($position)) {
                                    /**
                                     * Remove the path if the parameter was not
                                     * matched
                                     */
                                    unset($parts[$part]);
                                }
                            }
                        }

                        /**
                         * Update the matches generated by preg_match
                         */
                        $this->matches = $matches;
                    }

                    $this->matchedRoute = $route;

                    break;
                }
            }
        }

        /**
         * Update the wasMatched property indicating if the route was matched
         */
        $this->wasMatched = (bool)$routeFound;

        /**
         * The route wasn't found, try to use the not-found paths
         */
        if (!$routeFound) {
            $notFoundPaths = $this->notFoundPaths;

            if ($notFoundPaths !== null) {
                $parts      = Route::getRoutePaths($notFoundPaths);
                $routeFound = true;
            }
        }

        /**
         * Use default values before we overwrite them if the route is matched
         */
        $this->namespaceName = $this->defaultNamespace;
        $this->module        = $this->defaultModule;
        $this->controller    = $this->defaultController;
        $this->action        = $this->defaultAction;
        $this->params        = $this->defaultParams;

        if ($routeFound) {
            /**
             * Check for a namespace
             */
            if (isset($parts['namespace'])) {
                /**
                 * The matched value replaces the placeholder position, so
                 * these four parts hold strings here.
                 */
                self::weakWrite($this, 'namespaceName', $parts['namespace']);
                unset($parts['namespace']);
            }

            /**
             * Check for a module
             */
            if (isset($parts['module'])) {
                self::weakWrite($this, 'module', $parts['module']);
                unset($parts['module']);
            }

            /**
             * Check for a controller
             */
            if (isset($parts['controller'])) {
                self::weakWrite($this, 'controller', $parts['controller']);
                unset($parts['controller']);
            }

            /**
             * Check for an action
             */
            if (isset($parts['action'])) {
                self::weakWrite($this, 'action', $parts['action']);
                unset($parts['action']);
            }

            /**
             * Check for parameters
             */
            if (isset($parts["params"])) {
                $paramsStr = $parts["params"];
                if (is_string($paramsStr)) {
                    $strParams = trim($paramsStr, "/");

                    if ('' !== $strParams) {
                        $params = explode("/", $strParams);
                    }
                }

                unset($parts["params"]);
            }

            if (!empty($params)) {
                $this->params = array_merge($params, $parts);
            } else {
                $this->params = $parts;
            }
        }

        $this->fireManagerEvent('router:afterCheckRoutes');

        if ($this->pendingCache !== null) {
            $this->pendingCache->set($this->pendingCacheKey, $this->buildDispatcherDump());
            $this->pendingCache    = null;
            $this->pendingCacheKey = "";
        }
    }

    /**
     * Returns whether controller name should not be mangled
     */
    public function isExactControllerName(): bool
    {
        return true;
    }

    /**
     * File-shaped helper around loadDispatcherFromArray(). Includes the
     * file (opcache-friendly) and forwards the return value.
     *
     * @throws \Phalcon\Mvc\Router\Exception
     */
    public function loadDispatcher(string $path): void
    {
        if (!$this->phpFileExists($path)) {
            throw new Exception("Router cache not found: " . $path);
        }

        $dump = require $path;

        if (!is_array($dump)) {
            throw new Exception(
                "Router cache is corrupt or invalid (expected array, got "
                . gettype($dump) . "): " . $path
            );
        }

        /** @var array<string, mixed> $dump */

        $this->loadDispatcherFromArray($dump);
    }

    /**
     * Inverse of buildDispatcherDump(). Reconstructs every Route from the
     * scalar `routes` entries (preserving subclass and routeId), restores
     * every index, and marks the indexes clean so handle() skips rebuild.
     *
     * @throws \Phalcon\Mvc\Router\Exception
     *
     * @phpstan-param array<string, mixed> $dump
     */
    public function loadDispatcherFromArray(array $dump): void
    {
        if (!isset($dump["version"])) {
            throw new Exception("Router cache is missing 'version' field");
        }

        /** @var scalar $dumpedVersion */
        $dumpedVersion = $dump["version"];
        $dumpVersion   = (int) $dumpedVersion;

        if ($dumpVersion !== 1) {
            throw new Exception(
                "Router cache version " . $dumpVersion
                . " is not supported (this build supports version 1)"
            );
        }

        if (!isset($dump["routes"])) {
            throw new Exception("Router cache is missing 'routes' field");
        }

        /**
         * The two guards above prove the cache holds a dump this build
         * writes.
         */
        /** @var mvc_router_dump $dump */

        $beforeMatches = [];
        $rebuiltRoutes = [];

        foreach ($dump["routes"] as $routeData) {
            $routeClass = $routeData["class"];
            $route      = new $routeClass(
                $routeData["pattern"],
                $routeData["paths"],
                $routeData["methods"]
            );

            if ($routeData["hostname"] !== null) {
                $route->setHostname($routeData["hostname"]);
            }

            if ($routeData["name"] !== null) {
                $route->setName($routeData["name"]);
            }

            $route->setRouteId($routeData["id"]);

            $beforeMatch = $routeData["beforeMatch"];
            if (is_array($beforeMatch) && isset($beforeMatch["group"], $beforeMatch["route"])) {
                $beforeMatch = new GroupBeforeMatch($beforeMatch["group"], $beforeMatch["route"]);
            }

            /** @var callable|null $beforeMatch */
            if ($beforeMatch !== null) {
                $route->beforeMatch($beforeMatch);
            }

            $beforeMatches[$routeData["id"]] = $beforeMatch;

            $converters = $routeData["converters"];
            if (is_array($converters)) {
                foreach ($converters as $convName => $converter) {
                    $route->convert($convName, $converter);
                }
            }

            $rebuiltRoutes[] = $route;
        }

        $this->routes = $rebuiltRoutes;

        $methodRoutesRehydrated = [];
        foreach ($dump["methodRoutes"] as $innerKey => $innerVal) {
            $mostInnerArr = [];
            foreach ($innerVal as $scalarIdx) {
                $mostInnerArr[] = $this->routes[$scalarIdx];
            }
            $methodRoutesRehydrated[$innerKey] = $mostInnerArr;
        }

        $candidatesRehydrated = [];
        foreach ($dump["candidatesByMethod"] as $innerKey => $innerVal) {
            $mostInnerArr = [];
            foreach ($innerVal as $scalarIdx) {
                $mostInnerArr[] = $this->routes[$scalarIdx];
            }
            $candidatesRehydrated[$innerKey] = $mostInnerArr;
        }

        $staticRehydrated = [];
        foreach ($dump["staticByMethod"] as $innerKey => $innerVal) {
            $staticRehydrated[$innerKey] = [];
            foreach ($innerVal as $scalarSubKey => $mostInnerVal) {
                $mostInnerArr = [];
                foreach ($mostInnerVal as $scalarIdx) {
                    $mostInnerArr[] = $this->routes[$scalarIdx];
                }
                $staticRehydrated[$innerKey][$scalarSubKey] = $mostInnerArr;
            }
        }

        $routeMeta = $dump["routeMeta"];
        foreach ($routeMeta as $routeId => $meta) {
            $routeMeta[$routeId]["beforeMatch"] = $beforeMatches[$routeId] ?? null;
        }

        $this->methodRoutes           = $methodRoutesRehydrated;
        $this->candidatesByMethod     = $candidatesRehydrated;
        $this->staticByMethod         = $staticRehydrated;
        $this->staticShadowedByMethod = $dump["staticShadowedByMethod"];
        $this->hostnameByMethod       = $dump["hostnameByMethod"];
        $this->hostnameLessByMethod   = $dump["hostnameLessByMethod"];
        $this->combinedRegexByMethod  = $dump["combinedRegexByMethod"];
        $this->combinedRegexDisabled  = $dump["combinedRegexDisabled"];
        $this->combinedRegexMarkMap   = $dump["combinedRegexMarkMap"];
        $this->routeMeta              = $routeMeta;
        $this->keyRouteIds            = [];
        $this->keyRouteNames          = [];
        $this->methodRoutesDirty      = false;
    }

    /**
     * Loads routes from an array or Phalcon\Config\Config instance.
     *
     * ```php
     * $router->loadFromConfig(
     *     [
     *         'routes' => [
     *             [
     *                 'method'  => 'get',
     *                 'pattern' => '/users',
     *                 'paths'   => 'Users::index',
     *             ],
     *         ],
     *     ]
     * );
     * ```
     *
     * @return RouterInterface
     * @throws Exception
     *
     * @phpstan-return static
     */
    public function loadFromConfig(mixed $config): static
    {
        if (is_object($config)) {
            if (!($config instanceof ConfigInterface)) {
                throw new InvalidConfigSource();
            }

            $config = $config->toArray();
        }

        if (!is_array($config)) {
            throw new InvalidConfigSource();
        }

        /** @var array<string, mixed> $configData */
        $configData = $config;

        if (isset($configData['removeExtraSlashes'])) {
            $this->removeExtraSlashes((bool) $configData['removeExtraSlashes']);
        }

        if (isset($configData['defaults'])) {
            if (!is_array($configData['defaults'])) {
                throw new ConfigKeyMustBeArray("defaults");
            }
            /** @var mvc_router_defaults $configDefaults */
            $configDefaults = $configData['defaults'];
            $this->setDefaults($configDefaults);
        }

        if (isset($configData['routes'])) {
            if (!is_array($configData['routes'])) {
                throw new ConfigKeyMustBeArray("routes");
            }
            /** @var iterable<array<string, mixed>> $configRoutes */
            $configRoutes = $configData['routes'];
            foreach ($configRoutes as $routeData) {
                $this->addRouteFromConfig($routeData);
            }
        }

        if (isset($configData['groups'])) {
            if (!is_array($configData['groups'])) {
                throw new ConfigKeyMustBeArray("groups");
            }
            /** @var iterable<array<string, mixed>> $configGroups */
            $configGroups = $configData['groups'];
            foreach ($configGroups as $groupData) {
                $this->mountGroupFromConfig($groupData);
            }
        }

        if (isset($configData['notFound'])) {
            /** @var mvc_router_paths|string $notFoundConfig */
            $notFoundConfig = $configData['notFound'];
            $this->notFound($notFoundConfig);
        }

        return $this;
    }

    /**
     * Mounts a group of routes in the router
     *
     * @return RouterInterface
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-return static
     */
    public function mount(GroupInterface $group): static
    {
        $this->fireManagerEvent('router:beforeMount', $group);

        $groupRoutes = $group->getRoutes();

        if (empty($groupRoutes)) {
            throw new EmptyGroupOfRoutes();
        }

        $beforeMatch = $group->getBeforeMatch();
        $hostname    = $group->getHostName();

        if (null === self::$mountedRoutes) {
            self::$mountedRoutes = new WeakMap();
        }

        $mountedRoutes = self::$mountedRoutes;

        foreach ($groupRoutes as $groupRoute) {
            $routeCondition = $groupRoute->getBeforeMatch();
            $routeHostname  = $groupRoute->getHostName();

            /**
             * The group is mounted again: the values of the last mount are
             * not the ones of the route
             */
            if ($mountedRoutes->offsetExists($groupRoute)) {
                /** @var mvc_router_mounted_route $mounted */
                $mounted = $mountedRoutes->offsetGet($groupRoute);

                if ($routeCondition === $mounted["condition"]) {
                    // The type of a condition is checked when it runs.
                    // @mago-expect analysis:mixed-assignment
                    $routeCondition = $mounted["routeCondition"];
                }

                if ($routeHostname === $mounted["hostname"]) {
                    $routeHostname = $mounted["routeHostname"];
                }
            }

            /**
             * The condition of the group does not replace the one of the route
             */
            if (null !== $beforeMatch) {
                $groupRoute->beforeMatch(
                    null === $routeCondition || $beforeMatch === $routeCondition
                        ? $beforeMatch
                        : new GroupBeforeMatch($beforeMatch, $routeCondition)
                );
            }

            if (null !== $hostname && null === $routeHostname) {
                $groupRoute->setHostName($hostname);
            }

            $mountedRoutes->offsetSet(
                $groupRoute,
                [
                    "condition"      => $groupRoute->getBeforeMatch(),
                    "hostname"       => $groupRoute->getHostName(),
                    "routeCondition" => $routeCondition,
                    "routeHostname"  => $routeHostname,
                ]
            );

            $this->attach($groupRoute);
        }

        return $this;
    }

    /**
     * Set a group of paths to be returned when none of the defined routes are
     * matched
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function notFound(mixed $paths): static
    {
        if (!is_array($paths) && !is_string($paths)) {
            throw new InvalidNotFoundPaths();
        }

        /**
         * The paths are an array of route paths or a string.
         */
        /** @var mvc_router_paths|string $notFoundPaths */
        $notFoundPaths = $paths;

        $this->notFoundPaths = $notFoundPaths;

        return $this;
    }

    /**
     * Set whether router must remove the extra slashes in the handled routes
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function removeExtraSlashes(bool $remove): static
    {
        $this->removeExtraSlashes = $remove;

        return $this;
    }

    /**
     * Sets the default action name
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function setDefaultAction(string $actionName): static
    {
        $this->defaultAction = $actionName;

        return $this;
    }

    /**
     * Sets the default controller name
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function setDefaultController(string $controllerName): static
    {
        $this->defaultController = $controllerName;

        return $this;
    }

    /**
     * Sets the name of the default module
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function setDefaultModule(string $moduleName): static
    {
        $this->defaultModule = $moduleName;

        return $this;
    }

    /**
     * Sets the name of the default namespace
     *
     * @return RouterInterface
     *
     * @phpstan-return static
     */
    public function setDefaultNamespace(string $namespaceName): static
    {
        $this->defaultNamespace = $namespaceName;

        return $this;
    }

    /**
     * Sets an array of default paths. If a route is missing a path the router
     * will use the defined here. This method must not be used to set a 404
     * route
     *
     *```php
     * $router->setDefaults(
     *     [
     *         "module" => "common",
     *         "action" => "index",
     *     ]
     * );
     *```
     *
     * @return RouterInterface
     *
     * @phpstan-param mvc_router_defaults $defaults
     *
     * @phpstan-return static
     */
    public function setDefaults(array $defaults): static
    {
        // Set a default namespace
        if (isset($defaults['namespace'])) {
            $this->defaultNamespace = (string)$defaults['namespace'];
        }

        // Set a default module
        if (isset($defaults['module'])) {
            $this->defaultModule = (string)$defaults['module'];
        }

        // Set a default controller
        if (isset($defaults['controller'])) {
            $this->defaultController = (string)$defaults['controller'];
        }

        // Set a default action
        if (isset($defaults['action'])) {
            $this->defaultAction = (string)$defaults['action'];
        }

        // Set default parameters
        if (isset($defaults['params'])) {
            /** @var mvc_router_params $defaultParams */
            $defaultParams       = $defaults['params'];
            $this->defaultParams = $defaultParams;
        }

        return $this;
    }

    /**
     * Sets the events manager
     */
    public function setEventsManager(ManagerInterface $eventsManager): void
    {
        $this->eventsManager = $eventsManager;
    }

    /**
     * @return Router
     *
     * @phpstan-param array<array-key, int|string> $routeIds
     *
     * @phpstan-return static
     */
    public function setKeyRouteIds(array $routeIds): static
    {
        $this->keyRouteIds = $routeIds;

        return $this;
    }

    /**
     * @return Router
     *
     * @phpstan-param array<string, int|string> $routeNames
     *
     * @phpstan-return static
     */
    public function setKeyRouteNames(array $routeNames): static
    {
        $this->keyRouteNames = $routeNames;

        return $this;
    }

    /**
     * Sets the URI source. One of the URI_SOURCE_* constants
     *
     * ```php
     * $router->setUriSource(
     *     Router::URI_SOURCE_SERVER_REQUEST_URI
     * );
     * ```
     */
    public function setUriSource(int $uriSource): static
    {
        $this->uriSource = $uriSource;

        return $this;
    }

    /**
     * Cache-instance convenience wrapper. On cache hit, restores the
     * dispatcher immediately. On miss, defers cache population until the
     * next handle() completes - at which point buildDispatcherDump() is
     * written to the cache key.
     *
     * @throws \Phalcon\Mvc\Router\Exception
     */
    public function useCache(
        CacheAdapterInterface $cache,
        string $key = "phalcon.router.dispatcher"
    ): void {
        if ($cache->has($key)) {
            $stored = $cache->get($key);

            if (!is_array($stored)) {
                throw new Exception(
                    "Router cache value at key '" . $key . "' is not an array"
                );
            }

            /** @var array<string, mixed> $stored */

            $this->loadDispatcherFromArray($stored);

            return;
        }

        $this->pendingCache    = $cache;
        $this->pendingCacheKey = $key;
    }

    /**
     * Checks if the router matches any of the defined routes
     */
    public function wasMatched(): bool
    {
        return $this->wasMatched;
    }

    /**
     * Adds a single route from a config array entry. Used by loadFromConfig.
     *
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $routeData
     */
    protected function addRouteFromConfig(array $routeData): void
    {
        if (!isset($routeData['pattern'])) {
            throw new MissingRouteConfigKey("pattern");
        }

        if (!isset($routeData['paths'])) {
            throw new MissingRouteConfigKey("paths");
        }

        /**
         * The two guards above prove both keys are present.
         */
        /** @var mvc_router_config_route $routeData */

        $pattern = $routeData['pattern'];
        $paths   = $routeData['paths'];
        $method  = '';

        if (isset($routeData['method'])) {
            $method = strtolower((string) $routeData['method']);
        }

        switch ($method) {
            case '':
            case 'connect':
            case 'delete':
            case 'get':
            case 'head':
            case 'options':
            case 'patch':
            case 'post':
            case 'purge':
            case 'put':
            case 'trace':
                $methodCall = 'add' . ucfirst($method);
                /** @var RouteInterface $route */
                $route = self::weakCallMethod($this, $methodCall, [$pattern, $paths]);
                break;
            default:
                throw new UnknownHttpMethod($method);
        }

        if (isset($routeData['name'])) {
            $route->setName((string) $routeData['name']);
        }
        if (isset($routeData['hostname'])) {
            $route->setHostname((string) $routeData['hostname']);
        }
    }

    protected function extractRealUri(string $uri): string
    {
        $urlParts = explode("?", $uri, 2);

        return $urlParts[0];
    }

    /**
     * Builds a Group from a config entry and mounts it. Used by loadFromConfig.
     *
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $groupData
     */
    protected function mountGroupFromConfig(array $groupData): void
    {
        /** @var mvc_router_paths|string|null $paths */
        $paths = $groupData['paths'] ?? null;
        $group = new Group($paths);

        if (isset($groupData['prefix'])) {
            /** @var scalar $groupPrefix */
            $groupPrefix = $groupData['prefix'];
            $group->setPrefix((string) $groupPrefix);
        }

        if (isset($groupData['hostname'])) {
            /** @var scalar $groupHostname */
            $groupHostname = $groupData['hostname'];
            $group->setHostname((string) $groupHostname);
        }

        $routes = $groupData['routes'] ?? [];

        if (!is_array($routes)) {
            throw new GroupRoutesMustBeArray();
        }

        /** @var iterable<array<string, mixed>> $routes */

        foreach ($routes as $routeData) {
            if (!isset($routeData['pattern'])) {
                throw new MissingGroupRouteKey("pattern");
            }
            if (!isset($routeData['paths'])) {
                throw new MissingGroupRouteKey("paths");
            }

            /**
             * The two guards above prove both keys are present.
             */
            /** @var mvc_router_config_route $routeData */

            $pattern    = $routeData['pattern'];
            $routePaths = $routeData['paths'];
            $method     = '';

            if (isset($routeData['method'])) {
                $method = strtolower((string) $routeData['method']);
            }

            switch ($method) {
                case '':
                case 'connect':
                case 'delete':
                case 'get':
                case 'head':
                case 'options':
                case 'patch':
                case 'post':
                case 'purge':
                case 'put':
                case 'trace':
                    $methodCall = 'add' . ucfirst($method);
                    /** @var RouteInterface $route */
                    $route = self::weakCallMethod($group, $methodCall, [$pattern, $routePaths]);
                    break;
                default:
                    throw new UnknownHttpMethod($method);
            }

            if (isset($routeData['name'])) {
                $route->setName((string) $routeData['name']);
            }
        }

        $this->mount($group);
    }

    /**
     * Rebuilds the HTTP-method index from the current routes array.
     * Routes with no HTTP method constraint are filed under "*".
     */
    protected function rebuildMethodIndex(): void
    {
        $methodRoutes           = [];
        $candidatesByMethod     = [];
        $positionsByMethod      = [];
        $staticByMethod         = [];
        $staticShadowedByMethod = [];

        /**
         * One pass over the routes: the methods of each route, the
         * single-source per-route metadata cache (keyed by the route's
         * intrinsic id), and the compiled pattern and the host name of each
         * route by its key in the routes array. The passes below read them
         * by position, so they do not call the getters again for each method
         * bucket.
         */
        $routeMethods  = [];
        $starPositions = [];
        $routeMeta     = [];
        $routePatterns = [];
        $routeHosts    = [];

        foreach ($this->routes as $routeIndex => $route) {
            /**
             * One call for the data of the route.
             */
            $routeData        = $route->getIndexData();
            $methods          = $routeData[0];
            $candidatePattern = $routeData[1];
            $candidateHost    = $routeData[2];

            $routeMeta[$routeData[5]] = [
                "pattern"     => $candidatePattern,
                "isRegex"     => str_contains($candidatePattern, "^"),
                "hostname"    => $candidateHost,
                "hostRegex"   => $routeData[3],
                "beforeMatch" => $routeData[4],
            ];

            $routePatterns[$routeIndex] = $candidatePattern;
            $routeHosts[$routeIndex]    = $candidateHost;

            if (null === $methods) {
                $methodRoutes["*"][] = $route;
                $starPositions[]     = $routeIndex;
            } else {
                /**
                 * Keep the methods of each route that has methods, for the
                 * method buckets below. A route with no entry has no methods.
                 */
                $routeMethods[$routeIndex] = $methods;

                if (is_string($methods)) {
                    $methods = [$methods];
                }

                foreach ($methods as $method) {
                    $methodRoutes[$method][] = $route;
                }
            }
        }

        $starRoutes = $methodRoutes["*"] ?? [];

        foreach ($methodRoutes as $method => $methodSpecific) {
            if ($method === "*") {
                $candidatesByMethod["*"] = $starRoutes;
                $positionsByMethod["*"]  = $starPositions;
                continue;
            }

            /**
             * Build the bucket by walking the routes in their original
             * attach order, keeping both method-specific routes and the
             * unconstrained "*" routes. array_merge() would place every
             * method-specific route ahead of the "*" routes regardless of
             * when each was attached, inverting the reverse-iteration
             * priority that route matching relies on (see #17062).
             */
            $bucket    = [];
            $positions = [];

            foreach ($this->routes as $routeIndex => $route) {
                $methods = $routeMethods[$routeIndex] ?? null;

                if (null === $methods) {
                    $bucket[]    = $route;
                    $positions[] = $routeIndex;
                } elseif (is_string($methods)) {
                    if ($methods === $method) {
                        $bucket[]    = $route;
                        $positions[] = $routeIndex;
                    }
                } elseif (in_array($method, $methods, true)) {
                    $bucket[]    = $route;
                    $positions[] = $routeIndex;
                }
            }

            $candidatesByMethod[$method] = $bucket;
            $positionsByMethod[$method]  = $positions;
        }

        /**
         * Build the static-route hash + shadow flags. For each method bucket
         * (already merged with "*" routes), walk in attach order; when a
         * regex route is encountered, mark any earlier-registered static URI
         * it would match as shadowed. The fast path consults staticByMethod
         * only when staticShadowedByMethod has no entry for that URI.
         */
        foreach ($candidatesByMethod as $method => $candidates) {
            $positions = $positionsByMethod[$method];

            foreach ($candidates as $bucketIdx => $bucketRoute) {
                $bucketPattern = $routePatterns[$positions[$bucketIdx]];

                if (!str_contains($bucketPattern, "^")) {
                    $staticByMethod[$method][$bucketPattern][] = $bucketRoute;

                    /**
                     * A later static route for a URI overrides an earlier regex
                     * that shadowed it, so clear any stale shadow flag - the
                     * last-registered route must win. Only a route with no host
                     * name and no beforeMatch always wins. The fast path can
                     * skip the other routes, and then go to an earlier static
                     * route past the regex route.
                     */
                    if (
                        isset($staticShadowedByMethod[$method][$bucketPattern])
                        && $routeHosts[$positions[$bucketIdx]] === null
                        && $routeMeta[$bucketRoute->getRouteId()]["beforeMatch"] === null
                    ) {
                        unset($staticShadowedByMethod[$method][$bucketPattern]);
                    }
                } elseif (isset($staticByMethod[$method])) {
                    foreach ($staticByMethod[$method] as $staticUri => $_unusedList) {
                        if (self::weakCallArray('preg_match', [$bucketPattern, $staticUri])) {
                            $staticShadowedByMethod[$method][$staticUri] = true;
                        }
                    }
                }
            }
        }

        /**
         * Hostname bucketing: split each method bucket into hostname-keyed
         * sub-buckets and a hostname-less list. Routes are referenced by
         * their integer index into candidatesByMethod[method].
         */
        $hostnameByMethod     = [];
        $hostnameLessByMethod = [];

        foreach ($positionsByMethod as $method => $positions) {
            $hostnameByMethod[$method]     = [];
            $hostnameLessByMethod[$method] = [];

            foreach ($positions as $bucketIdx => $routeIndex) {
                $bucketHostname = $routeHosts[$routeIndex];

                if ($bucketHostname === null) {
                    $hostnameLessByMethod[$method][] = $bucketIdx;
                } else {
                    $hostnameByMethod[$method][$bucketHostname][] = $bucketIdx;
                }
            }
        }

        /**
         * Combined-regex builder: for each method bucket without hostname
         * constraints, combine all regex routes into a single PCRE pattern
         * with (?|...) branch reset and (*:N) mark labels. Alternatives
         * are ordered in reverse-attach so PCRE's left-to-right first-match
         * yields reverse-iteration semantics.
         */
        $combinedRegexByMethod = [];
        $combinedRegexMarkMap  = [];
        $combinedRegexDisabled = [];

        foreach ($positionsByMethod as $method => $positions) {
            if (!empty($hostnameByMethod[$method])) {
                $combinedRegexDisabled[$method] = true;
                continue;
            }

            $combinedAlternatives = [];
            $combinedMark         = [];

            foreach ($positions as $bucketIdx => $routeIndex) {
                $bucketPattern = $routePatterns[$routeIndex];

                if (!str_contains($bucketPattern, '^')) {
                    continue;
                }

                /**
                 * The pattern must have the shape "#^<body>$#u", the shape of
                 * the compiled route patterns. Another shape disables the
                 * bucket.
                 */
                if (!str_starts_with($bucketPattern, '#^') || !str_ends_with($bucketPattern, '$#u')) {
                    $combinedRegexDisabled[$method] = true;
                    $combinedAlternatives           = [];
                    break;
                }

                $combinedBody = substr($bucketPattern, 2, -3);

                /**
                 * An empty body, a body on more than one line or a named group
                 * disables the bucket. In a (?|...) group two names on one
                 * group number do not compile, and a name of one route goes
                 * into the matches of another route. A named group starts with
                 * "(?", so the regular expression runs only for such a body.
                 */
                if (
                    $combinedBody === ''
                    || str_contains($combinedBody, "\n")
                    || (str_contains($combinedBody, '(?') && preg_match('/\\(\\?(?:P?<[^=!]|\')/', $combinedBody))
                ) {
                    $combinedRegexDisabled[$method] = true;
                    $combinedAlternatives           = [];
                    break;
                }

                /**
                 * A "|" outside a group splits the route into two alternatives
                 * of the chunk. Both are anchored at the two ends, and only the
                 * last one has the label. The bucket is not combined.
                 */
                if (str_contains($combinedBody, '|') && $this->hasTopLevelAlternation($combinedBody)) {
                    $combinedRegexDisabled[$method] = true;
                    $combinedAlternatives           = [];
                    break;
                }

                $combinedAlternatives[]             = $combinedBody . '(*:' . $bucketIdx . ')';
                $combinedMark[(string) $bucketIdx]  = $bucketIdx;
            }

            if (isset($combinedRegexDisabled[$method])) {
                continue;
            }

            if (empty($combinedAlternatives)) {
                continue;
            }

            /**
             * Reverse alternatives so PCRE's left-to-right first-match
             * gives reverse-attach-wins. Then chunk into groups of
             * REGEX_CHUNK_SIZE so each chunk stays below the PCRE
             * optimizer cliff. chunks[0] holds the LATEST-attached batch
             * - handle() tries chunks 0..N in order.
             */
            $combinedAlternatives = array_reverse($combinedAlternatives);
            $reversedMarkIds      = array_reverse(array_keys($combinedMark));

            $chunkedPatterns = [];
            $chunkedMarkMaps = [];
            $chunkOffset     = 0;

            while ($chunkOffset < count($combinedAlternatives)) {
                $chunkSlice      = array_slice($combinedAlternatives, $chunkOffset, self::REGEX_CHUNK_SIZE);
                $chunkMarkSubset = array_slice($reversedMarkIds, $chunkOffset, self::REGEX_CHUNK_SIZE);
                $chunkSliceMap   = [];

                foreach ($chunkMarkSubset as $chunkMarkId) {
                    $chunkSliceMap[$chunkMarkId] = $combinedMark[$chunkMarkId];
                }

                $chunkPattern = '#^(?|' . implode('|', $chunkSlice) . ')$#u';

                /**
                 * A route pattern that does not compile breaks its chunk, and
                 * the fast path would go to the next chunk. The per-route loop
                 * must try the routes of this bucket in order, so the bucket
                 * is not combined. A chunk that compiles here stays in the
                 * PCRE cache for handle().
                 */
                if (preg_match($chunkPattern, '') === false) {
                    $combinedRegexDisabled[$method] = true;

                    break;
                }

                $chunkedPatterns[] = $chunkPattern;
                $chunkedMarkMaps[] = $chunkSliceMap;
                $chunkOffset      += self::REGEX_CHUNK_SIZE;
            }

            if (isset($combinedRegexDisabled[$method])) {
                continue;
            }

            $combinedRegexByMethod[$method] = $chunkedPatterns;
            $combinedRegexMarkMap[$method]  = $chunkedMarkMaps;
        }

        $this->methodRoutes           = $methodRoutes;
        $this->candidatesByMethod     = $candidatesByMethod;
        $this->routeMeta              = $routeMeta;
        $this->staticByMethod         = $staticByMethod;
        $this->staticShadowedByMethod = $staticShadowedByMethod;
        $this->hostnameByMethod       = $hostnameByMethod;
        $this->hostnameLessByMethod   = $hostnameLessByMethod;
        $this->combinedRegexByMethod  = $combinedRegexByMethod;
        $this->combinedRegexMarkMap   = $combinedRegexMarkMap;
        $this->combinedRegexDisabled  = $combinedRegexDisabled;
        $this->methodRoutesDirty      = false;
    }

    /**
     * Checks if a regular expression body has a "|" outside a group. The
     * check skips escaped characters and character classes.
     */
    private function hasTopLevelAlternation(string $body): bool
    {
        $classLength  = 0;
        $classNegated = false;
        $depth        = 0;
        $escaped      = false;
        $inClass      = false;
        $length       = strlen($body);

        for ($index = 0; $index < $length; $index++) {
            $ch = $body[$index];

            if ($escaped) {
                $escaped = false;

                if ($inClass) {
                    $classLength++;
                }

                continue;
            }

            if ($ch === '\\') {
                $escaped = true;

                continue;
            }

            if ($inClass) {
                /**
                 * A "]" directly after "[" or "[^" is a character of the
                 * class.
                 */
                if ($ch === '^' && $classLength === 0 && !$classNegated) {
                    $classNegated = true;
                } elseif ($ch === ']' && $classLength > 0) {
                    $inClass = false;
                } else {
                    $classLength++;
                }

                continue;
            }

            if ($ch === '[') {
                $inClass      = true;
                $classLength  = 0;
                $classNegated = false;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === '|' && $depth === 0) {
                return true;
            }
        }

        return false;
    }
}
