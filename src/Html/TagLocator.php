<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Implementation of this file has been influenced by AuraPHP
 * @link    https://github.com/auraphp/Aura.Html
 * @license https://github.com/auraphp/Aura.Html/blob/2.x/LICENSE
 */

declare(strict_types=1);

namespace Phalcon\Html;

use Closure;
use Phalcon\Contracts\Html\HtmlTypes;
use Phalcon\Contracts\Html\TagLocator as TagLocatorContract;
use Phalcon\Html\Escaper\EscaperInterface;
use Phalcon\Html\Exceptions\ServiceNotRegistered;
use Phalcon\Html\Helper\Anchor;
use Phalcon\Html\Helper\Base;
use Phalcon\Html\Helper\Body;
use Phalcon\Html\Helper\Breadcrumbs;
use Phalcon\Html\Helper\Button;
use Phalcon\Html\Helper\Close;
use Phalcon\Html\Helper\Doctype;
use Phalcon\Html\Helper\Element;
use Phalcon\Html\Helper\Form;
use Phalcon\Html\Helper\FriendlyTitle;
use Phalcon\Html\Helper\Img;
use Phalcon\Html\Helper\Input\Checkbox;
use Phalcon\Html\Helper\Input\CheckboxGroup;
use Phalcon\Html\Helper\Input\Generic;
use Phalcon\Html\Helper\Input\Radio;
use Phalcon\Html\Helper\Input\RadioGroup;
use Phalcon\Html\Helper\Input\Select;
use Phalcon\Html\Helper\Input\Textarea;
use Phalcon\Html\Helper\Label;
use Phalcon\Html\Helper\Link;
use Phalcon\Html\Helper\Meta;
use Phalcon\Html\Helper\Ol;
use Phalcon\Html\Helper\Preload;
use Phalcon\Html\Helper\Script;
use Phalcon\Html\Helper\Style;
use Phalcon\Html\Helper\Tag;
use Phalcon\Html\Helper\Title;
use Phalcon\Html\Helper\Ul;
use Phalcon\Html\Helper\VoidTag;
use Phalcon\Http\ResponseInterface;
use Phalcon\Mvc\Url\UrlInterface;
use Phalcon\Support\Traits\WeakTypesTrait;

/**
 * ServiceLocator implementation for Tag helpers.
 *
 * Built-in services are seeded by the constructor. Users may add or override
 * services via `set()`, passing a Closure that returns the helper instance.
 *
 * Helpers are cached per name after first construction.
 *
 * `__call()` resolves the named helper and dispatches to its `__invoke()`,
 * so each entry in the @method block below describes the result of calling
 * `$locator->serviceName(...)` rather than `getInstance("serviceName")`.
 *
 * @phpstan-import-type html_attributes from HtmlTypes
 * @phpstan-import-type html_group_options from HtmlTypes
 * @phpstan-import-type html_factory_instances from HtmlTypes
 * @phpstan-import-type html_factory_services from HtmlTypes
 *
 * @method string        a(string $href, string $text, html_attributes $attributes = [], bool $raw = false)
 * @method string        aRaw(string $href, string $text, html_attributes $attributes = [])
 * @method string        base(string $href, html_attributes $attributes = [])
 * @method string        body(html_attributes $attributes = [])
 * @method Breadcrumbs   breadcrumbs(string $indent = '    ', string $delimiter = "\n")
 * @method string        button(string $text, html_attributes $attributes = [], bool $raw = false)
 * @method string        buttonRaw(string $text, html_attributes $attributes = [])
 * @method string        close(string $tag, bool $raw = false)
 * @method Doctype       doctype(int $type = Doctype::HTML5, string $delimiter = "\n")
 * @method string        element(string $tag, string $text, html_attributes $attributes = [], bool $raw = false)
 * @method string        elementRaw(string $tag, string $text, html_attributes $attributes = [])
 * @method string        form(html_attributes $attributes = [])
 * @method string        friendlyTitle(string $text, string $separator = '-', bool $lower = true, mixed $replace = null)
 * @method string        img(string $src, html_attributes $attributes = [])
 * @method Checkbox      inputCheckbox(string $name, string $value = null, html_attributes $attributes = [])
 * @method CheckboxGroup inputCheckboxGroup(string $name, array $options, mixed $checked = null, array $attributes = [])
 * @method Generic       inputColor(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputDate(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputDateTime(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputDateTimeLocal(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputEmail(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputFile(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputHidden(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputImage(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputInput(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputMonth(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputNumeric(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputPassword(string $name, string $value = null, html_attributes $attributes = [])
 * @method Radio         inputRadio(string $name, string $value = null, html_attributes $attributes = [])
 * @method RadioGroup    inputRadioGroup(string $name, array $options, mixed $checked = null, array $attributes = [])
 * @method Generic       inputRange(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputSearch(string $name, string $value = null, html_attributes $attributes = [])
 * @method Select        inputSelect(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputSubmit(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputTel(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputText(string $name, string $value = null, html_attributes $attributes = [])
 * @method Textarea      inputTextarea(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputTime(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputUrl(string $name, string $value = null, html_attributes $attributes = [])
 * @method Generic       inputWeek(string $name, string $value = null, html_attributes $attributes = [])
 * @method string        label(string $label, html_attributes $attributes = [], bool $raw = false)
 * @method string        labelRaw(string $label, html_attributes $attributes = [])
 * @method Link          link(string $indent = '    ', string $delimiter = "\n")
 * @method Meta          meta(string $indent = '    ', string $delimiter = "\n")
 * @method Ol            ol(string $indent = '    ', string $delimiter = null, html_attributes $attributes = [])
 * @method Ol            olRaw(string $indent = '    ', string $delimiter = null, html_attributes $attributes = [])
 * @method string        preload(string $href, string $type = 'style', html_attributes $attributes = [])
 * @method Script        script(string $indent = '    ', string $delimiter = "\n")
 * @method Style         style(string $indent = '    ', string $delimiter = "\n")
 * @method string        tag(string $name, html_attributes $attributes = [])
 * @method Title         title(string $indent = '    ', string $delimiter = "\n")
 * @method Ul            ul(string $indent = '    ', string $delimiter = null, html_attributes $attributes = [])
 * @method Ul            ulRaw(string $indent = '    ', string $delimiter = null, html_attributes $attributes = [])
 * @method string        voidTag(string $name, html_attributes $attributes = [])
 */
