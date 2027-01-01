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

namespace Phalcon\Filter\Validation\Validator;

use Phalcon\Contracts\Filter\FilterTypes;
use Phalcon\Filter\Validation;
use Phalcon\Filter\Validation\AbstractValidator;
use Phalcon\Support\Traits\WeakTypesTrait;

use function preg_match;

/**
 * Check for alphabetic character(s)
 *
 * ```php
 * use Phalcon\Filter\Validation;
 * use Phalcon\Filter\Validation\Validator\Alpha as AlphaValidator;
 *
 * $validator = new Validation();
 *
 * $validator->add(
 *     "username",
 *     new AlphaValidator(
 *         [
 *             "message" => ":field must contain only letters",
 *         ]
 *     )
 * );
 *
 * $validator->add(
 *     [
 *         "username",
 *         "name",
 *     ],
 *     new AlphaValidator(
 *         [
 *             "message" => [
 *                 "username" => "username must contain only letters",
 *                 "name"     => "name must contain only letters",
 *             ],
 *         ]
 *     )
 * );
 * ```
 *
 * @phpstan-import-type filter_validator_options from FilterTypes
 */
class Alpha extends AbstractValidator
{
    use WeakTypesTrait;

    protected $template = "Field :field must contain only letters";

    /**
     * Constructor
     *
     * @phpstan-param filter_validator_options $options
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);
    }

    /**
     * Executes the validation
     */
    public function validate(Validation $validation, mixed $field): bool
    {
        /**
         * Validation iterates its validators by field name, so the field is
         * a string here. The parameter is mixed to match the untyped Zephir
         * signature.
         *
         * @var string $field
         */
        $value = self::weakCallMethod($validation, 'getValue', [$field]);
        if ($this->allowEmpty($field, $value)) {
            return true;
        }

        if ($this->rejectNonStringable($validation, $field, $value)) {
            return false;
        }

        /**
         * preg_match on an empty string finds no non-alpha chars and would
         * pass, which is wrong when allowEmpty is explicitly set to false.
         * When allowEmpty is not set we preserve the previous behavior.
         */
        if ((string)$value === "" && $this->getOption("allowEmpty") === false) {
            $validation->appendMessage(
                $this->messageFactory($validation, $field)
            );

            return false;
        }

        // The result is `false` if the value is not correct UTF-8
        if (0 !== preg_match("/[^[:alpha:]]/imu", (string)$value)) {
            $validation->appendMessage(
                $this->messageFactory($validation, $field)
            );

            return false;
        }

        return true;
    }
}
