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

use Phalcon\Contracts\Mvc\MvcTypes;
use Phalcon\Mvc\Router\Exceptions\InvalidRoutePaths;

use function array_flip;
use function array_merge;
use function array_pop;
use function explode;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function str_replace;
use function str_split;
use function strlen;
use function substr;

/**
 * This class represents every route added to the router
 *
 * @phpstan-import-type mvc_router_converters from MvcTypes
 * @phpstan-import-type mvc_router_http_methods from MvcTypes
 * @phpstan-import-type mvc_router_index_data from MvcTypes
 * @phpstan-import-type mvc_router_named_params from MvcTypes
 * @phpstan-import-type mvc_router_paths from MvcTypes
 * @phpstan-import-type mvc_router_reversed_paths from MvcTypes
 */
class Route implements RouteInterface
{
    protected static int $uniqueId = 0;

    /**
     * @phpstan-var callable|null
     */
    protected mixed $beforeMatch = null;

    /**
     * Cached compiled hostname regex. `false` means "not yet computed";
     * `null` means "hostname is literal - use string equality"; any string
     * means "use this as the PCRE pattern."
     */
    protected false | string | null $compiledHostName = false;

    protected string | null $compiledPattern = null;

    /**
     * @phpstan-var mvc_router_converters
     */
    protected array $converters = [];

    protected GroupInterface | null $group = null;

    protected string | null $hostname = null;

    /**
     * @phpstan-var callable|null
     */
    protected mixed $match = null;

    /**
     * @phpstan-var mvc_router_http_methods|string|null
     */
    protected array | string | null $methods = [];

    protected string | null $name = null;

    /**
     * @phpstan-var mvc_router_paths
     */
    protected array $paths = [];

    protected string $pattern = '';

    protected string $routeId = "";

    /**
     * Phalcon\Mvc\Router\Route constructor
     *
     * @throws Exception
     */
    public function __construct(
        string $pattern,
        mixed $paths = null,
        mixed $httpMethods = null
    ) {
        // Configure the route (extract parameters, paths, etc)
        $this->reConfigure($pattern, $paths);

        /**
         * Update the HTTP method constraints. The same as via(), with no
         * method call.
         *
         * @var mvc_router_http_methods|string|null $methods
         */
        $methods       = self::checkHttpMethods($httpMethods);
        $this->methods = $methods;

        // Get the unique Id from the static member uniqueId
        $uniqueId = self::$uniqueId;

        // TODO: Add a function that increase static members
        $this->routeId  = (string)$uniqueId;
        self::$uniqueId = $uniqueId + 1;
    }

    /**
     * Returns routePaths
     *
     * @throws Exception
     *
     * @phpstan-return mvc_router_paths
     */
    public static function getRoutePaths(mixed $paths = null): array
    {
        if ($paths === null) {
            $paths = [];
        }

        if (is_string($paths)) {
            $moduleName     = null;
            $controllerName = null;
            $actionName     = null;

            // Explode the short paths using the :: separator
            $parts = explode("::", $paths);

            // Create the array paths dynamically
            switch (count($parts)) {
                case 3:
                    $moduleName     = $parts[0];
                    $controllerName = $parts[1];
                    $actionName     = $parts[2];
                    break;

                case 2:
                    $controllerName = $parts[0];
                    $actionName     = $parts[1];
                    break;

                case 1:
                    $controllerName = $parts[0];
                    break;
            }

            $routePaths = [];

            // Process module name
            if ($moduleName !== null) {
                $routePaths["module"] = $moduleName;
            }

            // Process controller name
            if ($controllerName !== null) {
                // Check if we need to obtain the namespace
                if (str_contains($controllerName, "\\")) {
                    $controllerNameArray = explode("\\", $controllerName);

                    // Extract the real class name from the namespaced class
                    $realClassName = array_pop($controllerNameArray);

                    // Extract the namespace from the namespaced class
                    $namespaceName = implode("\\", $controllerNameArray);

                    // Update the namespace
                    if ($namespaceName) {
                        $routePaths["namespace"] = $namespaceName;
                    }
                } else {
                    $realClassName = $controllerName;
                }

                $routePaths["controller"] = $realClassName;
            }

            // Process action name
            if ($actionName !== null) {
                $routePaths["action"] = $actionName;
            }
        } else {
            $routePaths = $paths;
        }

        if (!is_array($routePaths)) {
            throw new InvalidRoutePaths();
        }

        /**
         * The guard above proves the value is an array of route paths.
         */
        /** @var mvc_router_paths $routePaths */

        return $routePaths;
    }

