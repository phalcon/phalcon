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

namespace Phalcon\Mvc\View\Engine\Volt;

use Closure;
use Phalcon\Contracts\Html\TagLocator;
use Phalcon\Contracts\Mvc\MvcTypes;
use Phalcon\Di\DiInterface;
use Phalcon\Di\InjectionAwareInterface;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\CallNotSupported;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\CannotOpenCompiledFile;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\CorruptedStatement;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\CorruptedStatementWithData;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidCompilationPrefix;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidExtension;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidOptionType;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidPathClosureReturn;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidPathType;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidStatement;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidUserFilterDefinition;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\InvalidUserFunctionDefinition;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\MacroAlreadyDefined;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\TemplateFileNotFound;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\TemplateFileNotOpenable;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\TemplatePathCollision;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\UnknownVoltExpression;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\UnknownVoltFilter;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\UnknownVoltFilterType;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\UnknownVoltStatement;
use Phalcon\Mvc\View\Engine\Volt\Exceptions\VoltDirectoryNotWritable;
use Phalcon\Mvc\View\Exception as ViewException;
use Phalcon\Mvc\ViewBaseInterface;
use Phalcon\Support\Traits\FilePathTrait;
use Phalcon\Support\Traits\WeakTypesTrait;
use Phalcon\Traits\Php\FileTrait;
use Phalcon\Traits\Support\Helper\Str\CamelizeTrait;
use Phalcon\Volt\Compiler\Opcode;
use Phalcon\Volt\Exception as VoltException;
use Phalcon\Volt\Parser\Parser;

use function addslashes;
use function array_key_exists;
use function array_unshift;
use function call_user_func;
use function call_user_func_array;
use function filemtime;
use function implode;
use function is_array;
use function is_bool;
use function is_object;
use function is_scalar;
use function is_string;
use function lcfirst;
use function method_exists;
use function ord;
use function preg_replace;
use function preg_replace_callback;
use function realpath;
use function rename;
use function serialize;
use function sprintf;
use function strlen;
use function trigger_error;
use function uniqid;
use function unserialize;

/**
 * This class reads and compiles Volt templates into PHP plain code
 *
 *```php
 * $compiler = new \Phalcon\Mvc\View\Engine\Volt\Compiler();
 *
 * $compiler->compile("views/partials/header.volt");
 *
 * require $compiler->getCompiledTemplatePath();
 *```
 *
 * @phpstan-import-type mvc_volt_node from MvcTypes
 */
class Compiler implements InjectionAwareInterface
{
    use CamelizeTrait;
    use FilePathTrait;
    use FileTrait;
    use WeakTypesTrait;

    protected bool $autoescape = false;

    protected int $blockLevel = 0;

    /**
     * @phpstan-var array<array-key, mixed>|null
     *
     * TODO: Make array only?
     */
    protected array | null $blocks = null;

    protected string | null $compiledTemplatePath = null;

    protected DiInterface | null $container = null;

    protected string | null $currentBlock = null;

    protected string | null $currentPath = null;

    protected int $exprLevel = 0;

    protected bool $extended = false;

    /**
     * @var array|bool
     * @phpstan-var array<array-key, mixed>|bool|string
     *
     * TODO: Make it always array
     */
    protected array | bool | string $extendedBlocks = false;

    /**
     * @phpstan-var list<object>
     */
    protected array $extensions = [];

    /**
     * @phpstan-var array<string, mixed>
     */
    protected array $filters    = [];

    protected int $foreachLevel = 0;

    /**
     * @phpstan-var array<int, string>
     */
    protected array $forElsePointers = [];

    /**
     * @phpstan-var array<string, mixed>
     */
    protected array $functions = [];

    protected int $level = 0;

    /**
     * @phpstan-var array<int, int>
     */
    protected array $loopPointers = [];

    /**
     * @phpstan-var array<string, string>
     */
    protected array $macros = [];

    /**
     * @phpstan-var array<string, mixed>
     */
    protected array $options = [];

    protected Parser $parser;

    /**
     * A subclass may store a closure that builds the prefix, as the Zephir
     * source allows.
     *
     * @var string
     *
     * @phpstan-var Closure|string|null
     */
    protected mixed $prefix = "";

    /**
     * The virtual path of each template path (see compile())
     *
     * @phpstan-var array<string, string>
     */
    protected array $virtualPaths = [];

    /**
     * Phalcon\Mvc\View\Engine\Volt\Compiler
     */
    public function __construct(
        protected ViewBaseInterface | null $view = null
    ) {
        $this->parser = new Parser();
    }

    /**
     * Registers a Volt's extension
     *
     * @return $this
     * @throws Exception
     */
    public function addExtension(mixed $extension): static
    {
        if (!is_object($extension)) {
            throw new InvalidExtension();
        }

        /**
         * Initialize the extension
         */
        if (method_exists($extension, "initialize")) {
            $extension->initialize($this);
        }

        $this->extensions[] = $extension;

        return $this;
    }

    /**
     * Register a new filter in the compiler
     *
     * @return $this
     */
    public function addFilter(string $name, mixed $definition): static
    {
        $this->filters[$name] = $definition;

        return $this;
    }

    /**
     * Register a new function in the compiler
     *
     * @return $this
     */
    public function addFunction(string $name, mixed $definition): static
    {
        $this->functions[$name] = $definition;

        return $this;
    }

    /**
     * Resolves attribute reading
     *
     * @phpstan-param mvc_volt_node $expr
     *
     * @throws Exception
     */
    public function attributeReader(array $expr): string
    {
        $exprCode = "";

        /** @var array<array-key, mixed> $left */
        $left = $expr["left"];

        if ($left["type"] == Opcode::IDENTIFIER->value) {
            /** @var string $variable */
            $variable = $left["value"];

            /**
             * Check if the variable is the loop context
             */
            if ($variable === "loop") {
                $level                      = $this->foreachLevel;
                $exprCode                   .= "$" . $this->getUniquePrefix() . $level . "loop";
                $this->loopPointers[$level] = $level;
            } else {
                /**
                 * Services registered in the dependency injector container are
                 * available always
                 */
                if (null !== $this->container && $this->container->has($variable)) {
                    $exprCode .= '$this->' . $variable;
                } else {
                    $exprCode .= '$' . $variable;
                }
            }
        } else {
            $leftCode = $this->expression($left);
            $exprCode .= $leftCode;
        }

        $exprCode .= "->";
        /** @var array<array-key, mixed> $right */
        $right    = $expr["right"];

        if ($right["type"] == Opcode::IDENTIFIER->value) {
            // An identifier node holds scalar entries only.
            /** @var array<string, int|string> $right */
            $exprCode .= $right["value"];
        } else {
            $exprCode .= $this->expression($right);
        }

        return $exprCode;
    }

    /**
     * Compiles a template into a file applying the compiler options
     * This method does not return the compiled path if the template was not compiled
     *
     *```php
     * $compiler->compile("views/layouts/main.volt");
     *
     * require $compiler->getCompiledTemplatePath();
     *```
     *
     * @return array|mixed|string|null
     * @throws Exception
     */
    public function compile(string $templatePath, bool $extendsMode = false)
    {
        $compilation = null;

        $options = $this->options;

        /**
         * This makes that templates will be compiled always
         */
        $compileAlways = $this->getCompileOption($options, "always", false, "compileAlways");
        if (!is_bool($compileAlways)) {
            throw new InvalidOptionType("always", "bool value");
        }

        /**
         * Prefix is prepended to the template name
         */
        $prefix = $this->getCompileOption($options, "prefix", '');
        if (!is_string($prefix)) {
            throw new InvalidOptionType("prefix", "string");
        }

        /**
         * Compiled path is a directory where the compiled templates will be
         * located
         */
        $compiledPath = $this->getCompileOption($options, "path", '', "compiledPath");

        /**
         * There is no compiled separator by default
         */
        $compiledSeparator = $this->getCompileOption($options, "separator", '%%', "compiledSeparator");
        if (!is_string($compiledSeparator)) {
            throw new InvalidOptionType("separator", "string");
        }

        /**
         * By default the compile extension is .php
         */
        $compiledExtension = $this->getCompileOption($options, "extension", '.php', "compiledExtension");
        if (!is_string($compiledExtension)) {
            throw new InvalidOptionType("extension", "string");
        }

        /**
         * Stat option assumes the compilation of the file
         */
        $stat = $this->getCompileOption($options, "stat", true);

        /**
         * Check if there is a compiled path
         */
        if (is_string($compiledPath)) {
            /**
             * Calculate the template realpath's
             */
            if (!empty($compiledPath)) {
                /**
                 * Create the virtual path replacing the directory separator by
                 * the compiled separator. Keep it for the next calls when the
                 * template file exists.
                 */
                if (isset($this->virtualPaths[$templatePath])) {
                    $templateSepPath = $this->virtualPaths[$templatePath];
                } else {
                    $realTemplatePath = realpath($templatePath);
                    $templateSepPath  = $this->prepareVirtualPath(
                        $realTemplatePath,
                        $compiledSeparator
                    );

                    if (is_string($realTemplatePath)) {
                        $this->virtualPaths[$templatePath] = $templateSepPath;
                    }
                }
            } else {
                $templateSepPath = $templatePath;
            }

            /**
             * In extends mode we add an additional 'e' suffix to the file
             */
            if ($extendsMode) {
                $compiledTemplatePath = $compiledPath
                    . $prefix
                    . $templateSepPath
                    . $compiledSeparator
                    . "e"
                    . $compiledSeparator
                    . $compiledExtension;
            } else {
                $compiledTemplatePath = $compiledPath
                    . $prefix
                    . $templateSepPath
                    . $compiledExtension;
            }
        } elseif ($compiledPath instanceof Closure) {
            /**
             * A closure can dynamically compile the path
             */
            $compiledTemplatePath = call_user_func_array(
                $compiledPath,
                [$templatePath, $options, $extendsMode]
            );

            /**
             * The closure must return a valid path
             */
            if (!is_string($compiledTemplatePath)) {
                throw new InvalidPathClosureReturn();
            }
        } else {
            throw new InvalidPathType();
        }

        /**
         * Compile always must be used only in the development stage
         */
        if (!$this->phpFileExists($compiledTemplatePath) || $compileAlways) {
            /**
             * The file needs to be compiled because it either does not exist or
             * needs to compiled every time
             */
            $compilation = $this->compileFile(
                $templatePath,
                $compiledTemplatePath,
                $extendsMode
            );
        } else {
            /**
             * Compare modification timestamps to check if the file
             * needs to be recompiled
             */
            if ($stat === true && filemtime($templatePath) >= filemtime($compiledTemplatePath)) {
                $compilation = $this->compileFile(
                    $templatePath,
                    $compiledTemplatePath,
                    $extendsMode
                );
            } else {
                if ($extendsMode) {
                    /**
                     * In extends mode we read the file that must
                     * contains a serialized array of blocks
                     */
                    $blocksCode = $this->phpFileGetContents($compiledTemplatePath);

                    if ($blocksCode === false) {
                        throw new CannotOpenCompiledFile($compiledTemplatePath);
                    }

                    /**
                     * Unserialize the array blocks code
                     */
                    if ($blocksCode) {
                        $compilation = unserialize($blocksCode, ['allowed_classes' => false]);

                        /**
                         * The cache holds nested arrays only. Anything
                         * else is a damaged or planted file: recompile.
                         */
                        if (!is_array($compilation)) {
                            $compilation = $this->compileFile(
                                $templatePath,
                                $compiledTemplatePath,
                                $extendsMode
                            );
                        }
                    } else {
                        $compilation = [];
                    }
                }
            }
        }

        $this->compiledTemplatePath = $compiledTemplatePath;

        return $compilation;
    }