class TagLocator implements TagLocatorContract
{
    use WeakTypesTrait;

    /**
     * @phpstan-var html_factory_services
     */
    protected array $factories = [];

    /**
     * @phpstan-var html_factory_instances
     */
    protected array $instances = [];

    private readonly Doctype $doctype;

    /**
     * TagLocator constructor.
     *
     * `$services` maps a service name to a zero-arg Closure that returns the
     * helper instance.
     *
     * @phpstan-param html_factory_services $services
     */
    public function __construct(
        private readonly EscaperInterface $escaper,
        array $services = [],
        private readonly ?ResponseInterface $response = null,
        private readonly ?UrlInterface $url = null,
    ) {
        $this->doctype   = new Doctype();
        $this->factories = $this->getDefaultServices();

        foreach ($services as $name => $definition) {
            self::weakCallMethod($this, 'set', [$name, $definition]);
        }
    }

    /**
     * Magic call to make the helper objects available as methods.
     *
     * @phpstan-param array<int, mixed> $arguments
     *
     * @throws \Phalcon\Html\Exception
     */
    public function __call(string $name, array $arguments): mixed
    {
        $helper    = $this->getInstance($name);
        $invokable = [$helper, '__invoke'];

        return self::weakCallArray($invokable, $arguments);
    }