    /**
     * Resets the internal route id generator
     */
    public static function reset(): void
    {
        self::$uniqueId = 0;
    }

    /**
     * cphalcon keeps a value that is not an array or a string. Its router then
     * gives a PHP warning and does not match the route. The property here has a
     * type and cannot keep the value, so this method throws an exception.
     *
     * @throws \Exception
     */
    private static function checkHttpMethods(mixed $httpMethods): mixed
    {
        if (is_scalar($httpMethods) && !is_string($httpMethods)) {
            throw new \Exception('The argument is not initialized or iterable()');
        }

        return $httpMethods;
    }

    /**
     * Sets a callback that is called if the route is matched.
     * The developer can implement any arbitrary conditions here
     * If the callback returns false the route is treated as not matched
     *
     *```php
     * $router->add(
     *     "/login",
     *     [
     *         "module"     => "admin",
     *         "controller" => "session",
     *     ]
     * )->beforeMatch(
     *     function ($uri, $route) {
     *         // Check if the request was made with Ajax
     *         if ($_SERVER["HTTP_X_REQUESTED_WITH"] === "xmlhttprequest") {
     *             return false;
     *         }
     *
     *         return true;
     *     }
     * );
     *```
     */
    public function beforeMatch(mixed $callback): RouteInterface
    {
        /** @var callable|null $beforeMatch */
        $beforeMatch = $callback;

        $this->beforeMatch = $beforeMatch;

        return $this;
    }

    /**
     * Replaces placeholders from pattern returning a valid PCRE regular expression
     */
    public function compilePattern(string $pattern): string
    {
        // If a pattern contains ':', maybe there are placeholders to replace
        if (str_contains($pattern, ":")) {
            $idPattern = "/([\\w0-9\\_\\-]+)";
            $map       = [
                "/:module"     => $idPattern,
                "/:controller" => $idPattern,
                "/:namespace"  => $idPattern,
                "/:action"     => $idPattern,
                "/:params"     => "(/.*)?",
                "/:int"        => "/([0-9]+)",
            ];

            $pattern = str_replace(array_keys($map), array_values($map), $pattern);
        }

        /**
         * Check if the pattern has parentheses or square brackets in order to
         * add the regex delimiters
         *
         * `u` flag is required to support unicode
         */
        if (str_contains($pattern, "(") || str_contains($pattern, "[")) {
            return "#^" . $pattern . "$#u";
        }

        return $pattern;
    }

    /**
     * {@inheritdoc}
     */
    public function convert(string $name, mixed $converter): RouteInterface
    {
        /**
         * The converter is invoked when the route matches, so a value that
         * is not callable fails there, as it does in the Zephir source.
         */
        /** @var callable $converter */
        $this->converters[$name] = $converter;

        return $this;
    }

