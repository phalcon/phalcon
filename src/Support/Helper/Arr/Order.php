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

namespace Phalcon\Support\Helper\Arr;

use Phalcon\Support\Traits\WeakTypesTrait;

use function array_keys;
use function is_object;

use const SORT_REGULAR;

/**
 * Sorts a collection of arrays or objects by an attribute of the object. It
 * supports ascending/descending sorts but also flags that are identical to
 * the ones used by `asort` and `arsort`. Items with an equal attribute stay in
 * the order of the collection. A null attribute is sorted as an empty string
 */
class Order
{
    use WeakTypesTrait;

    public const ORDER_ASC  = 1;

    public const ORDER_DESC = 2;

    /**
     * @param array<array-key, mixed> $collection
     *
     * @return array<array-key, mixed>
     */
    public function __invoke(
        array $collection,
        mixed $attribute,
        int $order = self::ORDER_ASC,
        int $flags = SORT_REGULAR
    ): array {
        /**
         * As in cphalcon: the attribute is given to the string parameter of
         * the checks in weak mode. A null attribute is an empty string
         * (cphalcon also gives a deprecation for it)
         */
        $attribute ??= '';
        $values      = [];
        foreach ($collection as $index => $item) {
            /** @var array<array-key, mixed> $values */
            $values = self::weakCallMethod($this, 'checkObject', [$values, $attribute, $item, $index]);
            /** @var array<array-key, mixed> $values */
            $values = self::weakCallMethod($this, 'checkNonObject', [$values, $attribute, $item, $index]);
        }

        $method = (self::ORDER_ASC === $order) ? 'asort' : 'arsort';
        $method($values, $flags);

        $sorted = [];
        foreach (array_keys($values) as $index) {
            $sorted[] = $collection[$index];
        }

        return $sorted;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function checkNonObject(
        array $values,
        string $attribute,
        mixed $item,
        int | string $index
    ): array {
        if (!is_object($item)) {
            /**
             * As in cphalcon: an item that is not an array gives the warning
             * or the error of PHP for the offset access
             *
             * @var array<array-key, mixed> $item
             */
            $value          = $item[$attribute];
            $values[$index] = $value ?? '';
        }

        return $values;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function checkObject(
        array $values,
        string $attribute,
        mixed $item,
        int | string $index
    ): array {
        if (is_object($item)) {
            $value          = $item->$attribute;
            $values[$index] = $value ?? '';
        }

        return $values;
    }
}
