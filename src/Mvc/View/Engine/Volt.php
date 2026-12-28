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

namespace Phalcon\Mvc\View\Engine;

use Countable;
use Error;
use Iterator;
use IteratorAggregate;
use Phalcon\Events\EventsAwareInterface;
use Phalcon\Events\Exception as EventsException;
use Phalcon\Html\Link\Link;
use Phalcon\Html\Link\Serializer\Header;
use Phalcon\Http\ResponseInterface;
use Phalcon\Mvc\View\Engine\Volt\Compiler;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidHaystack;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\MacroNotFound;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\MbstringRequired;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\InfoTrait;
use Traversable;

use function array_key_exists;
use function array_slice;
use function asort;
use function call_user_func;
use function extract;
use function get_defined_vars;
use function in_array;
use function is_array;
use function is_object;
use function ob_clean;
use function ob_get_contents;

/**
 * Designer friendly and fast template engine for PHP written in Zephir/C
 */
class Volt extends AbstractEngine implements EventsAwareInterface
{
    use InfoTrait;
    use WeakTypesTrait;

    protected Compiler | null $compiler = null;

    /**
     * @phpstan-var array<string, callable>
     */
    protected array $macros = [];

    /**
     * @phpstan-var array<string, mixed>
     */
    protected array $options = [];

    /**
     * Checks if a macro is defined and calls it
     *
     * @phpstan-param array<array-key, mixed> $arguments
     *
     * @return mixed
     * @throws MacroNotFound
     */
    public function callMacro(string $name, array $arguments = [])
    {
        if (!array_key_exists($name, $this->macros)) {
            throw new MacroNotFound($name);
        }

        return call_user_func($this->macros[$name], $arguments);
    }

    /**
     * Performs a string conversion
     *
     * @throws MbstringRequired
     */
    public function convertEncoding(string $text, string $from, string $to): string
    {
        if (!function_exists("mb_convert_encoding")) {
            throw new MbstringRequired();
        }

        // PHP 8 throws on an unknown encoding. cphalcon returns the false of a
        // failed detection with no change.
        return self::weakReturnString(mb_convert_encoding($text, $to, $from));
    }

    /**
     * Returns the Volt's compiler
     */
    public function getCompiler(): Compiler
    {
        if (!is_object($this->compiler)) {
            $compiler = new Compiler($this->view);

            /**
             * Pass the IoC to the compiler only of it's an object
             */
            if (null !== $this->container) {
                $compiler->setDi($this->container);
            }

            /**
             * Pass the options to the compiler only if they're an array
             */
            $compiler->setOptions($this->options);

            $this->compiler = $compiler;
        }

        return $this->compiler;
    }

    /**
     * Return Volt's options
     *
     * @phpstan-return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Checks if the needle is included in the haystack
     */
    public function isIncluded(mixed $needle, mixed $haystack): bool
    {
        if (null === $needle) {
            $needle = "";
        }

        if (is_array($haystack)) {
            return in_array($needle, $haystack);
        }

        if (is_string($haystack)) {
            // A string haystack needs a string needle.
            /** @var string $needle */
            if ($this->phpFunctionExists("mb_strpos")) {
                return self::weakCallArray('mb_strpos', [$haystack, $needle]) !== false;
            }

            return self::weakCallArray('strpos', [$haystack, $needle]) !== false;
        }

        throw new InvalidHaystack();
    }

    /**
     * Length filter. If an array/object is passed a count is performed otherwise a strlen/mb_strlen
     *
     * @phpstan-param array<array-key, mixed>|Countable|string|null $item
     */
    public function length(mixed $item): int
    {
        if (null === $item) {
            $item = "";
        }

        if (is_object($item) || is_array($item)) {
            return count($item);
        }

        /** @var int */
        return self::weakCallArray('mb_strlen', [$item]);
    }

