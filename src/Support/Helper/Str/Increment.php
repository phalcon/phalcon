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
 * Adds a number to the end of a string or increments that number if it
 * is already defined
 */
class Increment
{
    /**
     * @phpstan-param non-empty-string $separator
     */
    public function __invoke(
        string $text,
        string $separator = '_'
    ): string {
        $parts  = explode($separator, $text);
        $number = 1;
        $last   = end($parts);

        // Only the last part can be the number
        if (count($parts) > 1 && ('' === $last || ctype_digit($last))) {
            $number = (int)array_pop($parts) + 1;
        }

        return implode($separator, $parts) . $separator . $number;
    }
}