    /**
     * Compiles a "autoescape" statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileAutoEscape(array $statement, bool $extendsMode): string
    {
        /**
         * A valid option is required
         */
        if (!isset($statement["enable"])) {
            throw new CorruptedStatement();
        }

        /**
         * "autoescape" mode
         */
        $autoescape       = (bool)$statement["enable"];
        $oldAutoescape    = $this->autoescape;
        $this->autoescape = $autoescape;

        /** @var array<array-key, mixed> $blockStatements */
        $blockStatements = $statement["block_statements"];

        $compilation = $this->statementList(
            $blockStatements,
            $extendsMode
        );

        $this->autoescape = $oldAutoescape;

        return $compilation;
    }

    /**
     * Compiles calls to macros
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileCall(array $statement, bool $extendsMode): string
    {
        /** @var array{file: string, line: int} $statement */
        throw new CallNotSupported(
            (string) $statement['file'],
            (int) $statement['line']
        );
    }

    /**
     * Compiles a "case"/"default" clause returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileCase(array $statement, bool $caseClause = true): string
    {
        if ($caseClause === false) {
            /**
             * "default" statement
             */
            return '<?php default: ?>';
        }

        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * "case" statement
         */
        return '<?php case ' . $this->expression($expr) . ': ?>';
    }

    /**
     * Compiles a "do" statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileDo(array $statement): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * "Do" statement
         */
        return '<?php ' . $this->expression($expr) . '; ?>';
    }

    /**
     * Compiles a `{{` `}}` statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileEcho(array $statement): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * Evaluate common expressions
         */
        $exprCode = $this->expression($expr);

        if ($expr["type"] == Opcode::FCALL->value) {
            if ($this->isTagFactory($expr) === true) {
                $exprCode = $this->expression($expr, true);
            }

            /** @var array<array-key, mixed> $name */
            $name = $expr["name"];
            /**
             * super() is a function however the return of this function
             * must be output as it is
             */
            if (
                $name["type"] == Opcode::IDENTIFIER->value &&
                $name["value"] == "super"
            ) {
                return $exprCode;
            }

            /**
             * partial() writes its output. After the call, the template gets
             * the variables that the partial set, the same as the shared
             * symbol table in cphalcon.
             */
            if (
                $name["type"] == Opcode::IDENTIFIER->value &&
                $name["value"] == "partial"
            ) {
                return '<?php ' . $exprCode . '; extract($this->getScope()); ?>';
            }
        }

        /**
         * Echo statement
         */
        if ($this->autoescape) {
            /**
             * A built-in escape filter as the outermost node escapes the
             * output already. A user filter or an extension can use the same
             * name, thus the code must also start with the built-in code.
             */
            if ($expr["type"] == Opcode::PIPE->value) {
                /** @var array<array-key, mixed> $filter */
                $filter = $expr["right"];

                if ($filter["type"] == Opcode::FCALL->value) {
                    /** @var array<array-key, mixed> $functionName */
                    $functionName = $filter["name"];
                    /** @var string $filterName */
                    $filterName   = $functionName["value"];
                } else {
                    /** @var string $filterName */
                    $filterName = $filter["value"];
                }

                $escapers = [
                    "e"           => '$this->escaper->html(',
                    "escape"      => '$this->escaper->html(',
                    "escape_attr" => '$this->escaper->attributes(',
                    "escape_css"  => '$this->escaper->css(',
                    "escape_js"   => '$this->escaper->js(',
                    "url_encode"  => "urlencode(",
                ];

                if (
                    isset($escapers[$filterName]) &&
                    str_starts_with($exprCode, $escapers[$filterName])
                ) {
                    return '<?= ' . $exprCode . ' ?>';
                }
            }

            return '<?= $this->escaper->html(' . $exprCode . ') ?>';
        }

        return '<?= ' . $exprCode . ' ?>';
    }

    /**
     * Compiles a "elseif" statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileElseIf(array $statement): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * "elseif" statement
         */
        return '<?php } elseif (' . $this->expression($expr) . ') { ?>';
    }

    /**
     * Compiles a template into a file forcing the destination path
     *
     *```php
     * $compiler->compileFile(
     *     "views/layouts/main.volt",
     *     "views/layouts/main.volt.php"
     * );
     *```
     *
     * @return array|string
     * @phpstan-return array<array-key, mixed>|string
     * @throws Exception
     */
    public function compileFile(
        string $path,
        string $compiledPath,
        bool $extendsMode = false
    ) {
        if ($path == $compiledPath) {
            throw new TemplatePathCollision();
        }

        /**
         * Check if the template does exist
         */
        if (!$this->phpFileExists($path)) {
            throw new TemplateFileNotFound($path);
        }

        /**
         * Always use file_get_contents instead of read the file directly, this
         * respect the open_basedir directive
         */
        $viewCode = $this->phpFileGetContents($path);

        if ($viewCode === false) {
            throw new TemplateFileNotOpenable($path);
        }

        $this->currentPath = $path;

        $compilation = $this->compileSource($viewCode, $extendsMode);

        /**
         * We store the file serialized if it's an array of blocks
         */
        $finalCompilation = $compilation;
        if (is_array($compilation)) {
            $finalCompilation = serialize($compilation);
        }

        /**
         * Always use file_put_contents to write files instead of write the file
         * directly, this respect the open_basedir directive
         *
         * Write to a temporary file, then move it into place with one
         * rename(). Other processes then never read a partial file.
         */
        $tmpPath = $compiledPath . '.tmp.' . uniqid('', true);

        if ($this->phpFilePutContents($tmpPath, $finalCompilation) === false) {
            throw new VoltDirectoryNotWritable();
        }

        if (!rename($tmpPath, $compiledPath)) {
            $this->phpUnlink($tmpPath);

            throw new VoltDirectoryNotWritable();
        }

        return $compilation;
    }

    /**
     * Compiles a "foreach" intermediate code representation into plain PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileForeach(array $statement, bool $extendsMode = false): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatement();
        }

        $this->foreachLevel++;
        $forElse     = null;
        $compilation = "";
        $prefix      = $this->getUniquePrefix();
        $level       = $this->foreachLevel;

        /**
         * prefixLevel is used to prefix every temporal variable
         */
        $prefixLevel = $prefix . $level;

        /**
         * Evaluate common expressions
         */
        /** @var array<array-key, mixed> $expr */
        $expr     = $statement["expr"];
        $exprCode = $this->expression($expr);

        /**
         * Process the block statements
         */
        $blockStatements = $statement["block_statements"];
        $forElse         = false;

        if (is_array($blockStatements)) {
            /** @var array<array-key, mixed> $bstatement */
            foreach ($blockStatements as $bstatement) {
                /**
                 * Check if the statement is valid
                 */
                if (!isset($bstatement["type"])) {
                    break;
                }

                $type = $bstatement["type"];

                if ($type == Opcode::ELSEFOR->value) {
                    $compilation                   .= '<?php $' . $prefixLevel . 'iterated = false; ?>';
                    $forElse                       = $prefixLevel;
                    $this->forElsePointers[$level] = $forElse;

                    break;
                }
            }
        }

        /**
         * Process statements block
         */
        // The parser always sets the loop body to a statement list.
        /** @var array<array-key, mixed> $blockStatements */
        $code        = $this->statementList($blockStatements, $extendsMode);
        $loopContext = $this->loopPointers;

        /**
         * Generate the loop context for the "foreach"
         */
        $iterator = $exprCode;
        if (isset($loopContext[$level])) {
            $compilation .= '<?php $' . $prefixLevel . 'iterator = ' . $exprCode . '; ';
            $compilation .= '$' . $prefixLevel . 'incr = 0; ';
            $compilation .= '$' . $prefixLevel . 'loop = new stdClass(); ';
            $compilation .= '$' . $prefixLevel . 'loop->self = &$' . $prefixLevel . 'loop; ';
            $compilation .= '$' . $prefixLevel . 'loop->length = count($' . $prefixLevel . 'iterator); ';
            $compilation .= '$' . $prefixLevel . 'loop->index = 1; ';
            $compilation .= '$' . $prefixLevel . 'loop->index0 = 1; ';
            $compilation .= '$' . $prefixLevel . 'loop->revindex = $' . $prefixLevel . 'loop->length; ';
            $compilation .= '$' . $prefixLevel . 'loop->revindex0 = $' . $prefixLevel . 'loop->length - 1; ?>';

            $iterator = '$' . $prefixLevel . 'iterator';
        }

        /**
         * Foreach statement
         */
        /** @var string $variable */
        $variable = $statement["variable"];

        /**
         * Check if a "key" variable needs to be calculated
         */
        if (isset($statement["key"])) {
            /** @var string $key */
            $key = $statement["key"];

            $compilation .= '<?php foreach ('
                . $iterator
                . ' as $'
                . $key
                . ' => $'
                . $variable
                . ") { ";
        } else {
            $compilation .= '<?php foreach ('
                . $iterator
                . ' as $'
                . $variable
                . ') { ';
        }

        /**
         * Check for an "if" expr in the block
         */
        if (isset($statement["if_expr"])) {
            /** @var array<array-key, mixed> $ifExpr */
            $ifExpr = $statement["if_expr"];

            $compilation .= 'if ('
                . $this->expression($ifExpr)
                . ') { ?>';
        } else {
            $compilation .= '?>';
        }

        /**
         * Generate the loop context inside the cycle
         */
        if (isset($loopContext[$level])) {
            $compilation .= '<?php $'
                . $prefixLevel . 'loop->first = ($' . $prefixLevel . 'incr == 0); '
                . '$' . $prefixLevel . 'loop->index = $' . $prefixLevel . 'incr + 1; '
                . '$' . $prefixLevel . 'loop->index0 = $' . $prefixLevel . 'incr; '
                . '$' . $prefixLevel . 'loop->revindex = $' . $prefixLevel
                . 'loop->length - $' . $prefixLevel . 'incr; '
                . '$' . $prefixLevel . 'loop->revindex0 = $' . $prefixLevel
                . 'loop->length - ($' . $prefixLevel . 'incr + 1); '
                . '$' . $prefixLevel . 'loop->last = ($' . $prefixLevel
                . 'incr == ($' . $prefixLevel . 'loop->length - 1)); ?>';
        }

        /**
         * Update the forelse var if it's iterated at least one time
         */
        if (is_string($forElse)) {
            $compilation .= '<?php $' . $forElse . 'iterated = true; ?>';
        }

        /**
         * Append the internal block compilation
         */
        $compilation .= $code;

        if (isset($statement["if_expr"])) {
            $compilation .= '<?php } ?>';
        }

        if (is_string($forElse)) {
            $compilation .= '<?php } ?>';
        } else {
            if (isset($loopContext[$level])) {
                $compilation .= '<?php $' . $prefixLevel . 'incr++; } ?>';
            } else {
                $compilation .= '<?php } ?>';
            }
        }

        $this->foreachLevel--;

        return $compilation;
    }

    /**
     * Generates a 'forelse' PHP code
     */
    public function compileForElse(): string
    {
        $level = $this->foreachLevel;

        if (!isset($this->forElsePointers[$level])) {
            return "";
        }

        $prefix = $this->forElsePointers[$level];
        if (isset($this->loopPointers[$level])) {
            return '<?php $' . $prefix . 'incr++; } if (!$' . $prefix . 'iterated) { ?>';
        }

        return '<?php } if (!$' . $prefix . 'iterated) { ?>';
    }

    /**
     * Compiles a 'if' statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileIf(array $statement, bool $extendsMode = false): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];
        /** @var array<array-key, mixed> $trueStatements */
        $trueStatements = $statement["true_statements"];

        /**
         * Process statements in the "true" block
         */
        $compilation = '<?php if ('
            . $this->expression($expr)
            . ') { ?>'
            . $this->statementList($trueStatements, $extendsMode);

        /**
         * Check for a "else"/"elseif" block
         */
        if (isset($statement["false_statements"])) {
            /** @var array<array-key, mixed> $falseStatements */
            $falseStatements = $statement["false_statements"];

            /**
             * Process statements in the "false" block
             */
            $compilation .= '<?php } else { ?>'
                . $this->statementList($falseStatements, $extendsMode);
        }

        $compilation .= '<?php } ?>';

        return $compilation;
    }

    /**
     * Compiles a 'include' statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileInclude(array $statement): string
    {
        /**
         * Include statement
         * A valid expression is required
         */
        if (!isset($statement["path"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $pathExpr */
        $pathExpr = $statement["path"];

        /**
         * Check if the expression is a string
         * If the path is an string try to make an static compilation
         *
         * Static compilation cannot be performed if the user passed extra
         * parameters
         */
        if (
            $pathExpr["type"] == 260 &&
            !isset($statement["params"])
        ) {
            /**
             * Get the static path
             */
            /** @var string $path */
            $path      = $pathExpr["value"];
            $finalPath = $this->getFinalPath($path);

            /**
             * Clone the original compiler
             * Perform a sub-compilation of the included file
             * If the compilation does not return anything we include the compiled path
             */
            $subCompiler = clone $this;
            $compilation = $subCompiler->compile($finalPath);

            if ($compilation === null) {
                /**
                 * Use file-get-contents to respect the openbase_dir
                 * directive
                 */
                $compilation = $this->phpFileGetContents(
                    $subCompiler->getCompiledTemplatePath()
                );
            }

            // A non extends compilation always resolves to template code.
            /** @var string $compilation */
            return $compilation;
        }

        /**
         * Resolve the path's expression
         */
        $path = $this->expression($pathExpr);

        /**
         * Use partial
         */
        if (!isset($statement["params"])) {
            return '<?php $this->withScope(get_defined_vars())->partial(' . $path . '); '
                . 'extract($this->getScope()); ?>';
        }

        /** @var array<array-key, mixed> $params */
        $params = $statement["params"];

        return '<?php $this->withScope(get_defined_vars())->partial('
            . $path
            . ", "
            . $this->expression($params)
            . '); extract($this->getScope()); ?>';
    }

    /**
     * Compiles macros
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileMacro(array $statement, bool $extendsMode): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["name"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var string $name */
        $name = $statement["name"];

        /**
         * Check if the macro is already defined
         */
        if (isset($this->macros[$name])) {
            throw new MacroAlreadyDefined($name);
        }

        /**
         * Register the macro
         */
        $this->macros[$name] = $name;
        $macroName           = '$' . "this->macros['" . $name . "']";
        $code                = "<?php ";

        if (!isset($statement["parameters"])) {
            $code .= $macroName . " = function() { ?>";
        } else {
            /** @var array<array-key, mixed> $parameters */
            $parameters = $statement["parameters"];
            /**
             * Parameters are always received as an array
             */
            $code .= $macroName . ' = function($__p = null) { ';
            /** @var array<array-key, mixed> $parameter */
            foreach ($parameters as $position => $parameter) {
                /** @var string $variableName */
                $variableName = $parameter["variable"];

                $code .= 'if (isset($__p[' . $position . '])) { ';
                $code .= '$' . $variableName . ' = $__p[' . $position . '];';
                $code .= ' } else { ';
                $code .= 'if (array_key_exists("' . $variableName . '", $__p)) { ';
                $code .= '$' . $variableName . ' = $__p["' . $variableName . '"];';
                $code .= ' } else { ';

                if (isset($parameter["default"])) {
                    /** @var array<array-key, mixed> $default */
                    $default = $parameter["default"];

                    $code .= '$'
                        . $variableName
                        . ' = '
                        . $this->expression($default)
                        . ';';
                } else {
                    $code .= " throw new \\Phalcon\\Mvc\\View\\Exception(\"Macro '"
                        . $name
                        . "' was called without parameter: "
                        . $variableName . '"); ';
                }

                $code .= ' } } ';
            }

            $code .= ' ?>';
        }

        /**
         * Block statements are allowed
         */
        if (isset($statement["block_statements"])) {
            /** @var array<array-key, mixed> $blockStatements */
            $blockStatements = $statement["block_statements"];

            /**
             * Process statements block
             */
            $code .= $this->statementList($blockStatements, $extendsMode)
                . '<?php }; ';
        } else {
            $code .= '<?php }; ';
        }

        /**
         * Bind the closure to the $this object allowing to call services
         */
        $code .= $macroName . ' = \Closure::bind(' . $macroName . ', $this); ?>';

        return $code;
    }

    /**
     * Compiles a "return" statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileReturn(array $statement): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * "Return" statement
         */
        return '<?php return ' . $this->expression($expr) . '; ?>';
    }

    /**
     * Compiles a "set" statement returning PHP code. The method accepts an
     * array produced by the Volt parser and creates the `set` statement in PHP.
     * This method is not particularly useful in development, since it requires
     * advanced knowledge of the Volt parser.
     *
     * ```php
     * <?php
     *
     * use Phalcon\Mvc\View\Engine\Volt\Compiler;
     *
     * $compiler = new Compiler();
     *
     * // {% set a = ['first': 1] %}
     * $source = [
     *     "type" => 306,
     *     "assignments" => [
     *         [
     *             "variable" => [
     *                 "type" => 265,
     *                 "value" => "a",
     *                 "file" => "eval code",
     *                 "line" => 1
     *             ],
     *             "op" => 61,
     *             "expr" => [
     *                 "type" => 360,
     *                 "left" => [
     *                     [
     *                         "expr" => [
     *                             "type" => 258,
     *                             "value" => "1",
     *                             "file" => "eval code",
     *                             "line" => 1
     *                         ],
     *                         "name" => "first",
     *                         "file" => "eval code",
     *                         "line" => 1
     *                     ]
     *                 ],
     *                 "file" => "eval code",
     *                 "line" => 1
     *             ],
     *             "file" => "eval code",
     *             "line" => 1
     *         ]
     *     ]
     * ];
     *
     * echo $compiler->compileSet($source);
     * // <?php $a = ['first' => 1]; ?>";
     * ```
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileSet(array $statement): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["assignments"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $assignments */
        $assignments = $statement["assignments"];
        $compilation = '<?php';

        /**
         * A single set can have several assignments
         */
        /** @var array<array-key, mixed> $assignment */
        foreach ($assignments as $assignment) {
            /** @var array<array-key, mixed> $expr */
            $expr     = $assignment["expr"];
            $exprCode = $this->expression($expr);

            /**
             * Resolve the expression assigned
             */
            /** @var array<array-key, mixed> $variable */
            $variable = $assignment["variable"];
            $target   = $this->expression($variable);

            /**
             * Assignment operator
             * Generate the right operator
             */
            $operator = match ($assignment["op"]) {
                Opcode::ADD_ASSIGN->value => " += ",
                Opcode::SUB_ASSIGN->value => " -= ",
                Opcode::MUL_ASSIGN->value => " *= ",
                Opcode::DIV_ASSIGN->value => " /= ",
                default                   => " = ",
            };

            $compilation .= " " . $target . $operator . $exprCode . ";";
        }

        $compilation .= " ?>";

        return $compilation;
    }

    /**
     * Compiles a template into a string
     *
     *```php
     * echo $compiler->compileString('{{ "hello world" }}');
     *```
     *
     * @throws Exception
     */
    public function compileString(string $viewCode, bool $extendsMode = false): string
    {
        $this->currentPath = "eval code";

        /**
         * The source of an eval code template compiles to a string.
         */
        /** @var string $compilation */
        $compilation = $this->compileSource($viewCode, $extendsMode);

        return $compilation;
    }

    /**
     * Compiles a 'switch' statement returning PHP code
     *
     * @phpstan-param mvc_volt_node $statement
     *
     * @throws Exception
     */
    public function compileSwitch(array $statement, bool $extendsMode = false): string
    {
        /**
         * A valid expression is required
         */
        if (!isset($statement["expr"])) {
            throw new CorruptedStatementWithData($statement);
        }

        /** @var array<array-key, mixed> $expr */
        $expr = $statement["expr"];

        /**
         * Process statements in the "true" block
         */
        $compilation = '<?php switch (' . $this->expression($expr) . '): ?>';

        /**
         * Check for a "case"/"default" blocks
         */
        if (isset($statement["case_clauses"])) {
            /** @var array<array-key, mixed> $caseClauses */
            $caseClauses = $statement["case_clauses"];
            $lines       = $this->statementList($caseClauses, $extendsMode);

            /**
             * Any output (including whitespace) between a switch statement and
             * the first case will result in a syntax error. This is the
             * responsibility of the user. However, we can clear empty lines and
             * whitespace here to reduce the number of errors.
             *
             * https://php.net/control-structures.alternative-syntax
             */
            if (strlen($lines) !== 0) {
                /**
                 * (*ANYCRLF) - specifies a newline convention: (*CR), (*LF) or (*CRLF)
                 * \h+ - 1+ horizontal whitespace chars
                 * $ - end of line (now, before CR or LF)
                 * m - multiline mode on ($ matches at the end of a line).
                 * u - unicode
                 *
                 * g - global search, - is implicit with preg_replace(), you don't need to include it.
                 */
                $lines = preg_replace(
                    "/(*ANYCRLF)^\h+|\h+$|(\h){2,}/mu",
                    "",
                    $lines
                );
            }

            $compilation .= $lines;
        }

        $compilation .= "<?php endswitch ?>";

        return $compilation;
    }

    /**
     * Resolves an expression node in an AST volt tree
     *
     * @phpstan-param mvc_volt_node $expr
     *
     * @throws Exception
     */
    final public function expression(array $expr, bool $doubleQuotes = false): string
    {
        $exprCode  = null;
        $leftCode  = null;
        $rightCode = null;
        $this->exprLevel++;

        /**
         * Check if any of the registered extensions provide compilation for
         * this expression
         */
        while (true) {
            if (!empty($this->extensions)) {
                /**
                 * Notify the extensions about being resolving an expression
                 */
                $exprCode = $this->fireExtensionEvent(
                    "resolveExpression",
                    [$expr]
                );

                if (is_string($exprCode)) {
                    break;
                }
            }

            if (!isset($expr["type"])) {
                $items = [];

                // A named item always carries an expression and its origin.
                /** @var array{expr: array<array-key, mixed>, name?: string, file: string, line: int} $singleExpr */
                foreach ($expr as $singleExpr) {
                    $singleExprCode = $this->expression(
                        $singleExpr["expr"],
                        $doubleQuotes
                    );

                    if (isset($singleExpr["name"])) {
                        /**
                         * Escape the quotes that are not part of an escape
                         * sequence. This prevents the key from closing the
                         * string and adding code to the compiled template.
                         */
                        $items[] = "'"
                            . preg_replace_callback(
                                "/\\\\.|'/s",
                                function ($matches) {
                                    return "\\" === substr($matches[0], 0, 1)
                                        ? $matches[0]
                                        : "\\" . $matches[0];
                                },
                                $singleExpr["name"]
                            )
                            . "' => " . $singleExprCode;
                    } else {
                        $items[] = $singleExprCode;
                    }
                }

                $exprCode = implode(", ", $items);

                break;
            }

            /** @var int $type */
            $type = $expr["type"];

            /**
             * Attribute reading needs special handling
             */
            if ($type == Opcode::DOT->value) {
                $exprCode = $this->attributeReader($expr);

                break;
            }

            /**
             * Left part of expression is always resolved
             */
            if (isset($expr["left"])) {
                /** @var array<array-key, mixed> $left */
                $left     = $expr["left"];
                $leftCode = $this->expression($left, $doubleQuotes);
            }

            /**
             * Operator "is" also needs special handling
             */
            if ($type == Opcode::IS->value) {
                // An "is" node always carries a resolved left operand.
                /** @var array{right: array<array-key, mixed>} $expr */
                /** @var string $leftCode */
                $exprCode = $this->resolveTest(
                    $expr["right"],
                    $leftCode
                );

                break;
            }

            /**
             * We don't resolve the right expression for filters
             */
            if ($type == Opcode::PIPE->value) {
                // A filter node always carries a resolved left operand.
                /** @var array{right: array<array-key, mixed>} $expr */
                /** @var string $leftCode */
                $exprCode = $this->resolveFilter(
                    $expr["right"],
                    $leftCode
                );

                break;
            }

            /**
             * From here, right part of expression is always resolved
             */
            if (isset($expr["right"])) {
                /** @var array<array-key, mixed> $right */
                $right     = $expr["right"];
                $rightCode = $this->expression($right, $doubleQuotes);
            }

            $exprCode = null;

            switch ($type) {
                case Opcode::NOT->value:
                    $exprCode = "!" . $rightCode;
                    break;

                case Opcode::MUL->value:
                    $exprCode = $leftCode . " * " . $rightCode;
                    break;

                case Opcode::ADD->value:
                    $exprCode = $leftCode . " + " . $rightCode;
                    break;

                case Opcode::SUB->value:
                    $exprCode = $leftCode . " - " . $rightCode;
                    break;

                case Opcode::DIV->value:
                    $exprCode = $leftCode . " / " . $rightCode;
                    break;

                case Opcode::MOD->value:
                    $exprCode = $leftCode . " % " . $rightCode;
                    break;

                case Opcode::LESS->value:
                    $exprCode = $leftCode . " < " . $rightCode;
                    break;

                case Opcode::ASSIGN->value:
                case Opcode::GREATER->value:
                    $exprCode = $leftCode . " > " . $rightCode;
                    break;

                case Opcode::CONCAT->value:
                    $exprCode = $leftCode . " . " . $rightCode;
                    break;

                case Opcode::POW->value:
                    $exprCode = "pow(" . $leftCode . ", " . $rightCode . ")";
                    break;

                case Opcode::ARRAY->value:
                    $exprCode = (isset($expr["left"])) ? "[" . $leftCode . "]" : "[]";
                    break;

                case Opcode::INTEGER->value:
                case Opcode::DOUBLE->value:
                case Opcode::RESOLVED_EXPR->value:
                    /** @var array{value: string} $expr */
                    $exprCode = $expr["value"];
                    break;

                case Opcode::STRING->value:
                    /** @var array{value: string} $expr */
                    if ($doubleQuotes === false) {
                        /**
                         * Escape the quotes that are not part of an escape
                         * sequence. This prevents the value from closing the
                         * string and adding code to the compiled template.
                         */
                        $exprCode = "'"
                            . preg_replace_callback(
                                "/\\\\.|'/s",
                                function ($matches) {
                                    return "\\" === substr($matches[0], 0, 1)
                                        ? $matches[0]
                                        : "\\" . $matches[0];
                                },
                                $expr["value"]
                            )
                            . "'";
                    } else {
                        /**
                         * Read the value as escape sequences and single
                         * characters. Keep the escape sequences as they are,
                         * so that PHP can interpret them. Escape the quotes
                         * and the dollar signs that are not part of an escape
                         * sequence. This prevents the value from closing the
                         * string and adding code to the compiled template.
                         */
                        $exprCode = "\""
                            . preg_replace_callback(
                                "/\\\\.|[\"$]/s",
                                function ($matches) {
                                    return "\\" === substr($matches[0], 0, 1)
                                        ? $matches[0]
                                        : "\\" . $matches[0];
                                },
                                $expr["value"]
                            )
                            . "\"";
                    }
                    break;

                case Opcode::NULL->value:
                    $exprCode = "null";
                    break;

                case Opcode::FALSE->value:
                    $exprCode = "false";
                    break;

                case Opcode::TRUE->value:
                    $exprCode = "true";
                    break;

                case Opcode::IDENTIFIER->value:
                    /** @var array{value: string} $expr */
                    $exprCode = '$' . $expr["value"];
                    break;

                case Opcode::AND->value:
                    $exprCode = $leftCode . " && " . $rightCode;
                    break;

                case Opcode::OR->value:
                    $exprCode = $leftCode . " || " . $rightCode;
                    break;

                case Opcode::LESSEQUAL->value:
                    $exprCode = $leftCode . " <= " . $rightCode;
                    break;

                case Opcode::GREATEREQUAL->value:
                    $exprCode = $leftCode . " >= " . $rightCode;
                    break;

                case Opcode::EQUALS->value:
                    $exprCode = $leftCode . " == " . $rightCode;
                    break;

                case Opcode::NOTEQUALS->value:
                    $exprCode = $leftCode . " != " . $rightCode;
                    break;

                case Opcode::IDENTICAL->value:
                    $exprCode = $leftCode . " === " . $rightCode;
                    break;

                case Opcode::NOTIDENTICAL->value:
                    $exprCode = $leftCode . " !== " . $rightCode;
                    break;

                case Opcode::RANGE->value:
                    $exprCode = "range(" . $leftCode . ", " . $rightCode . ")";
                    break;

                case Opcode::FCALL->value:
                    $exprCode = $this->functionCall($expr, $doubleQuotes);
                    break;

                case Opcode::ENCLOSED->value:
                    $exprCode = "(" . $leftCode . ")";
                    break;

                case Opcode::ARRAYACCESS->value:
                    $exprCode = $leftCode . "[" . $rightCode . "]";
                    break;

                case Opcode::SLICE->value:
                    /** @var array{start?: array<array-key, mixed>, end?: array<array-key, mixed>} $expr */
                    /**
                     * Evaluate the start part of the slice
                     */
                    $startCode = isset($expr["start"]) ?
                        $this->expression($expr["start"], $doubleQuotes) :
                        'null';

                    /**
                     * Evaluate the end part of the slice
                     */
                    $endCode = isset($expr["end"]) ?
                        $this->expression($expr["end"], $doubleQuotes) :
                        'null';

                    $exprCode = '$this->slice('
                        . $leftCode . ", "
                        . $startCode . ", "
                        . $endCode . ")";
                    break;

                case Opcode::NOT_ISSET->value:
                    $exprCode = "!isset("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::ISSET->value:
                    $exprCode = "isset("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::NOT_ISEMPTY->value:
                    $exprCode = "!empty("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::ISEMPTY->value:
                    $exprCode = "empty("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::NOT_ISEVEN->value:
                    $exprCode = "!((("
                        . $leftCode
                        . ") % 2) == 0)";
                    break;

                case Opcode::ISEVEN->value:
                    $exprCode = "((("
                        . $leftCode
                        . ") % 2) == 0)";
                    break;

                case Opcode::NOT_ISODD->value:
                    $exprCode = "!((("
                        . $leftCode
                        . ") % 2) != 0)";
                    break;

                case Opcode::ISODD->value:
                    $exprCode = "((("
                        . $leftCode
                        . ") % 2) != 0)";
                    break;

                case Opcode::NOT_ISNUMERIC->value:
                    $exprCode = "!is_numeric("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::ISNUMERIC->value:
                    $exprCode = "is_numeric("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::NOT_ISSCALAR->value:
                    $exprCode = "!is_scalar("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::ISSCALAR->value:
                    $exprCode = "is_scalar("
                        . $leftCode
                        . ")";
                    break;

                case Opcode::NOT_ISITERABLE->value:
                    $exprCode = "!(is_array("
                        . $leftCode
                        . ") || ("
                        . $leftCode
                        . ") instanceof Traversable)";
                    break;

                case Opcode::ISITERABLE->value:
                    $exprCode = "(is_array("
                        . $leftCode
                        . ") || ("
                        . $leftCode
                        . ") instanceof Traversable)";
                    break;

                case Opcode::IN->value:
                    $exprCode = '$this->isIncluded('
                        . $leftCode
                        . ", "
                        . $rightCode
                        . ")";
                    break;

                case Opcode::NOT_IN->value:
                    $exprCode = '!$this->isIncluded('
                        . $leftCode
                        . ", "
                        . $rightCode
                        . ")";
                    break;

                case Opcode::TERNARY->value:
                    /** @var array{ternary: array<array-key, mixed>} $expr */
                    $exprCode = "("
                        . $this->expression($expr["ternary"], $doubleQuotes)
                        . " ? "
                        . $leftCode
                        . " : "
                        . $rightCode
                        . ")";
                    break;

                case Opcode::MINUS->value:
                    $exprCode = "-" . $rightCode;
                    break;

                case Opcode::PLUS->value:
                    $exprCode = "+" . $rightCode;
                    break;

                default:
                    // The parser records the origin of every node.
                    /** @var array{file: string, line: int} $expr */
                    throw new UnknownVoltExpression((int) $type, (string) $expr["file"], (int) $expr["line"]);
            }

            break;
        }

        $this->exprLevel--;

        return $exprCode;
    }

    /**
     * Fires an event to registered extensions
     *
     * @phpstan-param array<array-key, mixed> $arguments
     *
     * @return mixed
     */
    final public function fireExtensionEvent(string $name, array $arguments = [])
    {
        foreach ($this->extensions as $extension) {
            /**
             * Check if the extension implements the required event name
             */
            if (method_exists($extension, $name)) {
                /**
                 * method_exists() is also true for a private or protected
                 * method: the call then throws the TypeError of PHP
                 *
                 * @var callable $callback
                 */
                $callback = [$extension, $name];

                if (!empty($arguments)) {
                    $status = call_user_func_array(
                        $callback,
                        $arguments
                    );
                } else {
                    $status = call_user_func($callback);
                }

                /**
                 * Only string statuses means the extension processes
                 * something
                 */
                if (is_string($status)) {
                    return $status;
                }
            }
        }

        return null;
    }

    /**
     * Resolves function intermediate code into PHP function calls
     *
     * @phpstan-param mvc_volt_node $expr
     *
     * @throws Exception
     */
    public function functionCall(array $expr, bool $doubleQuotes = false): string
    {
        /** @var array<array-key, mixed> $nameExpr */
        $nameExpr = $expr["name"];
        $nameType = $nameExpr["type"];

        /**
         * The TagLocator helpers sometimes receive line endings
         * as parameters. Using single quotes is not going to make
         * that work. As such we need to recalculate the arguments
         */
        $arguments     = "";
        $funcArguments = $expr["arguments"] ?? null;
        if (isset($expr["arguments"])) {
            /** @var array<array-key, mixed> $funcArguments */
            $arguments = $this->expression($funcArguments, $doubleQuotes);
        }

        /**
         * Check if it's a single function
         */
        if ($nameType == Opcode::IDENTIFIER->value) {
            /** @var string $name */
            $name = $nameExpr["value"];

            /**
             * Check if any of the registered extensions provide compilation for
             * this function
             */
            if (!empty($this->extensions)) {
                /**
                 * Notify the extensions about being compiling a function
                 */
                $code = $this->fireExtensionEvent(
                    "compileFunction",
                    [$name, $arguments, $funcArguments]
                );

                if (is_string($code)) {
                    return $code;
                }
            }

            /**
             * Check if it's a user defined function
             */
            if (!empty($this->functions) && array_key_exists($name, $this->functions)) {
                $definition = $this->functions[$name];

                /**
                 * Use the string as function
                 */
                if (is_string($definition)) {
                    return $definition . "(" . $arguments . ")";
                }

                /**
                 * Execute the function closure returning the compiled
                 * definition
                 */
                if ($definition instanceof Closure) {
                    // A user function closure returns the compiled call.
                    return self::weakReturnString(
                        call_user_func_array($definition, [$arguments, $funcArguments])
                    );
                }

                // The parser records the origin of every node.
                /** @var array{file: string, line: int} $expr */
                throw new InvalidUserFunctionDefinition((string) $name, (string) $expr["file"], (int) $expr["line"]);
            }

            /**
             * This function includes the previous rendering stage
             */
            if ($name == "get_content" || $name == "content") {
                return '$this->getContent()';
            }

            /**
             * This function includes views of volt or others template engines
             * dynamically
             */
            if ($name == "partial") {
                return '$this->withScope(get_defined_vars())->partial(' . $arguments . ')';
            }

            /**
             * This function embeds the parent block in the current block
             */
            if ($name == "super") {
                $extendedBlocks = $this->extendedBlocks;

                if (is_array($extendedBlocks)) {
                    $currentBlock = $this->currentBlock;

                    if (null !== $currentBlock && isset($extendedBlocks[$currentBlock])) {
                        $block     = $extendedBlocks[$currentBlock];
                        $exprLevel = $this->exprLevel;

                        if (is_array($block)) {
                            /** @var string $code */
                            $code = $this->statementListOrExtends($block);

                            if ($exprLevel == 1) {
                                $escapedCode = $code;
                            } else {
                                $escapedCode = addslashes($code);
                            }
                        } else {
                            // A block that is not a statement list is template text.
                            /** @var string $block */
                            if ($exprLevel == 1) {
                                $escapedCode = $block;
                            } else {
                                $escapedCode = addslashes($block);
                            }
                        }

                        /**
                         * If the super() is the first level we don't escape it
                         */
                        if ($exprLevel == 1) {
                            return $escapedCode;
                        }

                        return "'" . $escapedCode . "'";
                    }
                }

                return "''";
            }

            /**
             * Check if it's a method in Phalcon\Tag
             *
             * @todo This needs a lot of refactoring and will break a lot of applications if removed
             */
            if ($name === "preload") {
                return '$this->preload(' . $arguments . ")";
            }

            /**
             * Check if it's a method in Phalcon\Tag
             *
             * @todo This needs a lot of refactoring and will break a lot of applications if removed
             */
            $method       = lcfirst($this->toCamelize($name));
            $arrayHelpers = [
                'link_to'        => true,
                'image'          => true,
                'form_legacy'    => true,
                'submit_button'  => true,
                'radio_field'    => true,
                'check_field'    => true,
                'file_field'     => true,
                'hidden_field'   => true,
                'password_field' => true,
                'text_area'      => true,
                'text_field'     => true,
                'email_field'    => true,
                'date_field'     => true,
                'tel_field'      => true,
                'numeric_field'  => true,
                'image_input'    => true,
            ];

            if (method_exists("Phalcon\\Tag", $method)) {
                if (isset($arrayHelpers[$name])) {
                    return "\Phalcon\Tag::" . $method . "([" . $arguments . "])";
                }

                return "\Phalcon\Tag::" . $method . "(" . $arguments . ")";
            }

            /**
             * These are for the TagLocator
             */
            if (null !== $this->container && true === $this->container->has("tag")) {
                /** @var TagLocator $tagService */
                $tagService = $this->container->get("tag");
                if (true === $tagService->has($name)) {
                    /**
                     * recalculate the arguments because we need them double
                     * quoted
                     */
                    $arguments     = "";
                    $funcArguments = $expr["arguments"] ?? null;
                    if (isset($expr["arguments"])) {
                        /** @var array<array-key, mixed> $funcArguments */
                        $arguments = $this->expression($funcArguments, true);
                    }

                    return '$this->tag->' . $name . "(" . $arguments . ")";
                }
            }

            /**
             * Get a dynamic URL
             */
            if ($name == "url") {
                return '$this->url->get(' . $arguments . ')';
            }

            /**
             * Get a static URL
             */
            if ($name == "static_url") {
                return '$this->url->getStatic(' . $arguments . ")";
            }

            if ($name == "date") {
                return "date(" . $arguments . ")";
            }

            if ($name == "time") {
                return "time()";
            }

            if ($name == "dump") {
                return "var_dump(" . $arguments . ")";
            }

            if ($name == "version") {
                return "(new Phalcon\\Support\\Version)->get()";
            }

            if ($name == "version_id") {
                return "(new Phalcon\\Support\\Version)->getId()";
            }

            /**
             * Read PHP constants in templates
             */
            if ($name == "constant") {
                return "constant(" . $arguments . ")";
            }

            /**
             * By default it tries to call a macro
             */
            return '$' . "this->callMacro('" . $name . "', [" . $arguments . "])";
        }

        return $this->expression($nameExpr, $doubleQuotes) . "(" . $arguments . ")";
    }

    /**
     * Returns the path to the last compiled template
     */
    public function getCompiledTemplatePath(): string
    {
        /**
         * compile() sets the path before any read.
         */
        /** @var string $compiledTemplatePath */
        $compiledTemplatePath = $this->compiledTemplatePath;

        return $compiledTemplatePath;
    }

    /**
     * Returns the internal dependency injector
     */
    public function getDI(): DiInterface | null
    {
        return $this->container;
    }

    /**
     * Returns the list of extensions registered in Volt
     *
     * @phpstan-return list<object>
     */
    public function getExtensions(): array
    {
        return $this->extensions;
    }

    /**
     * Register the user registered filters
     *
     * @phpstan-return array<string, mixed>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * Register the user registered functions
     *
     * @phpstan-return array<string, mixed>
     */
    public function getFunctions(): array
    {
        return $this->functions;
    }

    /**
     * Returns a compiler's option
     */
    public function getOption(string $option): string | null
    {
        /** @var string|null $value */
        $value = $this->options[$option] ?? null;

        /**
         * cphalcon returns the value with no change. In weak mode, a scalar
         * value becomes a string.
         */
        return is_scalar($value) ? self::weakReturnString($value) : $value;
    }

    /**
     * Returns the compiler options
     *
     * @phpstan-return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Returns the path that is currently being compiled
     */
    public function getTemplatePath(): string
    {
        /**
         * compile() sets the path before any read.
         */
        /** @var string $currentPath */
        $currentPath = $this->currentPath;

        return $currentPath;
    }

    /**
     * Return a unique prefix to be used as prefix for compiled variables and
     * contexts
     *
     * @throws Exception
     */
    public function getUniquePrefix(): string
    {
        /**
         * If the unique prefix is not set we use a hash using the modified
         * Berstein algorithm
         */
        if (!$this->prefix) {
            $this->prefix = $this->getUniquePathKey($this->currentPath);
        }

        /**
         * The user could use a closure generator
         */
        if (is_object($this->prefix) && $this->prefix instanceof Closure) {
            /** @var string $prefix */
            $prefix = call_user_func_array(
                $this->prefix,
                [
                    $this,
                ]
            );

            $this->prefix = $prefix;
        }

        if (!is_string($this->prefix)) {
            throw new InvalidCompilationPrefix();
        }

        return $this->prefix;
    }

    /**
     * Parses a Volt template returning its intermediate representation
     *
     *```php
     * print_r(
     *     $compiler->parse("{{ 3 + 2 }}")
     * );
     *```
     *
     * @phpstan-return mvc_volt_node
     * @throws ViewException
     */
    public function parse(string $viewCode): array
    {
        return $this->parseView($viewCode, 'eval code');
    }

    /**
     * Resolves filter intermediate code into a valid PHP expression
     *
     * @phpstan-param mvc_volt_node $test
     *
     * @throws Exception
     */
    public function resolveTest(array $test, string $left): string
    {
        $type = $test["type"];

        /**
         * Check if right part is a single identifier
         */
        if ($type == Opcode::IDENTIFIER->value) {
            $name = $test["value"];

            switch ($name) {
                case "empty":
                    return "empty(" . $left . ")";
                case "even":
                    return "(((" . $left . ") % 2) == 0)";
                case "odd":
                    return "(((" . $left . ") % 2) != 0)";
                case "numeric":
                    return "is_numeric(" . $left . ")";
                case "scalar":
                    return "is_scalar(" . $left . ")";
                case "iterable":
                    return "(is_array(" . $left . ") || (" . $left . ") instanceof Traversable)";
            }
        }

        /**
         * Check if right part is a function call
         */
        if ($type == Opcode::FCALL->value) {
            /** @var array<array-key, mixed> $testName */
            $testName = $test["name"];

            if (isset($testName["value"])) {
                $name = $testName["value"];
                // A test that takes an operand is parsed as a function call.
                /** @var array{arguments: array<array-key, mixed>} $test */
                switch ($name) {
                    case "divisibleby":
                        return "((("
                            . $left
                            . ") % ("
                            . $this->expression($test["arguments"])
                            . ")) == 0)";
                    case "sameas":
                        return "("
                            . $left
                            . ") === ("
                            . $this->expression($test["arguments"])
                            . ")";
                    case "type":
                        return "gettype("
                            . $left
                            . ") === ("
                            . $this->expression($test["arguments"])
                            . ")";
                }
            }
        }

        /**
         * Fall back to the equals operator
         */
        return $left . " == " . $this->expression($test);
    }

    /**
     * Sets the dependency injector
     */
    public function setDI(DiInterface $container): void
    {
        $this->container = $container;
    }

    /**
     * Sets a single compiler option
     *
     * @return $this
     */
    public function setOption(string $option, mixed $value): static
    {
        $this->options[$option] = $value;

        /**
         * The virtual paths use the "separator" option
         */
        $this->virtualPaths = [];

        return $this;
    }

    /**
     * Sets the compiler options
     *
     * @phpstan-param array<string, mixed> $options
     *
     * @return $this
     */
    public function setOptions(array $options): static
    {
        $this->options = $options;

        /**
         * The virtual paths use the "separator" option
         */
        $this->virtualPaths = [];

        return $this;
    }

    /**
     * Set a unique prefix to be used as prefix for compiled variables
     *
     * @return $this
     */
    public function setUniquePrefix(string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    /**
     * Compiles a Volt source code returning a PHP plain version
     *
     * @phpstan-return array<array-key, mixed>|string
     * @throws Exception
     */
    protected function compileSource(
        string $viewCode,
        bool $extendsMode = false
    ): array | string {
        /**
         * Reset the compilation state. A clone (extends, include) also gets
         * the state of its parent.
         */
        $this->extended       = false;
        $this->extendedBlocks = false;
        $this->blocks         = null;
        $this->level          = 0;
        $this->foreachLevel   = 0;
        $this->blockLevel     = 0;
        $this->exprLevel      = 0;

        /**
         * Check for compilation options
         */
        if (!empty($this->options) && isset($this->options["autoescape"])) {
            /**
             * Enable autoescape globally
             */
            $autoescape = $this->options["autoescape"];
            if (!is_bool($autoescape)) {
                throw new InvalidOptionType("autoescape", "bool");
            }

            $this->autoescape = $autoescape;
        }

        $intermediate = $this->parseView($viewCode, $this->currentPath ?? 'eval code');
        $compilation  = $this->statementList($intermediate, $extendsMode);

        /**
         * Check if the template is extending another
         */
        $extended = $this->extended;

        if ($extended === true) {
            /**
             * Multiple-Inheritance is allowed
             */
            if ($extendsMode === true) {
                $finalCompilation = [];
            } else {
                $finalCompilation = null;
            }

            $blocks = $this->blocks;
            // An extending template always holds the parent blocks.
            /** @var array<array-key, mixed> $extendedBlocks */
            $extendedBlocks = $this->extendedBlocks;

            /**
             * When the local template extends a parent but does not define any
             * blocks of its own, "blocks" is null. Coerce it to an array so
             * array_key_exists() below never receives a non-array value.
             */
            if (!is_array($blocks)) {
                $blocks = [];
            }

            foreach ($extendedBlocks as $name => $block) {
                /**
                 * If name is a string then is a block name
                 */
                if (is_string($name)) {
                    if (array_key_exists($name, $blocks)) {
                        /**
                         * The block is set in the local template
                         */
                        $localBlock         = $blocks[$name];
                        $this->currentBlock = $name;

                        /**
                         * This is to ensure in PHP 8.0 we pass an array to statementList
                         */
                        if (null === $localBlock) {
                            $localBlock = [];
                        }

                        /** @var array<array-key, mixed> $localBlock */
                        $blockCompilation = $this->statementList($localBlock);
                    } else {
                        if (is_array($block)) {
                            /**
                             * The block is not set local only in the extended
                             * template
                             */
                            $blockCompilation = $this->statementList($block);
                        } else {
                            // A block that is not a statement list is template text.
                            /** @var string $block */
                            $blockCompilation = $block;
                        }
                    }

                    if ($extendsMode) {
                        /** @var array<array-key, string> $finalCompilation */
                        $finalCompilation[$name] = $blockCompilation;
                    } else {
                        /** @var string|null $finalCompilation */
                        $finalCompilation .= $blockCompilation;
                    }
                } else {
                    /**
                     * Here the block is an already compiled text
                     */
                    // A block stored under a numeric key is compiled text.
                    /** @var string $block */
                    if ($extendsMode) {
                        /** @var array<array-key, string> $finalCompilation */
                        $finalCompilation[] = $block;
                    } else {
                        /** @var string|null $finalCompilation */
                        $finalCompilation .= $block;
                    }
                }
            }

            // The parent template always contributes at least one block.
            /** @var array<array-key, mixed>|string $finalCompilation */
            return $finalCompilation;
        }

        if ($extendsMode) {
            /**
             * In extends mode we return the template blocks instead of the
             * compilation
             */
            /**
             * A template that defines no blocks of its own gives back an
             * empty array.
             */
            $blocks = $this->blocks;

            if (!is_array($blocks)) {
                $blocks = [];
            }

            return $blocks;
        }

        return $compilation;
    }

    /**
     * Gets the final path with VIEW
     *
     * @return string
     */
    protected function getFinalPath(string $path)
    {
        /**
         * Absolute paths are used as they are
         */
        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        /**
         * Paths starting with "./" or "../" are resolved relative to the
         * directory of the template currently being compiled
         */
        if (str_starts_with($path, "./") || str_starts_with($path, "../")) {
            return dirname((string) $this->currentPath) . DIRECTORY_SEPARATOR . $path;
        }

        if (null !== $this->view) {
            $viewsDirs = $this->view->getViewsDir();

            if (is_array($viewsDirs)) {
                $viewsDir = '';

                foreach ($viewsDirs as $viewsDir) {
                    if ($this->phpFileExists($viewsDir . $path)) {
                        return $viewsDir . $path;
                    }
                }

                return $viewsDir . $path;
            }

            return $viewsDirs . $path;
        }

        return $path;
    }

    /**
     * Resolves filter intermediate code into PHP function calls
     *
     * @phpstan-param mvc_volt_node $filter
     *
     * @throws Exception
     */
    final protected function resolveFilter(array $filter, string $left): string
    {
        $type = $filter["type"];

        /**
         * Check if the filter is a single identifier
         */
        if ($type == Opcode::IDENTIFIER->value) {
            /** @var string $name */
            $name = $filter["value"];
        } else {
            if ($type != Opcode::FCALL->value) {
                /**
                 * Unknown filter throw an exception
                 */
                // The parser records the origin of every node.
                /** @var array{file: string, line: int} $filter */
                throw new UnknownVoltFilterType((string) $filter["file"], (int) $filter["line"]);
            }

            /** @var array<array-key, mixed> $functionName */
            $functionName = $filter["name"];
            /** @var string $name */
            $name         = $functionName["value"];
        }

        $funcArguments = null;

        /**
         * Resolve arguments
         */
        $arguments = $left;
        if (isset($filter["arguments"])) {
            /** @var array<array-key, mixed> $funcArguments */
            $funcArguments = $filter["arguments"];

            /**
             * "default" filter is not the first argument, improve this!
             */
            if ($name !== "default") {
                $file = $filter["file"];
                $line = $filter["line"];

                /**
                 * TODO: Implement this function directly
                 */
                array_unshift(
                    $funcArguments,
                    [
                        "expr" => [
                            "type"  => 364,
                            "value" => $left,
                            "file"  => $file,
                            "line"  => $line,
                        ],
                        "file" => $file,
                        "line" => $line,
                    ]
                );
            }

            $arguments = $this->expression($funcArguments);
        }

        /**
         * Check if any of the registered extensions provide compilation for
         * this filter
         */
        if (!empty($this->extensions)) {
            /**
             * Notify the extensions about being compiling a function
             */
            $code = $this->fireExtensionEvent(
                "compileFilter",
                [$name, $arguments, $funcArguments]
            );

            if (is_string($code)) {
                return $code;
            }
        }

        /**
         * Check if it's a user defined filter
         */
        if (array_key_exists($name, $this->filters)) {
            $definition = $this->filters[$name];

            /**
             * The definition is a string
             */
            if (is_string($definition)) {
                return $definition . "(" . $arguments . ")";
            }

            /**
             * The definition is a closure
             */
            if ($definition instanceof Closure) {
                // A user filter closure returns the compiled call.
                return self::weakReturnString(
                    call_user_func_array($definition, [$arguments, $funcArguments])
                );
            }

            /**
             * Invalid filter definition throw an exception
             */
            // The parser records the origin of every node.
            /** @var array{file: string, line: int} $filter */
            throw new InvalidUserFilterDefinition((string) $name, (string) $filter["file"], (int) $filter["line"]);
        }

        switch ($name) {
            case "abs":
                return "abs(" . $arguments . ")";
            case "capitalize":
                return "ucwords(" . $arguments . ")";
            case "convert_encoding":
                return '$this->convertEncoding(' . $arguments . ")";
            case "default":
                return "(empty(" . $left . ") ? ("
                    . $arguments . ") : ("
                    . $left . "))";
            case "e":
            case "escape":
                return '$this->escaper->html(' . $arguments . ")";
            case "escape_attr":
                return '$this->escaper->attributes(' . $arguments . ")";
            case "escape_css":
                return '$this->escaper->css(' . $arguments . ")";
            case "escape_js":
                return '$this->escaper->js(' . $arguments . ")";
            case "format":
                return "sprintf(" . $arguments . ")";
            case "join":
                /** @var array{0: array{expr: array<array-key, mixed>}, 1: array{expr: array<array-key, mixed>}} $funcArguments */
                return "join(" . $this->expression($funcArguments[1]["expr"])
                    . ", " . $this->expression($funcArguments[0]["expr"]) . ")";
            case "json_encode":
                return "json_encode(" . $arguments . ")";
            case "json_decode":
                return "json_decode(" . $arguments . ")";
            case "keys":
                return "array_keys(" . $arguments . ")";
            case "left_trim":
                return "ltrim(" . $arguments . ")";
            case "length":
                return '$this->length(' . $arguments . ")";
            case "lower":
            case "lowercase":
                if (
                    null !== $this->container &&
                    true === $this->container->has("helper")
                ) {
                    return '$this->helper->lower(' . $arguments . ")";
                } else {
                    return "strtolower(" . $arguments . ")";
                }
                // no break
            case "right_trim":
                return "rtrim(" . $arguments . ")";
            case "nl2br":
                return "nl2br(" . $arguments . ")";
            case "slashes":
                return "addslashes(" . $arguments . ")";
            case "slice":
                return '$this->slice(' . $arguments . ")";
            case "sort":
                return '$this->sort(' . $arguments . ")";
            case "stripslashes":
                return "stripslashes(" . $arguments . ")";
            case "striptags":
                return "strip_tags(" . $arguments . ")";
            case "trim":
                return "trim(" . $arguments . ")";
            case "upper":
            case "uppercase":
                if (
                    null !== $this->container &&
                    true === $this->container->has("helper")
                ) {
                    return '$this->helper->upper(' . $arguments . ")";
                } else {
                    return "strtoupper(" . $arguments . ")";
                }
                // no break
            case "url_encode":
                return "urlencode(" . $arguments . ")";
            default:
                // The parser records the origin of every node.
                /** @var array{file: string, line: int} $filter */
                throw new UnknownVoltFilter((string) $name, (string) $filter["file"], (int) $filter["line"]);
        }
    }

    /**
     * Traverses a statement list compiling each of its nodes
     *
     * @phpstan-param mvc_volt_node $statements
     *
     * @return string|null
     * @phpstan-return string
     * @throws Exception
     */
    final protected function statementList(
        array $statements,
        bool $extendsMode = false
    ): string {
        /**
         * Nothing to compile
         */
        if (empty($statements)) {
            return "";
        }

        /**
         * Increase the statement recursion level in extends mode
         */
        $blockMode = $this->extended || $extendsMode;

        if ($blockMode === true) {
            $this->blockLevel++;
        }

        $this->level++;

        $compilation = null;
        foreach ($statements as $statement) {
            /**
             * All statements must be arrays
             */
            if (!is_array($statement)) {
                throw new CorruptedStatement();
            }

            /**
             * Check if the statement is valid
             */
            if (!isset($statement["type"])) {
                // The parser records the origin of every node.
                /** @var array{file: string, line: int} $statement */
                throw new InvalidStatement((string) $statement["file"], (int) $statement["line"], $statement);
            }

            /**
             * Check if extensions have implemented custom compilation for this
             * statement
             */
            if (!empty($this->extensions)) {
                /**
                 * Notify the extensions about being resolving a statement
                 */
                $tempCompilation = $this->fireExtensionEvent(
                    "compileStatement",
                    [$statement]
                );

                if (is_string($tempCompilation)) {
                    $compilation .= $tempCompilation;

                    continue;
                }
            }

            /**
             * Get the statement type
             */
            /** @var int $type */
            $type = $statement["type"];

            /**
             * Compile the statement according to the statement's type
             */
            switch ($type) {
                case Opcode::RAW_FRAGMENT->value:
                    if (isset($statement["value"])) {
                        /** @var array{value: string} $statement */
                        $compilation .= $statement["value"];
                    }

                    break;

                case Opcode::IF->value:
                    $compilation .= $this->compileIf($statement, $extendsMode);
                    break;

                case Opcode::ELSEIF->value:
                    $compilation .= $this->compileElseIf($statement);
                    break;

                case Opcode::SWITCH->value:
                    $compilation .= $this->compileSwitch(
                        $statement,
                        $extendsMode
                    );

                    break;

                case Opcode::CASE->value:
                    $compilation .= $this->compileCase($statement);
                    break;

                case Opcode::DEFAULT->value:
                    $compilation .= $this->compileCase($statement, false);
                    break;

                case Opcode::FOR->value:
                    $compilation .= $this->compileForeach(
                        $statement,
                        $extendsMode
                    );

                    break;

                case Opcode::SET->value:
                    $compilation .= $this->compileSet($statement);
                    break;

                case Opcode::ECHO->value:
                    $compilation .= $this->compileEcho($statement);
                    break;

                case Opcode::BLOCK->value:
                    /**
                     * Block statement
                     */
                    /** @var string $blockName */
                    $blockName       = $statement["name"];
                    $blockStatements = $statement["block_statements"] ?? null;
                    $blocks          = $this->blocks;

                    if ($blockMode) {
                        if (!is_array($blocks)) {
                            $blocks = [];
                        }

                        /**
                         * Create a unamed block
                         */
                        if ($compilation !== null) {
                            $blocks[]    = $compilation;
                            $compilation = null;
                        }

                        /**
                         * In extends mode we add the block statements to the
                         * blocks variable
                         */
                        $blocks[$blockName] = $blockStatements;
                        $this->blocks       = $blocks;
                    } else {
                        if (is_array($blockStatements)) {
                            $compilation .= $this->statementList(
                                $blockStatements,
                                $extendsMode
                            );
                        }
                    }

                    break;

                case Opcode::EXTENDS->value:
                    /**
                     * Extends statement
                     */
                    /**
                     * An expression path has no "value". Use an empty path, the same as cphalcon.
                     *
                     * @var array{value?: string} $path
                     */
                    $path      = $statement["path"];
                    $finalPath = $this->getFinalPath($path["value"] ?? "");
                    $extended  = true;

                    /**
                     * Perform a sub-compilation of the extended file
                     */
                    $subCompiler     = clone $this;
                    $tempCompilation = $subCompiler->compile(
                        $finalPath,
                        $extended
                    );

                    /**
                     * If the compilation does not return anything we include the
                     * compiled path
                     */
                    if ($tempCompilation === null) {
                        $tempCompilation = $this->phpFileGetContents(
                            $subCompiler->getCompiledTemplatePath()
                        );
                    }

                    /** @var array<array-key, mixed>|bool|string $extendedBlocks */
                    $extendedBlocks = $tempCompilation;

                    $this->extended       = true;
                    $this->extendedBlocks = $extendedBlocks;
                    $blockMode            = $extended;

                    break;

                case Opcode::INCLUDE->value:
                    $compilation .= $this->compileInclude($statement);

                    break;

                case Opcode::DO->value:
                    $compilation .= $this->compileDo($statement);
                    break;

                case Opcode::RETURN->value:
                    $compilation .= $this->compileReturn($statement);
                    break;

                case Opcode::AUTOESCAPE->value:
                    $compilation .= $this->compileAutoEscape(
                        $statement,
                        $extendsMode
                    );

                    break;

                case Opcode::CONTINUE->value:
                    /**
                     * "Continue" statement
                     */
                    $compilation .= "<?php continue; ?>";
                    break;

                case Opcode::BREAK->value:
                    /**
                     * "Break" statement
                     */
                    $compilation .= "<?php break; ?>";
                    break;

                case Opcode::ELSEFOR->value:
                    /**
                     * "Forelse" condition
                     */
                    $compilation .= $this->compileForElse();
                    break;

                case Opcode::MACRO->value:
                    /**
                     * Define a macro
                     */
                    $compilation .= $this->compileMacro(
                        $statement,
                        $extendsMode
                    );

                    break;

                case Opcode::CALL->value:
                    /**
                     * "Call" statement
                     */
                    $compilation .= $this->compileCall(
                        $statement,
                        $extendsMode
                    );

                    break;

                case Opcode::EMPTY_STATEMENT->value:
                    /**
                     * Empty statement
                     */
                    break;

                default:
                    // The parser records the origin of every node.
                    /** @var array{file: string, line: int} $statement */
                    throw new UnknownVoltStatement((int) $type, (string) $statement["file"], (int) $statement["line"]);
            }
        }

        /**
         * Reduce the statement level nesting
         */
        if ($blockMode === true) {
            $level = $this->blockLevel;

            if (
                $level == 1 &&
                $compilation !== null
            ) {
                $this->blocks[] = $compilation;
            }

            $this->blockLevel--;
        }

        $this->level--;

        return (string) $compilation;
    }

    /**
     * Compiles a block of statements
     *
     * @return mixed
     * @throws Exception
     */
    final protected function statementListOrExtends(mixed $statements)
    {
        /**
         * Resolve the statement list as normal
         */
        if (!is_array($statements)) {
            return $statements;
        }

        /**
         * If all elements in the statement list are arrays we resolve this as a
         * statementList
         */
        $isStatementList = true;
        if (!isset($statements["type"])) {
            foreach ($statements as $statement) {
                if (!is_array($statement)) {
                    $isStatementList = false;

                    break;
                }
            }
        }

        /**
         * Resolve the statement list as normal
         */
        if ($isStatementList) {
            return $this->statementList($statements);
        }

        /**
         * Is an array but not a statement list?
         */
        return $statements;
    }

    /**
     * Returns a compile option, as cphalcon: the option, else the deprecated
     * name of the option with a deprecation notice, else the default value.
     * A `null` value is a value, as with Zephir `fetch`.
     *
     * @param array<array-key, mixed> $options
     */
    private function getCompileOption(
        array $options,
        string $name,
        mixed $default,
        string $deprecatedName = ""
    ): mixed {
        if (array_key_exists($name, $options)) {
            return $options[$name];
        }

        if ("" !== $deprecatedName && array_key_exists($deprecatedName, $options)) {
            trigger_error(
                "The '" . $deprecatedName . "' option is deprecated. Use '"
                . $name . "' instead.",
                E_USER_DEPRECATED
            );

            return $options[$deprecatedName];
        }

        return $default;
    }

    private function getUniquePathKey(string | null $path): string | null
    {
        /**
         * Zephir's unique_path_key() returns null for a value that is not a
         * string.
         */
        if (null === $path) {
            return null;
        }

        /**
         * Modified Bernstein (DJBX33A) hash over the path including its
         * trailing NUL byte, returned as an unsigned 64-bit integer.
         * Mirrors Zephir's unique_path_key()/zend_hash_func().
         */
        $hash   = 5381;
        $length = strlen($path);

        for ($index = 0; $index <= $length; $index++) {
            $char = $index < $length ? ord($path[$index]) : 0;

            /**
             * hash = (hash * 33 + char) mod 2^64, using 32-bit limbs to keep
             * the arithmetic inside PHP's signed integer range.
             */
            $low  = ($hash & 0xFFFFFFFF) * 33 + $char;
            $high = (($hash >> 32) & 0xFFFFFFFF) * 33 + ($low >> 32);
            $hash = (($high & 0xFFFFFFFF) << 32) | ($low & 0xFFFFFFFF);
        }

        return "v" . sprintf('%u', $hash);
    }

    /**
     * Checks whether a path is absolute (Unix root, Windows UNC or drive)
     */
    private function isAbsolutePath(string $path): bool
    {
        /**
         * Unix absolute path or Windows UNC path
         */
        if (str_starts_with($path, "/") || str_starts_with($path, "\\")) {
            return true;
        }

        /**
         * Windows absolute path with a drive letter, e.g. "C:\" or "C:/"
         */
        if (strlen($path) >= 2 && ctype_alpha(substr($path, 0, 1)) && substr($path, 1, 1) === ":") {
            return true;
        }

        return false;
    }

    /**
     * @phpstan-param mvc_volt_node $expression
     */
    private function isTagFactory(array $expression): bool
    {
        /**
         * This will check recursively:
         * - If we have a "name" array.
         * - If the "name" has a "left" sub-array
         * - If the "left" sub-array has a "value" of "tag"
         * - If the "left" has another sub-array then recurse
         */
        if (isset($expression["name"])) {
            /** @var array<array-key, mixed> $name */
            $name = $expression["name"];
            if (isset($name["left"])) {
                /** @var array<array-key, mixed> $left */
                $left = $name["left"];

                /**
                 * There is a value, get it and check it
                 */
                if (isset($left["value"])) {
                    return $left["value"] === "tag";
                } else {
                    /**
                     * There is a "name" so that is nested, recursion
                     */
                    if (isset($left["name"]) && is_array($left["name"])) {
                        return $this->isTagFactory($left);
                    }
                }
            }
        }

        return false;
    }

    /**
     * Parses the view code. Parser and scanner errors are thrown as
     * Phalcon\Mvc\View\Exception, the same as cphalcon.
     *
     * @phpstan-return mvc_volt_node
     * @throws ViewException
     */
    private function parseView(string $viewCode, string $templatePath): array
    {
        try {
            return $this->parser->parse($viewCode, $templatePath);
        } catch (VoltException $ex) {
            throw new ViewException($ex->getMessage(), $ex->getCode(), $ex);
        }
    }
}
