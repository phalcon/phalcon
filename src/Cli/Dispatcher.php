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

namespace Phalcon\Cli;

use Exception;
use Phalcon\Cli\Dispatcher\Exception as DispatcherException;
use Phalcon\Contracts\Cli\CliTypes;
use Phalcon\Di\DiInterface;
use Phalcon\Dispatcher\AbstractDispatcher as CliDispatcher;
use Phalcon\Filter\FilterInterface;
use Phalcon\Support\Traits\WeakTypesTrait;
use ReflectionMethod;

use function array_keys;
use function array_merge;
use function array_values;
use function count;
use function is_object;
use function is_string;
use function method_exists;

/**
 * Dispatching is the process of taking the command-line arguments, extracting
 * the module name, task name, action name, and optional parameters contained in
 * it, and then instantiating a task and calling an action on it.
 *
 * ```php
 * use Phalcon\Di\Di;
 * use Phalcon\Cli\Dispatcher;
 *
 * $di = new Di();
 *
 * $dispatcher = new Dispatcher();
 *
 * $dispatcher->setDi($di);
 *
 * $dispatcher->setTaskName("posts");
 * $dispatcher->setActionName("index");
 * $dispatcher->setParams([]);
 *
 * $handle = $dispatcher->dispatch();
 * ```
 *
 * @phpstan-import-type cli_options from CliTypes
 */
class Dispatcher extends CliDispatcher implements DispatcherInterface
{
    use WeakTypesTrait;

    protected string $defaultAction  = "main";

    protected string $defaultHandler = "main";

    protected string $handlerSuffix  = "Task";

    /**
     * @phpstan-var cli_options
     */
    protected array $options = [];

    /**
     * Calls the action method.
     *
     * The CLI options collected by the dispatcher are appended to the
     * positional `parameters` before the call, so a task action receives any
     * options as trailing arguments after its declared parameters.
     *
     * An option with an integer key goes after the parameters, by position.
     * An option with a name goes to the parameter with the same name. The
     * dispatcher removes each option that the action cannot accept by name.
     */
    public function callActionMethod(
        mixed $handler,
        string $actionMethod,
        array $params = []
    ): mixed {
        $isVariadic = false;

        // This is to make sure that the parameters are zero-indexed and
        // their order isn't overridden by any options when we merge the array.
        $localOptions = [];
        $localParams  = array_values($params);

        // Since PHP 8, call_user_func_array() sends a string key as a named
        // argument, and all positional arguments must come before the named
        // arguments. Thus, put the options with an integer key after the
        // parameters, and keep the options with a name for the end.
        foreach ($this->options as $name => $option) {
            if (is_string($name)) {
                $localOptions[$name] = $option;
            } else {
                $localParams[] = $option;
            }
        }

        // PHP stops with an error for a name that the action does not declare,
        // or for a name that a positional argument fills. Remove these
        // options. A variadic action accepts the unknown names, and an action
        // that __call() handles accepts all names.
        if (
            !empty($localOptions) &&
            (is_object($handler) || is_string($handler)) &&
            method_exists($handler, $actionMethod)
        ) {
            $accepted   = [];
            $reflection = new ReflectionMethod($handler, $actionMethod);

            foreach ($reflection->getParameters() as $parameter) {
                if ($parameter->isVariadic()) {
                    $isVariadic = true;

                    continue;
                }

                $accepted[$parameter->getName()] = $parameter->getPosition() >= count($localParams);
            }

            foreach (array_keys($localOptions) as $name) {
                if (!($accepted[$name] ?? $isVariadic)) {
                    unset($localOptions[$name]);
                }
            }
        }

        $localParams = array_merge($localParams, $localOptions);

        $callable = [$handler, $actionMethod];

        return self::weakCallArray($callable, $localParams);
    }

    /**
     * Returns the active task in the dispatcher
     */
    public function getActiveTask(): TaskInterface
    {
        /** @var TaskInterface $activeHandler */
        $activeHandler = $this->activeHandler;

        return $activeHandler;
    }

    /**
     * Returns the latest dispatched controller
     */
    public function getLastTask(): TaskInterface
    {
        /** @var TaskInterface $lastHandler */
        $lastHandler = $this->lastHandler;

        return $lastHandler;
    }

    /**
     * Gets an option by its name or numeric index
     *
     * @phpstan-param array-key $option
     * @phpstan-param mixed     $filters
     * @phpstan-param mixed     $defaultValue
     */
    public function getOption(
        mixed $option,
        mixed $filters = null,
        mixed $defaultValue = null
    ): mixed {
        if (!isset($this->options[$option])) {
            return $defaultValue;
        }

        $optionValue = $this->options[$option];
        if (null === $filters) {
            return $optionValue;
        }

        if (null === $this->container) {
            $this->throwDispatchException(
                "A dependency injection container is required to access the 'filter' service",
                DispatcherException::EXCEPTION_NO_DI
            );
        }

        /** @var DiInterface $container */
        $container = $this->container;
        /** @var FilterInterface $filter */
        $filter = $container->getShared("filter");
        /** @var array<array-key, array<array-key, mixed>|string>|string $filters */

        return $filter->sanitize($optionValue, $filters);
    }

    /**
     * Get dispatched options
     *
     * @phpstan-return cli_options
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Gets last dispatched task name
     */
    public function getTaskName(): string
    {
        return $this->handlerName;
    }

    /**
     * Gets the default task suffix
     */
    public function getTaskSuffix(): string
    {
        return $this->handlerSuffix;
    }

    /**
     * Check if an option exists
     *
     * @phpstan-param array-key $option
     */
    public function hasOption(mixed $option): bool
    {
        return isset($this->options[$option]);
    }

    /**
     * Sets the default task name
     */
    public function setDefaultTask(string $taskName): void
    {
        $this->defaultHandler = $taskName;
    }

    /**
     * Set the options to be dispatched
     *
     * @phpstan-param cli_options $options
     */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    /**
     * Sets the task name to be dispatched
     */
    public function setTaskName(string $taskName): void
    {
        $this->handlerName = $taskName;
    }

    /**
     * Sets the default task suffix
     */
    public function setTaskSuffix(string $taskSuffix): void
    {
        $this->handlerSuffix = $taskSuffix;
    }

    /**
     * Handles a user exception
     */
    protected function handleException(Exception $exception)
    {
        if (false === $this->fireManagerEvent("dispatch:beforeException", $exception)) {
            return false;
        }
    }

    /**
     * Throws an internal exception
     */
    protected function throwDispatchException(string $message, int $exceptionCode = 0)
    {
        $exception = new DispatcherException($message, $exceptionCode);

        if (false === $this->handleException($exception)) {
            return false;
        }

        throw $exception;
    }
}
