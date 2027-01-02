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

namespace Phalcon\Mvc\View;

use Closure;
use Phalcon\Contracts\View\Renderer;
use Phalcon\Di\DiInterface;
use Phalcon\Di\Injectable;
use Phalcon\Events\EventsAwareInterface;
use Phalcon\Events\Exception as EventsException;
use Phalcon\Events\ManagerInterface;
use Phalcon\Events\Traits\EventsAwareTrait;
use Phalcon\Mvc\View\Engine\AbstractEngine;
use Phalcon\Mvc\View\Engine\EngineInterface;
use Phalcon\Mvc\View\Engine\Php as PhpEngine;
use Phalcon\Mvc\View\Exceptions\InvalidEngineRegistration;
use Phalcon\Mvc\View\Exceptions\SimpleViewNotFound;
use Phalcon\Mvc\View\Exceptions\SimpleViewServicesUnavailable;
use Phalcon\Mvc\View\Traits\ViewParamsTrait;
use Phalcon\Mvc\ViewBaseInterface;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\FileTrait;
use Phalcon\Traits\Support\Helper\Str\DirSeparatorTrait;

use function array_merge;
use function call_user_func;
use function is_array;
use function is_object;
use function is_string;
use function ob_end_clean;
use function ob_start;

/**
 * This component allows to render views without hierarchical levels
 *
 *```php
 * use Phalcon\Mvc\View\Simple as View;
 *
 * $view = new View();
 *
 * // Render a view
 * echo $view->render(
 *     "templates/my-view",
 *     [
 *         "some" => $param,
 *     ]
 * );
 *
 * // Or with filename with extension
 * echo $view->render(
 *     "templates/my-view.volt",
 *     [
 *         "parameter" => $here,
 *     ]
 * );
 *```
 */
class Simple extends Injectable implements ViewBaseInterface, EventsAwareInterface, Renderer
{
    use DirSeparatorTrait;
    use EventsAwareTrait;
    use FileTrait;
    use ViewParamsTrait;
    use WeakTypesTrait;

    protected string $activeRenderPath;

    /**
     * @var EngineInterface[]|false
     *
     * @phpstan-var array<string, EngineInterface>|false
     */
    protected array | false $engines = false; // TODO: Change to default null or empty array

    protected string $viewsDir;

    /**
     * Phalcon\Mvc\View\Simple constructor
     *
     * @phpstan-param array<string, mixed> $options
     */
    public function __construct(
        protected array $options = []
    ) {
    }

    /**
     * Magic method to retrieve a variable passed to the view
     *
     *```php
     * echo $this->view->products;
     *```
     *
     * @return mixed
     */
    public function __get(string $key)
    {
        return $this->viewParams[$key] ?? null;
    }

    /**
     * Magic method to pass variables to the views
     *
     *```php
     * $this->view->products = $products;
     *```
     */
    public function __set(string $key, mixed $value): void
    {
        $this->viewParams[$key] = $value;
    }

    /**
     * Returns the path of the view that is currently rendered
     */
    public function getActiveRenderPath(): string
    {
        return $this->activeRenderPath;
    }

    /**
     * Gets views directory
     */
    public function getViewsDir(): string
    {
        return $this->viewsDir;
    }

    /**
     * Renders a partial view
     *
     * ```php
     * // Show a partial inside another view
     * $this->partial("shared/footer");
     * ```
     *
     * ```php
     * // Show a partial inside another view with parameters
     * $this->partial(
     *     "shared/footer",
     *     [
     *         "content" => $html,
     *     ]
     * );
     * ```
     *
     * @throws EventsException
     * @throws Exception
     */
    public function partial(string $partialPath, mixed $params = null): void
    {
        $viewParams = $this->viewParams;

        /**
         * Start output buffering
         */
        ob_start();

        /**
         * If the developer pass an array of variables we create a new virtual
         * symbol table
         */
        if (is_array($params)) {
            /**
             * Merge or assign the new params as parameters
             */
            $mergedParams = array_merge($viewParams, $params);

            /**
             * Start a new scope for the partial
             */
            $scopes = $this->newScope(false === $this->engines ? [] : $this->engines);
        } else {
            $mergedParams = $params;
            $scopes       = [];
        }

        /**
         * Call engine render, this checks in every registered engine for the partial
         */
        $this->internalRender($partialPath, $mergedParams);

        /**
         * Now we need to restore the original view parameters
         */
        if (is_array($params)) {
            /**
             * Restore the original view params and scope
             */
            $this->viewParams = $viewParams;
            $this->restoreScope($scopes);
        }

        ob_end_clean();

        /**
         * Content is output to the parent view
         */
        echo $this->content;
    }