    /**
     * Returns the helper for a name. The first call creates the object, and
     * the next calls return the same object.
     *
     * @throws \Phalcon\Html\Exception
     *
     * @phpstan-return ($name is 'doctype' ? Doctype : object)
     */
    public function getInstance(string $name): object
    {
        if (!isset($this->factories[$name])) {
            throw new ServiceNotRegistered($name);
        }

        if (!isset($this->instances[$name])) {
            $this->instances[$name] = ($this->factories[$name])();
        }

        return $this->instances[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    /**
     * Register a helper via a zero-argument Closure. The Closure is invoked on
     * the first matching `getInstance()` call and its return value is cached.
     * Passing a new definition clears any cached instance so the next call to
     * `getInstance()` rebuilds it.
     */
    public function set(string $name, Closure $definition): void
    {
        $this->factories[$name] = $definition;
        unset($this->instances[$name]);
    }

    /**
     * Default service recipes. Every entry is a callable that returns a
     * fully-constructed helper instance. Services are built lazily and cached.
     *
     * @phpstan-return html_factory_services
     */
    protected function getDefaultServices(): array
    {
        $escaper  = $this->escaper;
        $response = $this->response;
        $url      = $this->url;

        return [
            'a'                  => fn () => new Anchor($escaper, $this->getInstance('doctype')),
            'aRaw'               => fn () => new Anchor($escaper, $this->getInstance('doctype'), true),
            'base'               => fn () => new Base($escaper, $this->getInstance('doctype')),
            'body'               => fn () => new Body($escaper, $this->getInstance('doctype')),
            'breadcrumbs'        => fn () => new Breadcrumbs($escaper, $url),
            'button'             => fn () => new Button($escaper, $this->getInstance('doctype')),
            'buttonRaw'          => fn () => new Button($escaper, $this->getInstance('doctype'), true),
            'close'              => fn () => new Close($escaper, $this->getInstance('doctype')),
            'doctype'            => fn () => $this->doctype,
            'element'            => fn () => new Element($escaper, $this->getInstance('doctype')),
            'elementRaw'         => fn () => new Element($escaper, $this->getInstance('doctype'), true),
            'form'               => fn () => new Form($escaper, $this->getInstance('doctype')),
            'friendlyTitle'      => fn () => new FriendlyTitle($escaper),
            'img'                => fn () => new Img($escaper, $this->getInstance('doctype')),
            'inputCheckbox'      => fn () => new Checkbox($escaper, $this->getInstance('doctype')),
            'inputCheckboxGroup' => fn () => new CheckboxGroup($escaper, $this->getInstance('doctype')),
            'inputColor'         => fn () => new Generic($escaper, $this->getInstance('doctype'), 'color'),
            'inputDate'          => fn () => new Generic($escaper, $this->getInstance('doctype'), 'date'),
            'inputDateTime'      => fn () => new Generic($escaper, $this->getInstance('doctype'), 'datetime'),
            'inputDateTimeLocal' => fn () => new Generic($escaper, $this->getInstance('doctype'), 'datetime-local'),
            'inputEmail'         => fn () => new Generic($escaper, $this->getInstance('doctype'), 'email'),
            'inputFile'          => fn () => new Generic($escaper, $this->getInstance('doctype'), 'file'),
            'inputHidden'        => fn () => new Generic($escaper, $this->getInstance('doctype'), 'hidden'),
            'inputImage'         => fn () => new Generic($escaper, $this->getInstance('doctype'), 'image'),
            'inputInput'         => fn () => new Generic($escaper, $this->getInstance('doctype')),
            'inputMonth'         => fn () => new Generic($escaper, $this->getInstance('doctype'), 'month'),
            'inputNumeric'       => fn () => new Generic($escaper, $this->getInstance('doctype'), 'number'),
            'inputPassword'      => fn () => new Generic($escaper, $this->getInstance('doctype'), 'password'),
            'inputRadio'         => fn () => new Radio($escaper, $this->getInstance('doctype')),
            'inputRadioGroup'    => fn () => new RadioGroup($escaper, $this->getInstance('doctype')),
            'inputRange'         => fn () => new Generic($escaper, $this->getInstance('doctype'), 'range'),
            'inputSearch'        => fn () => new Generic($escaper, $this->getInstance('doctype'), 'search'),
            'inputSelect'        => fn () => new Select($escaper, $this->getInstance('doctype')),
            'inputSubmit'        => fn () => new Generic($escaper, $this->getInstance('doctype'), 'submit'),
            'inputTel'           => fn () => new Generic($escaper, $this->getInstance('doctype'), 'tel'),
            'inputText'          => fn () => new Generic($escaper, $this->getInstance('doctype'), 'text'),
            'inputTextarea'      => fn () => new Textarea($escaper, $this->getInstance('doctype')),
            'inputTime'          => fn () => new Generic($escaper, $this->getInstance('doctype'), 'time'),
            'inputUrl'           => fn () => new Generic($escaper, $this->getInstance('doctype'), 'url'),
            'inputWeek'          => fn () => new Generic($escaper, $this->getInstance('doctype'), 'week'),
            'label'              => fn () => new Label($escaper, $this->getInstance('doctype')),
            'labelRaw'           => fn () => new Label($escaper, $this->getInstance('doctype'), true),
            'link'               => fn () => new Link($escaper, $this->getInstance('doctype')),
            'meta'               => fn () => new Meta($escaper, $this->getInstance('doctype')),
            'ol'                 => fn () => new Ol($escaper, $this->getInstance('doctype')),
            'olRaw'              => fn () => new Ol($escaper, $this->getInstance('doctype'), true),
            'preload'            => fn () => new Preload($escaper, $response),
            'script'             => fn () => new Script($escaper, $this->getInstance('doctype')),
            'style'              => fn () => new Style($escaper, $this->getInstance('doctype')),
            'tag'                => fn () => new Tag($escaper, $this->getInstance('doctype')),
            'title'              => fn () => new Title($escaper, $this->getInstance('doctype')),
            'ul'                 => fn () => new Ul($escaper, $this->getInstance('doctype')),
            'ulRaw'              => fn () => new Ul($escaper, $this->getInstance('doctype'), true),
            'voidTag'            => fn () => new VoidTag($escaper, $this->getInstance('doctype')),
        ];
    }
}