    /**
     * Extracts parameters from a string
     *
     * @phpstan-return mvc_router_named_params|false
     */
    public function extractNamedParams(string $pattern): array | bool
    {
        $bracketCount     = 0;
        $intermediate     = 0;
        $marker           = 0;
        $numberMatches    = 0;
        $notValid         = false;
        $parenthesesCount = 0;
        $prevCh           = '\0';
        $runStart         = -1;

        if (strlen($pattern) === 0) {
            return false;
        }

        $matches = [];
        $route   = "";

        $arrayPattern = str_split($pattern);
        foreach ($arrayPattern as $cursor => $ch) {
            if ($parenthesesCount === 0) {
                if ($ch === '{') {
                    if ($bracketCount === 0) {
                        $marker       = $cursor + 1;
                        $intermediate = 0;
                        $notValid     = false;
                    }

                    $bracketCount++;
                } elseif ($ch === '}') {
                    $bracketCount--;

                    if ($intermediate > 0 && $bracketCount === 0) {
                        $numberMatches++;
                        $variable = null;
                        $regexp   = null;
                        $item     = substr($pattern, $marker, $cursor - $marker);

                        /**
                         * Before PHP 8.2, str_split('') returns [''] and not
                         * []. An empty item has no characters to check.
                         */
                        $arrayItem = '' === $item ? [] : str_split($item);
                        foreach ($arrayItem as $cursorVar => $char) {
                            if ($char == '\0') {
                                break;
                            }

                            if (
                                $cursorVar === 0 &&
                                !(
                                    ($char >= 'a' && $char <= 'z') ||
                                    ($char >= 'A' && $char <= 'Z')
                                )
                            ) {
                                $notValid = true;

                                break;
                            }

                            if (
                                ($char >= 'a' && $char <= 'z') ||
                                ($char >= 'A' && $char <= 'Z') ||
                                ($char >= '0' && $char <= '9') ||
                                $char == '-' ||
                                $char == '_' ||
                                $char == ':'
                            ) {
                                if ($char == ':') {
                                    $variable = substr($item, 0, $cursorVar);
                                    $regexp   = substr($item, $cursorVar + 1);

                                    break;
                                }
                            } else {
                                $notValid = true;

                                break;
                            }
                        }

                        if (!$notValid) {
                            $tmp = $numberMatches;

                            if ($variable && $regexp) {
                                $foundPattern = 0;
                                $arrayRegexp  = str_split($regexp);
                                foreach ($arrayRegexp as $char) {
                                    if ($char === '\0') {
                                        break;
                                    }

                                    if (!$foundPattern) {
                                        if ($char === '(') {
                                            $foundPattern = 1;
                                        }
                                    } else {
                                        if ($char === ')') {
                                            $foundPattern = 2;

                                            break;
                                        }
                                    }
                                }

                                if ($foundPattern !== 2) {
                                    $route .= "(" . $regexp . ")";
                                } else {
                                    $route .= $regexp;
                                }

                                $matches[$variable] = $tmp;
                            } else {
                                $route          .= "([^/]*)";
                                $matches[$item] = $tmp;
                            }
                        } else {
                            $route .= "{" . $item . "}";
                        }

                        continue;
                    }
                }
            }

            if ($bracketCount === 0) {
                if ($ch === '(') {
                    $parenthesesCount++;
                } elseif ($ch === ')') {
                    $parenthesesCount--;

                    if ($parenthesesCount === 0) {
                        $numberMatches++;
                    }
                }
            }

            if ($bracketCount > 0) {
                /**
                 * A character in braces does not go into the route. Append
                 * the open run of plain characters first.
                 */
                if ($runStart >= 0) {
                    $route   .= substr($pattern, $runStart, $cursor - $runStart);
                    $runStart = -1;
                }

                $intermediate++;
            } else {
                if (
                    $parenthesesCount === 0 && $prevCh !== '\\' && ($ch === '.' ||
                        $ch === '+' ||
                        $ch === '|' ||
                        $ch === '#')
                ) {
                    /**
                     * Append the open run, then the escape character. The
                     * escaped character starts a new run.
                     */
                    if ($runStart >= 0) {
                        $route .= substr($pattern, $runStart, $cursor - $runStart);
                    }

                    $route   .= '\\';
                    $runStart = $cursor;
                }

                if ($runStart < 0) {
                    $runStart = $cursor;
                }

                $prevCh = $ch;
            }
        }

        /**
         * Append the last run of plain characters.
         */
        if ($runStart >= 0) {
            $route .= substr($pattern, $runStart);
        }

        return [$route, $matches];
    }

