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

namespace Phalcon\Html\Helper\Input;

use Phalcon\Contracts\Html\HtmlTypes;

use function array_intersect_key;
use function array_merge;
use function is_numeric;
use function is_string;
use function str_contains;
use function strtolower;

/**
 * Shared base for inputs that can be checked: `<input type="checkbox">` and
 * `<input type="radio">`. Holds the optional surrounding `<label>` markup,
 * the hidden input that a checkbox renders for `unchecked`, and the rule that
 * decides whether the rendered tag carries `checked="checked"`.
 *
 * The match between `checked` and `value` is loose (`==`) by default so that
 * mixed int/string form input round-trips correctly (e.g. `value=0` against
 * `checked="0"`). Strict (`===`) matching is available via `strict(true)`.
 *
 * @phpstan-import-type html_attributes from HtmlTypes
 * @phpstan-import-type html_checked_label from HtmlTypes
 */
abstract class AbstractChecked extends AbstractInput
{
    /**
     * @phpstan-var html_checked_label
     */
    protected array $label = [
        'start' => '',
        'text'  => '',
        'end'   => '',
    ];

    protected bool $strict = false;

    /**
     * Returns the HTML for the input, optionally surrounded by the label
     * fragment configured via `label()`. A checkbox with an `unchecked`
     * attribute is preceded by its hidden input, unless it has an array name.
     */
    public function __toString()
    {
        $this->processChecked();

        $unchecked   = $this->processUnchecked();
        $element     = parent::__toString();
        $label       = $this->label;
        $this->label = [
            'start' => '',
            'text'  => '',
            'end'   => '',
        ];

        return $unchecked
            . $label['start']
            . $element
            . $label['text']
            . $label['end'];
    }

    /**
     * Attaches a wrapping `<label>` to the element. The supplied attributes
     * are merged with a default `for` pointing at the input's `id`. A `text`
     * pseudo-attribute, if present, becomes the label text and is stripped
     * from the rendered attributes.
     *
     * @phpstan-param html_attributes $attributes
     */
    public function label(array $attributes = []): static
    {
        $text = $this->escaper->html((string) ($attributes['text'] ?? ''));
        unset($attributes['text']);

        $attributes = array_merge(
            [
                'for' => $this->attributes['id'],
            ],
            $attributes
        );

        $this->label = [
            'start' => $this->renderTag('label', $attributes),
            'text'  => $text,
            'end'   => '</label>',
        ];

        return $this;
    }

    /**
     * Toggles strict (`===`) comparison between the `checked` attribute and
     * the `value` attribute when deciding whether to render the input as
     * checked. Defaults to loose (`==`), which matches typical form-input
     * round-tripping where types may differ between the source data and the
     * value rendered into the markup.
     */
    public function strict(bool $flag = true): static
    {
        $this->strict = $flag;

        return $this;
    }

    /**
     * Decides whether the rendered tag carries `checked="checked"`. Two
     * paths qualify as checked: an unconditional opt-in via
     * `["checked" => "checked"]` (case-insensitive) or `["checked" => true]`,
     * and a value-match path where the supplied `checked` attribute equals
     * the input's `value` (`==` by default, `===` under `strict(true)`).
     */
    protected function processChecked(): void
    {
        $attributes = $this->attributes;
        $checked    = $attributes['checked'] ?? null;

        unset($attributes['checked']);

        if (null !== $checked) {
            $matched = false;

            if ($checked === true) {
                $matched = true;
            } elseif (is_string($checked) && strtolower($checked) === 'checked') {
                $matched = true;
            } else {
                $value = $attributes['value'] ?? null;

                if ($this->strict) {
                    $matched = $checked === $value;
                } else {
                    $matched = $checked == $value;
                }
            }

            if ($matched) {
                $attributes['checked'] = 'checked';
            }
        }

        $this->attributes = $attributes;
    }

    /**
     * Returns the markup for the optional hidden companion input that lets
     * a checkbox submit a value when unchecked.
     * It follows the `disabled` and `form` attributes of the checkbox.
     *
     * The value of `unchecked` must be a string or a number: `false` gives no
     * hidden input, and `true` gives a hidden input with no value.
     *
     * An array name (`emails[]`) has no hidden input, because each one would
     * add an item to the submitted array.
     */
    protected function processUnchecked(): string
    {
        $attributes = $this->attributes;
        $unchecked  = $attributes['unchecked'] ?? '';
        $hidden     = '';
        $isArray    = str_contains((string) ($attributes['name'] ?? ''), '[]');
        unset($attributes['unchecked']);

        /**
         * `0` and `"0"` are valid values for an unchecked input
         */
        if (!$isArray && (!empty($unchecked) || is_numeric($unchecked))) {
            $this->attributes = array_merge(
                [
                    'type'  => 'hidden',
                    'name'  => $attributes['name'],
                    'value' => $unchecked,
                ],
                array_intersect_key(
                    $attributes,
                    [
                        'disabled' => true,
                        'form'     => true,
                    ]
                )
            );

            $hidden = parent::__toString();
        }

        $this->attributes = $attributes;

        return $hidden;
    }
}
