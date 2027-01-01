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

use function preg_match;
use function vsprintf;

/**
 * @phpstan-import-type translate_placeholders from TranslateTypes
 */
class IndexedArray implements Interpolator
{
    /**
     * Finds a format specifier with a width of more than three digits, or with
     * a width that comes from a value (`*`). It skips each other specifier as
     * a whole: argument number, flags, width, precision and type.
     */
    private const LARGE_WIDTH = '/%(?:\d+\$)?+(?:[-+ 0]|\'.)*+'
        . '(?:\*|\d{4}|\d*+(?:\.(?:\*(?:\d+\$)?+|\d*+))?+l?+.(*SKIP)(*FAIL))/s';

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
         * vsprintf() fills the text with spaces to the width. A large width in
         * a short key would use all the memory (CWE-134).
         */
        if (!empty($placeholders) && preg_match(self::LARGE_WIDTH, $translation) === 0) {
            /**
             * vsprintf() treats the translation as a format string. When the
             * translation is a fallback (e.g. a missing, possibly
             * request-derived key) its format specifiers may not match the
             * given arguments, which would raise a ValueError. Return the
             * translation unchanged in that case so a crafted key cannot turn
             * into a format-string error / DoS (CWE-134).
             */
            try {
                return vsprintf($translation, $placeholders);
                // vsprintf() has no other way to report a format that does not match.
                // @mago-expect analysis:avoid-catching-error
            } catch (\ValueError $e) {
                return $translation;
            }
        }

        return $translation;
    }
}