    /**
     * Parses the preload element passed and sets the necessary link headers

     *
     * @phpstan-param array{
     *     0?: string,
     *     1?: array<string, array<string>|bool|float|int|string|null>
     * }|string $parameters
     *
     * @todo find a better way to handle this
     */
    public function preload(mixed $parameters): string
    {
        $params = [];

        if (!is_array($parameters)) {
            $params = [$parameters];
        } else {
            $params = $parameters;
        }

        /**
         * Grab the element
         */
        $href = $params[0] ?? '';

        /**
         * Check if we have the response object in the container
         */
        /**
         * Check if we have the response object in the container. Without a
         * container the href is given back as it is.
         */
        $container = $this->container;

        if (null !== $container && $container->has("response")) {
            if (isset($params[1])) {
                $attributes = $params[1];
            } else {
                $attributes = ["as" => "style"];
            }

            /**
             * href comes wrapped with ''. Remove them
             */
            /** @var ResponseInterface $response */
            $response = $container->get("response");
            /** @var string $linkHref */
            $linkHref = self::weakCallArray('str_replace', ["'", "", $href]);
            $link     = new Link("preload", $linkHref, $attributes);
            $header   = "Link: " . (new Header())->serialize([$link]);

            $response->setRawHeader($header);
        }

        return self::weakReturnString($href);
    }

    /**
     * Renders a view using the template engine
     *
     * @param bool $mustClean
     *
     * TODO: Make params array
     *
     * @return void|null
     * @throws Volt\Exception
     * @throws EventsException
     */
    public function render(string $path, mixed $params, bool $mustClean = false)
    {
        if ($mustClean) {
            ob_clean();
        }

        /**
         * The compilation process is done by Phalcon\Mvc\View\Engine\Volt\Compiler
         */
        $compiler = $this->getCompiler();

        if (false === $this->fireManagerEvent("view:beforeCompile")) {
            return null;
        }

        $compiler->compile($path);

        if (false === $this->fireManagerEvent("view:afterCompile")) {
            return null;
        }

        $compiledTemplatePath = $compiler->getCompiledTemplatePath();

        /**
         * Include the compiled template inside a closure whose only locals
         * carry reserved names, so a parameter cannot replace the file path.
         * The closure is bound to $this, so templates keep using it. The
         * shared scope goes in first and the variables of the template go
         * back to it, so the next templates can use them.
         */
        $include = function (string $__path, mixed $__params): void {
            /**
             * As in cphalcon: a parameter named "this" cannot become a
             * variable of the template
             */
            if (is_array($__params) && array_key_exists("this", $__params)) {
                throw new Error('Cannot re-assign $this');
            }

            extract(
                is_array($__params) ? $__params + $this->getScope() : $this->getScope(),
                EXTR_SKIP
            );

            require $__path;

            unset($__path, $__params);

            $this->setScope(get_defined_vars() + $this->getScope());
        };

        $include->call($this, $compiledTemplatePath, $params);

        if ($mustClean) {
            // The view starts the buffer before it calls the engine.
            self::weakCallMethod($this->view, 'setContent', [ob_get_contents()]);
        }
    }

    /**
     * Set Volt's options
     *
     * @phpstan-param array<string, mixed> $options
     *
     * @return void
     */
    public function setOptions(array $options)
    {
        $this->options = $options;
    }

    /**
     * Extracts a slice from a string/array/traversable object value
     *
     * @phpstan-param array<array-key, mixed>|string|(Countable&Traversable<array-key, mixed>) $value
     * @phpstan-param int|null $end
     *
     * @return array|string
     * @phpstan-return array<array-key, mixed>|string
     */
    public function slice(mixed $value, int $start = 0, mixed $end = null)
    {
        /**
         * Objects must implement a Traversable interface
         */
        if (is_object($value)) {
            if (null === $end) {
                $end = count($value) - 1;
            }

            $position = 0;
            $slice    = [];

            while ($value instanceof IteratorAggregate) {
                $value = $value->getIterator();
            }

            /** @var Iterator<array-key, mixed> $value */
            $value->rewind();

            while ($value->valid()) {
                if ($position >= $start && $position <= $end) {
                    $slice[] = $value->current();
                }

                $value->next();

                $position++;
            }

            return $slice;
        }

        /**
         * Calculate the slice length
         */
        $length = null;
        if (null !== $end) {
            $length = ($end - $start) + 1;
        }

        /**
         * Use array_slice on arrays
         */
        if (is_array($value)) {
            return array_slice($value, $start, $length);
        }

        /**
         * Use mb_substr if available
         */
        /** @var string */
        return self::weakCallArray('mb_substr', [$value, $start, $length]);
    }

    /**
     * Sorts an array
     *
     * @phpstan-param array<array-key, mixed> $value
     *
     * @phpstan-return array<array-key, mixed>
     */
    public function sort(array $value): array
    {
        asort($value);

        return $value;
    }
}