    /**
     * Returns the 'before match' callback if any
     *
     * @return callable|null
     */
    public function getBeforeMatch()
    {
        return $this->beforeMatch;
    }

    /**
     * Returns the compiled hostname regex, or null when the hostname is
     * literal and a string-equality comparison should be used.
     *
     * The result is cached after first computation; setHostname() clears
     * the cache.
     */
    public function getCompiledHostName(): ?string
    {
        if ($this->compiledHostName !== false) {
            return $this->compiledHostName;
        }

        $hostname = $this->hostname;

        if ($hostname === null) {
            $this->compiledHostName = null;
            return null;
        }

        if (!str_contains($hostname, '(')) {
            $this->compiledHostName = null;
            return null;
        }

        if (!str_contains($hostname, '#')) {
            $regexHostName = '#^' . $hostname;

            if (!str_contains($hostname, ':')) {
                $regexHostName .= '(:[[:digit:]]+)?';
            }

            $regexHostName .= '$#i';
        } else {
            $regexHostName = $hostname;
        }

        $this->compiledHostName = $regexHostName;

        return $regexHostName;
    }

    /**
     * Returns the route's compiled pattern
     */
    public function getCompiledPattern(): string
    {
        /**
         * The constructor calls reConfigure(), which always sets the
         * compiled pattern.
         */
        /** @var string $compiledPattern */
        $compiledPattern = $this->compiledPattern;

        return $compiledPattern;
    }

    /**
     * Returns the router converter
     *
     * @phpstan-return mvc_router_converters
     */
    public function getConverters(): array
    {
        return $this->converters;
    }

    /**
     * Returns the group associated with the route
     */
    public function getGroup(): GroupInterface | null
    {
        return $this->group;
    }

    /**
     * Returns the hostname restriction if any
     */
    public function getHostname(): string | null
    {
        return $this->hostname;
    }

    /**
     * Returns the HTTP methods that constraint matching the route
     *
     * @phpstan-return mvc_router_http_methods|string|null
     */
    public function getHttpMethods(): array | string | null
    {
        return $this->methods;
    }

    /**
     * Returns the data that the router needs for its method index, with
     * one call: the HTTP methods, the compiled pattern, the host name, the
     * compiled host name, the beforeMatch callback and the route id, in
     * this order. A route with no host name has no compiled host name, so
     * there is no getCompiledHostName() call for it.
     *
     * @phpstan-return mvc_router_index_data
     */
    public function getIndexData(): array
    {
        /**
         * The constructor calls reConfigure(), which always sets the
         * compiled pattern.
         */
        /** @var string $compiledPattern */
        $compiledPattern  = $this->compiledPattern;
        $compiledHostName = null;

        if ($this->hostname !== null) {
            $compiledHostName = $this->getCompiledHostName();
        }

        return [
            $this->methods,
            $compiledPattern,
            $this->hostname,
            $compiledHostName,
            $this->beforeMatch,
            $this->routeId,
        ];
    }

    /**
     * Returns the 'match' callback if any
     *
     * @return callable|null
     */
    public function getMatch()
    {
        return $this->match;
    }

    /**
     * Returns the route's name
     */
    public function getName(): string | null
    {
        return $this->name;
    }

    /**
     * Returns the paths
     *
     * @phpstan-return mvc_router_paths
     */
    public function getPaths(): array
    {
        return $this->paths;
    }

    /**
     * Returns the route's pattern
     */
    public function getPattern(): string
    {
        return $this->pattern;
    }

