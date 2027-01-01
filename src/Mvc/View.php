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

namespace Phalcon\Mvc;

use Closure;
use Phalcon\Di\Injectable;
use Phalcon\Events\EventsAwareInterface;
use Phalcon\Events\Exception as EventsException;
use Phalcon\Events\ManagerInterface;
use Phalcon\Events\Traits\EventsAwareTrait;
use Phalcon\Mvc\View\Engine\AbstractEngine;
use Phalcon\Mvc\View\Engine\EngineInterface;
use Phalcon\Mvc\View\Engine\Php as PhpEngine;
use Phalcon\Mvc\View\Exception;
use Phalcon\Mvc\View\Exceptions\InvalidEngineRegistration;
use Phalcon\Mvc\View\Exceptions\InvalidViewsDirType;
use Phalcon\Mvc\View\Exceptions\ViewNotFound;
use Phalcon\Mvc\View\Exceptions\ViewsDirItemMustBeString;
use Phalcon\Mvc\View\Exceptions\ViewServicesUnavailable;
use Phalcon\Mvc\View\Traits\ViewParamsTrait;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\FileTrait;
use Phalcon\Traits\Support\Helper\Str\DirSeparatorTrait;

use const PHP_OS;

/**
 * Phalcon\Mvc\View is a class for working with the "view" portion of the
 * model-view-controller pattern. That is, it exists to help keep the view
 * script separate from the model and controller scripts. It provides a system
 * of helpers, output filters, and variable escaping.
 *
 * ```php
 * use Phalcon\Mvc\View;
 *
 * $view = new View();
 *
 * // Setting views directory
 * $view->setViewsDir("app/views/");
 *
 * $view->start();
 *
 * // Shows recent posts view (app/views/posts/recent.phtml)
 * $view->render("posts", "recent");
 * $view->finish();
 *
 * // Printing views output
 * echo $view->getContent();
 * ```
 */
class View extends Injectable implements ViewInterface, EventsAwareInterface
{
    use DirSeparatorTrait;
    use EventsAwareTrait;
    use FileTrait;
    use ViewParamsTrait;
    use WeakTypesTrait;

    /**
     * Render Level: To the action view
     */
    public const LEVEL_ACTION_VIEW = 1;

    /**
     * Render Level: Render to the templates "after"
     */
    public const LEVEL_AFTER_TEMPLATE = 4;

    /**
     * Render Level: To the templates "before"
     */
    public const LEVEL_BEFORE_TEMPLATE = 2;

    /**
     * Render Level: To the controller layout
     */
    public const LEVEL_LAYOUT = 3;

    /**
     * Render Level: To the main layout
     */
    public const LEVEL_MAIN_LAYOUT = 5;

    /**
     * Render Level: No render any view
     */
    public const LEVEL_NO_RENDER = 0;

    protected string $actionName;

    /**
     * @phpstan-var list<string>
     */
    protected array $activeRenderPaths = [];

    protected string $basePath = "";

    protected string $controllerName;

    protected int $currentRenderLevel = 0;

    protected bool $disabled = false;

    /**
     * @phpstan-var array<int, bool|int>
     */
    protected array $disabledLevels = [];

    /**
     * @phpstan-var array<string, EngineInterface>|false
     */
    protected array | false $engines = false; // TODO: Make always array

    protected string | null $layout = null;

    protected string $layoutsDir = "";

    protected string $mainView = "index";

    /**
     * @phpstan-var array<string, mixed>
     */
    protected array $params = [];

    protected string $partialsDir = "";

    /**
     * @phpstan-var array{0: string, 1?: string|null}|null
     */
    protected array | null $pickView = null;

    protected int $renderLevel = 5;

    /**
     * @phpstan-var list<string>
     */
    protected array $templatesAfter = [];

    /**
     * @phpstan-var list<string>
     */
    protected array $templatesBefore = [];

    /**
     * @phpstan-var list<string>|string
     */
    protected array | string $viewsDirs = [];

