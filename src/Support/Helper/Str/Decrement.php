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

namespace Phalcon\Support\Helper\Str;

use function array_pop;
use function count;
use function ctype_digit;
use function end;
use function explode;
use function implode;

/**
 * Removes a number from the end of a string or decrements that number if it
 * is already defined
 */
class Decrement
{
    /**
     * @phpstan-param non-empty-string $separator
     */
    public function __invoke(
        string $text,
        string $separator = '_'
    ): string {
        $parts = explode($separator, $text);
        $last  = end($parts);

        // Only the last part can be the number
        if (count($parts) < 2 || ('' !== $last && !ctype_digit($last))) {
            return $text;
        }

        $number = (int)array_pop($parts) - 1;
        $result = implode($separator, $parts);

        return $number > 0 ? $result . $separator . $number : $result;
    }
}