    /**
     * Returns the paths using positions as keys and names as values
     *
     * @phpstan-return mvc_router_reversed_paths
     */
    public function getReversedPaths(): array
    {
        return array_flip(
            $this->paths
        );
    }

    /**
     * Returns the route's id
     */
    public function getRouteId(): string
    {
        return $this->routeId;
    }

    /**
     * Allows to set a callback to handle the request directly in the route
     *
     *```php
     * $router->add(
     *     "/help",
     *     []
     * )->match(
     *     function () {
     *         return $this->getResponse()->redirect("https://support.google.com/", true);
     *     }
     * );
     *```
     */
    public function match(mixed $callback): RouteInterface
    {
        /** @var callable|null $match */
        $match = $callback;

        $this->match = $match;

        return $this;
    }

    /**
     * Reconfigure the route adding a new pattern and a set of paths
     *
     * @throws Exception
     */
    public function reConfigure(
        string $pattern,
        mixed $paths = null
    ): void {
        $routePaths = self::getRoutePaths($paths);

        /**
         * If the route starts with '#' we assume that it is a regular expression
         */
        if (!str_starts_with($pattern, "#")) {
            if (str_contains($pattern, "{")) {
                /**
                 * The route has named parameters, so we need to extract them
                 */
                /**
                 * The pattern holds a brace here, so it is not empty and
                 * the extraction always returns the pair.
                 */
                /** @var mvc_router_named_params $extracted */
                $extracted   = $this->extractNamedParams($pattern);
                $pcrePattern = $extracted[0];
                $routePaths  = array_merge($routePaths, $extracted[1]);
            } else {
                $pcrePattern = $pattern;
            }

            /**
             * Transform the route's pattern to a regular expression
             */
            $compiledPattern = $this->compilePattern($pcrePattern);
        } else {
            $compiledPattern = $pattern;
        }

        /**
         * Update the original pattern
         */
        $this->pattern = $pattern;

        /**
         * Update the compiled pattern
         */
        $this->compiledPattern = $compiledPattern;

        /**
         * Update the route's paths
         */
        $this->paths = $routePaths;
    }

    /**
     * Sets the group associated with the route
     */
    public function setGroup(GroupInterface $group): RouteInterface
    {
        $this->group = $group;

        return $this;
    }

    /**
     * Sets a hostname restriction to the route
     *
     *```php
     * $route->setHostname("localhost");
     *```
     */
    public function setHostname(string $hostname): RouteInterface
    {
        $this->hostname         = $hostname;
        $this->compiledHostName = false;

        return $this;
    }

    /**
     * Sets a set of HTTP methods that constraint the matching of the route (alias of via)
     *
     *```php
     * $route->setHttpMethods("GET");
     *
     * $route->setHttpMethods(
     *     [
     *         "GET",
     *         "POST",
     *     ]
     * );
     *```
     */
    public function setHttpMethods(mixed $httpMethods): RouteInterface
    {
        return $this->via($httpMethods);
    }

    /**
     * Sets the route's name
     *
     *```php
     * $router->add(
     *     "/about",
     *     [
     *         "controller" => "about",
     *     ]
     * )->setName("about");
     *```
     */
    public function setName(string $name): RouteInterface
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Sets the route's id. Intended for restoring cached routes - most
     * applications should rely on the auto-incrementing id assigned by
     * the constructor.
     */
    public function setRouteId(string $routeId): RouteInterface
    {
        $this->routeId = $routeId;

        return $this;
    }

    /**
     * Set one or more HTTP methods that constraint the matching of the route
     *
     *```php
     * $route->via("GET");
     *
     * $route->via(
     *     [
     *         "GET",
     *         "POST",
     *     ]
     * );
     *```
     */
    public function via(mixed $httpMethods): RouteInterface
    {
        /** @var mvc_router_http_methods|string|null $methods */
        $methods = self::checkHttpMethods($httpMethods);

        $this->methods = $methods;

        return $this;
    }
}