    /**
     * Phalcon\Mvc\View constructor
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
        return $this->getVar($key);
    }

    /**
     * Magic method to retrieve if a variable is set in the view
     *
     *```php
     * echo isset($this->view->products);
     *```
     */
    public function __isset(string $key): bool
    {
        return isset($this->viewParams[$key]);
    }

    /**
     * Magic method to pass variables to the views
     *
     *```php
     * $this->view->products = $products;
     *```
     *
     * @return void
     */
    public function __set(string $key, mixed $value)
    {
        $this->setVar($key, $value);
    }

    /**
     * Resets any template before layouts
     *
     * @return $this
     */
    public function cleanTemplateAfter(): static
    {
        $this->templatesAfter = [];

        return $this;
    }

    /**
     * Resets any "template before" layouts
     *
     * @return $this
     */
    public function cleanTemplateBefore(): static
    {
        $this->templatesBefore = [];

        return $this;
    }

    /**
     * Disables the auto-rendering process
     *
     * @return $this
     */
    public function disable(): static
    {
        $this->disabled = true;

        return $this;
    }

    /**
     * Disables a specific level of rendering
     *
     *```php
     * // Render all levels except ACTION level
     * $this->view->disableLevel(
     *     View::LEVEL_ACTION_VIEW
     * );
     *```
     *
     * @return ViewInterface
     *
     * @phpstan-return static
     */
    public function disableLevel(mixed $level): static
    {
        if (is_array($level)) {
            /** @var array<int, bool|int> $level */
            $this->disabledLevels = $level;
        } else {
            /** @var int $level */
            $this->disabledLevels[$level] = true;
        }

        return $this;
    }

    /**
     * Enables the auto-rendering process
     *
     * @return $this
     */
    public function enable(): static
    {
        $this->disabled = false;

        return $this;
    }

    /**
     * Checks whether view exists
     *
     * @deprecated
     */
    public function exists(string $view): bool
    {
        return $this->has($view);
    }

    /**
     * Finishes the render process by stopping the output buffering
     *
     * @return $this
     */
    public function finish(): static
    {
        ob_end_clean();

        return $this;
    }

    /**
     * Gets the name of the action rendered
     */
    public function getActionName(): string
    {
        return $this->actionName;
    }

    /**
     * Returns the path (or paths) of the views that are currently rendered
     *
     * @phpstan-return list<string>|string
     */
    public function getActiveRenderPath(): array | string
    {
        $activeRenderPath = $this->activeRenderPaths;

        if (is_array($activeRenderPath)) {
            if (count($activeRenderPath) === 1) {
                $activeRenderPath = $activeRenderPath[0];
            } elseif (empty($activeRenderPath)) {
                $activeRenderPath = "";
            }
        }

        return $activeRenderPath;
    }

    /**
     * Gets base path
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * Gets the name of the controller rendered
     */
    public function getControllerName(): string
    {
        return $this->controllerName;
    }

    public function getCurrentRenderLevel(): int
    {
        return $this->currentRenderLevel;
    }

    /**
     * Returns the name of the main view
     */
    public function getLayout(): string | null
    {
        return $this->layout;
    }

    /**
     * Gets the current layouts sub-directory
     */
    public function getLayoutsDir(): string
    {
        return $this->layoutsDir;
    }

    /**
     * Returns the name of the main view
     */
    public function getMainView(): string
    {
        return $this->mainView;
    }

    /**
     * Renders a partial view
     *
     * ```php
     * // Retrieve the contents of a partial
     * echo $this->getPartial("shared/footer");
     * ```
     *
     * ```php
     * // Retrieve the contents of a partial with arguments
     * echo $this->getPartial(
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
    public function getPartial(
        string $partialPath,
        mixed $params = null
    ): string {
        // not liking the ob_* functions here, but it will greatly reduce the
        // amount of double code.
        ob_start();

        $this->partial($partialPath, $params);

        /**
         * The buffer is open, so the call always gives back a string.
         */
        /** @var string $partialContent */
        $partialContent = ob_get_clean();