    /**
     * Register templating engines
     *
     *```php
     * $this->view->registerEngines(
     *     [
     *         ".phtml" => \Phalcon\Mvc\View\Engine\Php::class,
     *         ".volt"  => \Phalcon\Mvc\View\Engine\Volt::class,
     *         ".mhtml" => \MyCustomEngine::class,
     *     ]
     * );
     *```
     *
     * @phpstan-param array<string, mixed> $engines
     */
    public function registerEngines(array $engines): void
    {
        $this->registeredEngines = $engines;
    }

    /**
     * Renders a view
     *
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function render(string $path, array $params = []): string
    {
        /**
         * Start a new scope for the templates, the same as the new symbol
         * table in cphalcon
         */
        $scopes = $this->newScope(false === $this->engines ? [] : $this->engines);

        ob_start();

        /**
         * Merge parameters
         */
        $mergedParams = array_merge($this->viewParams, $params);

        /**
         * internalRender is also reused by partials
         */
        $this->internalRender($path, $mergedParams);

        ob_end_clean();

        $this->restoreScope($scopes);

        return $this->content;
    }

    /**
     * Sets the events manager
     */
    public function setEventsManager(ManagerInterface $eventsManager): void
    {
        $this->eventsManager = $eventsManager;
    }

    /**
     * Adds parameters to views (alias of setVar)
     *
     *```php
     * $this->view->setParamToView("products", $products);
     *```
     *
     * @return Simple
     *
     * @phpstan-return static
     */
    public function setParamToView(string $key, mixed $value): static
    {
        return $this->setVar($key, $value);
    }

    /**
     * Set all the render params
     *
     *```php
     * $this->view->setVars(
     *     [
     *         "products" => $products,
     *     ]
     * );
     *```
     *
     * @return $this
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function setVars(array $params, bool $merge = true): static
    {
        if (true === $merge) {
            $params = array_merge($this->viewParams, $params);
        }

        $this->viewParams = $params;

        return $this;
    }

    /**
     * Sets views directory
     */
    public function setViewsDir(string $viewsDir): void
    {
        $this->viewsDir = $this->toDirSeparator($viewsDir);
    }

    /**
     * Tries to render the view with every engine registered in the component
     *
     * @throws Exception
     * @throws EventsException
     */
    final protected function internalRender(string $path, mixed $params): void
    {
        if (null !== $this->eventsManager) {
            $this->activeRenderPath = $path;
        }

        /**
         * Call beforeRender if there is an events manager
         */
        if (false === $this->fireManagerEvent("view:beforeRender")) {
            $this->content = '';

            return;
        }

        $notExists    = true;
        $mustClean    = true;
        /**
         * Resolve "." and ".." path segments so a crafted view path cannot
         * climb out of the views directory, while still allowing
         * sub-directories and absolute paths (CWE-22). A ".." removes the
         * previous segment. At the top level, or at the root of an absolute
         * path, the ".." is dropped. Backslashes are separators on Windows,
         * so they are normalized first.
         */
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if (count($segments) > 0 && $segments[count($segments) - 1] !== '') {
                    array_pop($segments);
                }

                continue;
            }

            $segments[] = $segment;
        }

        $path = implode('/', $segments);

        $viewsDirPath = $this->viewsDir . $path;

        /**
         * Load the template engines
         */
        $engines = $this->loadTemplateEngines();

        /**
         * Views are rendered in each engine
         */
        foreach ($engines as $extension => $engine) {
            if ($this->phpFileExists($viewsDirPath . $extension)) {
                $viewEnginePath = $viewsDirPath . $extension;
            } elseif (
                self::weakCallArray('str_ends_with', [$viewsDirPath, $extension]) &&
                $this->phpFileExists($viewsDirPath)
            ) {
                /**
                 * if passed filename with engine extension
                 */

                $viewEnginePath = $viewsDirPath;
            } else {
                continue;
            }

            /**
             * Call beforeRenderView if there is an events manager available
             */
            if (false === $this->fireManagerEvent("view:beforeRenderView", $viewEnginePath)) {
                continue;
            }

            $engine->render($viewEnginePath, $params, $mustClean);

            $notExists = false;

            /**
             * Call afterRenderView if there is an events manager available
             */
            $this->fireManagerEvent("view:afterRenderView");

            break;
        }

        /**
         * Always throw an exception if the view does not exist
         */
        if ($notExists) {
            throw new SimpleViewNotFound($viewsDirPath);
        }

        /**
         * Call afterRender event
         */
        $this->fireManagerEvent("view:afterRender");
    }

    /**
     * Loads registered template engines, if none are registered it will use
     * Phalcon\Mvc\View\Engine\Php
     *
     * @return array|EngineInterface[]
     * @throws Exception
     *
     * @phpstan-return array<string, EngineInterface>
     */
    protected function loadTemplateEngines(): array
    {
        /**
         * If the engines aren't initialized 'engines' is false
         */
        if (false === $this->engines) {
            $engines = [];
            if (empty($this->registeredEngines)) {
                /**
                 * We use Phalcon\Mvc\View\Engine\Php as default
                 * Use .phtml as extension for the PHP engine
                 */
                $engines[".phtml"] = new PhpEngine($this, $this->container);
            } else {
                if (!is_object($this->container)) {
                    throw new SimpleViewServicesUnavailable();
                }

                foreach ($this->registeredEngines as $extension => $engineService) {
                    if (is_object($engineService)) {
                        /**
                         * Engine can be a closure
                         */
                        if ($engineService instanceof Closure) {
                            $engineService = Closure::bind(
                                $engineService,
                                $this->container
                            );

                            $engineObject = call_user_func(
                                $engineService,
                                $this
                            );
                        } else {
                            $engineObject = $engineService;
                        }
                    } elseif (is_string($engineService)) {
                        /**
                         * Engine can be a string representing a service in the DI
                         */
                        if ($this->container instanceof DiInterface) {
                            $engineObject = $this->container->getShared(
                                $engineService,
                                [
                                    $this,
                                ]
                            );
                        } else {
                            $engineObject = $this->container->get(
                                $engineService,
                                [
                                    $this,
                                ]
                            );
                        }
                    } else {
                        /** @var InvalidEngineRegistration $exception */
                        $exception = self::weakNew(InvalidEngineRegistration::class, [$extension]);
                        throw $exception;
                    }

                    $engines[$extension] = $engineObject;
                }
            }

            /** @var array<string, EngineInterface> $engines */
            $this->engines = $engines;
        }

        /** @var array<string, EngineInterface> $loadedEngines */
        $loadedEngines = $this->engines;

        return $loadedEngines;
    }

    /**
     * Gives each engine a new, empty scope, the same as a new symbol table in
     * cphalcon. Returns the engines with their old scopes, for
     * restoreScope().
     *
     * @phpstan-param array<array-key, mixed> $engines
     *
     * @phpstan-return array<int, array{0: AbstractEngine, 1: array<string, mixed>}>
     */
    private function newScope(array $engines): array
    {
        $scopes = [];
        foreach ($engines as $engine) {
            /**
             * The same engine can be registered for more than one extension
             */
            if ($engine instanceof AbstractEngine && !isset($scopes[spl_object_id($engine)])) {
                $scopes[spl_object_id($engine)] = [$engine, $engine->getScope()];
                $engine->setScope([]);
            }
        }

        return $scopes;
    }

    /**
     * Gives each engine the scope that it had before newScope(). The engines
     * of a view share one scope, so the first saved scope must be the last
     * one to go back.
     *
     * @phpstan-param array<int, array{0: AbstractEngine, 1: array<string, mixed>}> $scopes
     */
    private function restoreScope(array $scopes): void
    {
        foreach (array_reverse($scopes) as [$engine, $scope]) {
            $engine->setScope($scope);
        }
    }
}
