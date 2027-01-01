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

namespace Phalcon\Translate\Interpolator;

use Phalcon\Contracts\Translate\Interpolator;
use Phalcon\Contracts\Translate\TranslateTypes;
use Phalcon\Traits\Support\Helper\Str\InterpolateTrait;

/**
 * Class AssociativeArray
 *
 * @phpstan-import-type translate_placeholders from TranslateTypes
 */
class AssociativeArray implements Interpolator
{
    use InterpolateTrait;

    /**
     * Replaces placeholders by the values passed
     *
     * @phpstan-param translate_placeholders $placeholders
     */
    public function replacePlaceholders(
        string $translation,
        array $placeholders = []
    ): string {
        /**
         * The trait has the type `string[]`. strtr() changes each value to a
         * string.
         *
         * @var array<string> $placeholders
         */
        return $this->toInterpolate($translation, $placeholders);
    }
}