        return $partialContent;
    }

    /**
     * Gets the current partials sub-directory
     */
    public function getPartialsDir(): string
    {
        return $this->partialsDir;
    }

    /**
     * Perform the automatic rendering returning the output as a string
     *
     * ```php
     * $template = $this->view->getRender(
     *     "products",
     *     "show",
     *     [
     *         "products" => $products,
     *     ]
     * );
     * ```
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function getRender(
        string $controllerName,
        string $actionName,
        array $params = [],
        mixed $configCallback = null
    ): string {
        /**
         * We must to clone the current view to keep the old state
         */
        $view = clone $this;

        /**
         * The component must be reset to its defaults
         */
        $view->reset();

        /**
         * Set the render variables
         */
        $view->setVars($params);

        /**
         * Perform extra configurations over the cloned object
         */
        if (is_object($configCallback)) {
            self::weakCallArray($configCallback, [$view]);
        }

        /**
         * Start the output buffering
         */
        $view->start();

        /**
         * Perform the render passing only the controller and action
         */
        $view->render($controllerName, $actionName);

        /**
         * Stop the output buffering
         */
        $view->finish();

        /**
         * Get the processed content
         */
        return $view->getContent();
    }

    public function getRenderLevel(): int
    {
        return $this->renderLevel;
    }

    /**
     * Gets views directory
     *
     * @phpstan-return list<string>|string
     */
    public function getViewsDir(): array | string
    {
        return $this->viewsDirs;
    }

    /**
     * Checks whether view exists
     */
    public function has(string $view): bool
    {
        $basePath = $this->basePath;
        $engines  = $this->registeredEngines;

        if (empty($engines)) {
            $engines = [
                ".phtml" => PhpEngine::class,
            ];

            $this->registerEngines($engines);
        }

        $extKeys = array_keys($engines);
        foreach ($this->getViewsDirs() as $viewsDir) {
            foreach ($extKeys as $extension) {
                if ($this->phpFileExists($basePath . $viewsDir . $view . $extension)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether automatic rendering is enabled
     */
    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    /**
     * Checks if `pick()` selected a view
     */
    public function isPicked(): bool
    {
        return null !== $this->pickView;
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
     * @return void
     * @throws EventsException
     * @throws Exception
     */
    public function partial(string $partialPath, mixed $params = null)
    {
        /**
         * If the developer pass an array of variables we create a new virtual
         * symbol table
         */
        if (is_array($params)) {
            /**
             * Merge the new params as parameters
             */
            $viewParams = $this->viewParams;
            /** @var array<string, mixed> $mergedParams */
            $mergedParams     = array_merge($viewParams, $params);
            $this->viewParams = $mergedParams;

            /**
             * Start a new scope for the partial
             */
            $scopes = $this->newScope($this->loadTemplateEngines());
        }

        /**
         * Partials are looked up under the partials directory
         * We need to check if the engines are loaded first, this method could
         * be called outside of 'render'
         * Call engine render, this checks in every registered engine for the
         * partial
         */
        /**
         * Resolve "." and ".." path segments so a crafted partial path cannot
         * climb out of the partials directory, while still allowing
         * sub-directories and absolute paths (CWE-22). A ".." removes the
         * previous segment. At the top level, or at the root of an absolute
         * path, the ".." is dropped. Backslashes are separators on Windows,
         * so they are normalized first. A path with no "." and no backslash
         * has no segment to resolve, and it does not change.
         */
        if (str_contains($partialPath, '.') || str_contains($partialPath, '\\')) {
            $segments = [];
            foreach (explode('/', str_replace('\\', '/', $partialPath)) as $segment) {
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

            $partialPath = implode('/', $segments);
        }

        $this->engineRender(
            $this->loadTemplateEngines(),
            $this->partialsDir . $partialPath,
            false,
            false
        );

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
    }

    /**
     * Choose a different view to render instead of last-controller/last-action
     *
     * ```php
     * use Phalcon\Mvc\Controller;
     *
     * class ProductsController extends Controller
     * {
     *     public function saveAction()
     *     {
     *         // Do some save stuff...
     *
     *         // Then show the list view
     *         $this->view->pick("products/list");
     *     }
     * }
     * ```
     *
     * @return $this
     */
    public function pick(mixed $renderView): static
    {
        if (is_array($renderView)) {
            /** @var array{0: string, 1?: string|null} $pickView */
            $pickView = $renderView;
        } else {
            /** @var string $renderView */
            $layout = null;

            if (self::weakCallArray('str_contains', [$renderView, "/"])) {
                $parts  = explode("/", $renderView);
                $layout = $parts[0];
            }

            $pickView = [$renderView];

            if ($layout !== null) {
                $pickView[] = $layout;
            }
        }

        $this->pickView = $pickView;

        return $this;
    }

    /**
     * Processes the view and templates; Fires events if needed
     *
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function processRender(
        string $controllerName,
        string $actionName,
        array $params = [],
        bool $fireEvents = true
    ): bool {
        $this->currentRenderLevel = 0;

        /**
         * If the view is disabled we simply update the buffer from any output
         * produced in the controller
         */
        if ($this->disabled !== false) {
            self::weakWrite($this, 'content', ob_get_contents());

            return false;
        }

        $this->controllerName = $controllerName;
        $this->actionName     = $actionName;

        $this->setVars($params);

        /**
         * Check if there is a layouts directory set
         */
        $layoutsDir = $this->layoutsDir;

        if (!$layoutsDir) {
            $layoutsDir = "layouts/";
        }

        /**
         * Check if the user has defined a custom layout
         */
        $layout = $this->layout;

        if ($layout) {
            $layoutName = $layout;
        } else {
            $layoutName = $controllerName;
        }

        /**
         * Load the template engines
         */
        $engines = $this->loadTemplateEngines();

        /**
         * Check if the user has picked a view different than the automatic
         */
        $pickView = $this->pickView;

        if ($pickView === null) {
            $renderView = $controllerName . "/" . $actionName;
        } else {
            /**
             * The 'picked' view is an array, where the first element is
             * controller and the second the action
             */
            $renderView = $pickView[0];

            if (
                $layoutName === null &&
                isset($pickView[1])
            ) {
                $layoutName = $pickView[1];
            }
        }

        /**
         * Start a new scope for the templates, the same as the new symbol
         * table in cphalcon
         */
        $scopes = $this->newScope($engines);

        /**
         * Call beforeRender if there is an events manager
         */
        if (
            $fireEvents &&
            false === $this->fireManagerEvent("view:beforeRender")
        ) {
            $this->restoreScope($scopes);

            return false;
        }

        /**
         * Get the current content in the buffer maybe some output from the
         * controller?
         */
        self::weakWrite($this, 'content', ob_get_contents());
        $silence = true;

        /**
         * Disabled levels allow to avoid an specific level of rendering
         */
        $disabledLevels = $this->disabledLevels;

        /**
         * Render level will tell use when to stop
         */
        $renderLevel = $this->renderLevel;

        if ($renderLevel) {
            /**
             * Inserts view related to action
             */
            if (
                $renderLevel >= self::LEVEL_ACTION_VIEW &&
                !isset($disabledLevels[self::LEVEL_ACTION_VIEW])
            ) {
                $this->currentRenderLevel = self::LEVEL_ACTION_VIEW;

                self::weakCallMethod(
                    $this,
                    'engineRender',
                    [$engines, $renderView, $silence]
                );
            }

            /**
             * Inserts templates before layout
             */
            if (
                $renderLevel >= self::LEVEL_BEFORE_TEMPLATE &&
                !isset($disabledLevels[self::LEVEL_BEFORE_TEMPLATE])
            ) {
                $this->currentRenderLevel = self::LEVEL_BEFORE_TEMPLATE;
                $templatesBefore          = $this->templatesBefore;
                $silence                  = false;

                foreach ($templatesBefore as $templateBefore) {
                    $this->engineRender(
                        $engines,
                        $layoutsDir . $templateBefore,
                        $silence
                    );
                }

                $silence = true;
            }

            /**
             * Inserts controller layout
             */
            if (
                $renderLevel >= self::LEVEL_LAYOUT &&
                !isset($disabledLevels[self::LEVEL_LAYOUT])
            ) {
                $this->currentRenderLevel = self::LEVEL_LAYOUT;

                $this->engineRender(
                    $engines,
                    $layoutsDir . $layoutName,
                    $silence
                );
            }

            /**
             * Inserts templates after layout
             */
            if (
                $renderLevel >= self::LEVEL_AFTER_TEMPLATE &&
                !isset($disabledLevels[self::LEVEL_AFTER_TEMPLATE])
            ) {
                $this->currentRenderLevel = self::LEVEL_AFTER_TEMPLATE;
                $templatesAfter           = $this->templatesAfter;
                $silence                  = false;

                foreach ($templatesAfter as $templateAfter) {
                    $this->engineRender(
                        $engines,
                        $layoutsDir . $templateAfter,
                        $silence
                    );
                }

                $silence = true;
            }

            /**
             * Inserts main view
             */
            if (
                $renderLevel >= self::LEVEL_MAIN_LAYOUT &&
                !isset($disabledLevels[self::LEVEL_MAIN_LAYOUT])
            ) {
                $this->currentRenderLevel = self::LEVEL_MAIN_LAYOUT;

                $this->engineRender(
                    $engines,
                    $this->mainView,
                    $silence
                );
            }

            $this->currentRenderLevel = 0;
        }

        /**
         * Call afterRender event
         */
        if ($fireEvents) {
            $this->fireManagerEvent("view:afterRender");
        }

        $this->restoreScope($scopes);

        return true;
    }

    /**
     * Register templating engines
     *
     * ```php
     * $this->view->registerEngines(
     *     [
     *         ".phtml" => \Phalcon\Mvc\View\Engine\Php::class,
     *         ".volt"  => \Phalcon\Mvc\View\Engine\Volt::class,
     *         ".mhtml" => \MyCustomEngine::class,
     *     ]
     * );
     * ```
     *
     * @return $this
     *
     * @phpstan-param array<string, mixed> $engines
     */
    public function registerEngines(array $engines): static
    {
        $this->registeredEngines = $engines;

        return $this;
    }

    /**
     * Executes render process from dispatching data
     *
     *```php
     * // Shows recent posts view (app/views/posts/recent.phtml)
     * $view->start()->render("posts", "recent")->finish();
     *```
     *
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function render(
        string $controllerName,
        string $actionName,
        array $params = []
    ): false | static {
        $result = $this->processRender($controllerName, $actionName, $params);

        if (!$result) {
            return false;
        }

        return $this;
    }

    /**
     * Resets the view component to its factory default values
     */
    public function reset(): static
    {
        $this->disabled        = false;
        $this->disabledLevels  = [];
        $this->engines         = false;
        $this->renderLevel     = self::LEVEL_MAIN_LAYOUT;
        $this->content         = "";
        $this->pickView        = null;
        $this->templatesBefore = [];
        $this->templatesAfter  = [];

        return $this;
    }

    /**
     * Sets base path. Depending of your platform, always add a trailing slash
     * or backslash
     *
     * ```php
     * $view->setBasePath(__DIR__ . "/");
     * ```
     *
     * @return $this
     */
    public function setBasePath(string $basePath): static
    {
        $this->basePath = $basePath;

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
     * Change the layout to be used instead of using the name of the latest
     * controller name
     *
     * ```php
     * $this->view->setLayout("main");
     * ```
     *
     * @return $this
     */
    public function setLayout(string $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Sets the layouts sub-directory. Must be a directory under the views
     * directory. Depending of your platform, always add a trailing slash or
     * backslash
     *
     *```php
     * $view->setLayoutsDir("../common/layouts/");
     *```
     *
     * @return $this
     */
    public function setLayoutsDir(string $layoutsDir): static
    {
        $this->layoutsDir = $layoutsDir;

        return $this;
    }

    /**
     * Sets default view name. Must be a file without extension in the views
     * directory
     *
     * ```php
     * // Renders as main view views-dir/base.phtml
     * $this->view->setMainView("base");
     * ```
     *
     * @return $this
     */
    public function setMainView(string $viewPath): static
    {
        $this->mainView = $viewPath;

        return $this;
    }

    /**
     * Adds parameters to views (alias of setVar)
     *
     *```php
     * $this->view->setParamToView("products", $products);
     *```
     *
     * @return $this
     *
     * @phpstan-return static
     */
    public function setParamToView(string $key, mixed $value): static
    {
        return $this->setVar($key, $value);
    }

    /**
     * Sets a partials sub-directory. Must be a directory under the views
     * directory. Depending of your platform, always add a trailing slash or
     * backslash
     *
     *```php
     * $view->setPartialsDir("../common/partials/");
     *```
     *
     * @return $this
     */
    public function setPartialsDir(string $partialsDir): static
    {
        $this->partialsDir = $partialsDir;

        return $this;
    }

    /**
     * Sets the render level for the view
     *
     * ```php
     * // Render the view related to the controller only
     * $this->view->setRenderLevel(
     *     View::LEVEL_LAYOUT
     * );
     * ```
     */
    public function setRenderLevel(int $level): static
    {
        $this->renderLevel = $level;

        return $this;
    }

    /**
     * Sets a "template after" controller layout
     *
     * @return $this
     */
    public function setTemplateAfter(mixed $templateAfter): static
    {
        if (!is_array($templateAfter)) {
            /** @var string $template */
            $template = $templateAfter;

            $this->templatesAfter = [$template];
        } else {
            /** @var list<string> $templates */
            $templates = $templateAfter;

            $this->templatesAfter = $templates;
        }

        return $this;
    }

    /**
     * Sets a template before the controller layout
     *
     * @return $this
     */
    public function setTemplateBefore(mixed $templateBefore): static
    {
        if (!is_array($templateBefore)) {
            /** @var string $template */
            $template = $templateBefore;

            $this->templatesBefore = [$template];
        } else {
            /** @var list<string> $templates */
            $templates = $templateBefore;

            $this->templatesBefore = $templates;
        }

        return $this;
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
        if ($merge) {
            $this->viewParams = array_merge($this->viewParams, $params);
        } else {
            $this->viewParams = $params;
        }

        return $this;
    }

    /**
     * Sets the views directory. Depending of your platform,
     * always add a trailing slash or backslash
     *
     * @return $this
     * @throws Exception
     */
    public function setViewsDir(mixed $viewsDir): static
    {
        if (!is_string($viewsDir) && !is_array($viewsDir)) {
            throw new InvalidViewsDirType();
        }

        if (is_string($viewsDir)) {
            $this->viewsDirs = $this->toDirSeparator($viewsDir);
        } else {
            $newViewsDir = [];

            /**
             * The value is not a string. It is a list of directories.
             */
            /** @var array<array-key, mixed> $directories */
            $directories = $viewsDir;

            foreach ($directories as $position => $directory) {
                if (!is_string($directory)) {
                    throw new ViewsDirItemMustBeString();
                }

                $newViewsDir[$position] = $this->toDirSeparator($directory);
            }

            /** @var list<string> $newViewsDir */
            $this->viewsDirs = $newViewsDir;
        }

        return $this;
    }

    /**
     * Starts rendering process enabling the output buffering
     *
     * @return $this
     */
    public function start(): static
    {
        ob_start();

        $this->content = '';

        return $this;
    }

    /**
     * Renders the view and returns it as a string
     *
     * @throws EventsException
     * @throws Exception
     *
     * @phpstan-param array<string, mixed> $params
     */
    public function toString(
        string $controllerName,
        string $actionName,
        array $params = []
    ): string {
        $this->start();

        $result = $this->processRender(
            $controllerName,
            $actionName,
            $params,
            false
        );

        $this->finish();

        if (!$result) {
            return "";
        }

        return $this->getContent();
    }

    /**
     * Checks whether view exists on registered extensions and render it
     *
     * @return void
     * @throws Exception
     * @throws EventsException
     *
     * @phpstan-param array<string, EngineInterface> $engines
     */
    protected function engineRender(
        array $engines,
        string $viewPath,
        bool $silence,
        bool $mustClean = true
    ) {
        $basePath        = $this->basePath;
        $viewParams      = $this->viewParams;
        $viewEnginePaths = [];

        foreach ($this->getViewsDirs() as $viewsDir) {
            if (!$this->isAbsolutePath($viewPath)) {
                $viewsDirPath = $basePath . $viewsDir . $viewPath;
            } else {
                $viewsDirPath = $viewPath;
            }

            /**
             * Views are rendered in each engine
             */
            foreach ($engines as $extension => $engine) {
                $viewEnginePath = $viewsDirPath . $extension;

                if ($this->phpFileExists($viewEnginePath)) {
                    /**
                     * Call beforeRenderView if there is an events manager
                     * available
                     */
                    if (null !== $this->eventsManager) {
                        $this->activeRenderPaths = [$viewEnginePath];

                        if (false === $this->fireManagerEvent("view:beforeRenderView", $viewEnginePath)) {
                            continue;
                        }
                    }

                    $engine->render($viewEnginePath, $viewParams, $mustClean);
                    $this->fireManagerEvent("view:afterRenderView", $viewEnginePath);

                    return;
                }

                $viewEnginePaths[] = $viewEnginePath;
            }
        }

        /**
         * Notify about not found views
         */
        if (null !== $this->eventsManager) {
            $this->activeRenderPaths = $viewEnginePaths;

            $this->fireManagerEvent("view:notFoundView", $viewPath);
        }

        if (!$silence) {
            throw new ViewNotFound($viewPath);
        }
    }

    /**
     * Gets views directories
     *
     * @phpstan-return list<string>
     */
    protected function getViewsDirs(): array
    {
        if (is_string($this->viewsDirs)) {
            return [$this->viewsDirs];
        }

        return $this->viewsDirs;
    }

    /**
     * Checks if a path is absolute or not
     *
     * @return bool
     */
    final protected function isAbsolutePath(string $path)
    {
        if (PHP_OS === "WINNT") {
            return strlen($path) >= 3
                && (substr($path, 1, 2) === ":\\" || substr($path, 1, 2) === ":/");
        }

        return str_starts_with($path, "/");
    }

    /**
     * Loads registered template engines, if none is registered it will use
     * Phalcon\Mvc\View\Engine\Php
     *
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
            $engines           = [];
            $registeredEngines = $this->registeredEngines;

            if (empty($registeredEngines)) {
                /**
                 * We use Phalcon\Mvc\View\Engine\Php as default
                 */
                $engines[".phtml"] = new PhpEngine($this, $this->container);
            } else {
                if (!is_object($this->container)) {
                    throw new ViewServicesUnavailable();
                }

                foreach ($registeredEngines as $extension => $engineService) {
                    if (is_object($engineService)) {
                        /**
                         * Engine can be a closure
                         */
                        if ($engineService instanceof Closure) {
                            $engineService = Closure::bind(
                                $engineService,
                                $this->container
                            );

                            $engines[$extension] = call_user_func(
                                $engineService,
                                $this
                            );
                        } else {
                            $engines[$extension] = $engineService;
                        }
                    } else {
                        /**
                         * Engine can be a string representing a service in the DI
                         */
                        if (!is_string($engineService)) {
                            /** @var InvalidEngineRegistration $exception */
                            $exception = self::weakNew(InvalidEngineRegistration::class, [$extension]);
                            throw $exception;
                        }

                        $engines[$extension] = $this->container->get(
                            $engineService,
                            [$this]
                        );
                    }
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
