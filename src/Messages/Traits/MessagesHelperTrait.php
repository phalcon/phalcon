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

namespace Phalcon\Messages\Traits;

use Phalcon\Contracts\Messages\MessagesTypes;
use Phalcon\Messages\Exceptions\MessageNotObject;
use Phalcon\Messages\MessageInterface;

/**
 * Trait MessagesHelperTrait
 *
 * @phpstan-import-type messages_list from MessagesTypes
 */
trait MessagesHelperTrait
{
    /**
     * @var messages_list
     */
    protected array $messages = [];

    protected int $position = 0;

    /**
     * Returns the number of messages in the list
     */
    public function count(): int
    {
        return count($this->messages);
    }

    /**
     * Returns the current message in the iterator
     */
    public function current(): MessageInterface
    {
        return $this->messages[$this->position];
    }

    /**
     * Returns the current position/key in the iterator
     */
    public function key(): int
    {
        return $this->position;
    }

    /**
     * Moves the internal iteration pointer to the next position
     */
    public function next(): void
    {
        $this->position++;
    }

    /**
     * Checks if an index exists
     *
     *```php
     * var_dump(
     *     isset($message["database"])
     * );
     *```
     */
    public function offsetExists(mixed $offset): bool
    {
        /** @var array-key $offset */
        return isset($this->messages[$offset]);
    }

    /**
     * Gets an attribute a message using the array syntax
     *
     *```php
     * print_r(
     *     $messages[0]
     * );
     *```
     */
    public function offsetGet(mixed $offset): mixed
    {
        /** @var array-key $offset */
        return $this->messages[$offset] ?? null;
    }

    /**
     * Sets an attribute using the array-syntax
     *
     *```php
     * $messages[0] = new \Phalcon\Messages\Message("This is a message");
     *```
     *
     * @throws MessageNotObject
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (!($value instanceof MessageInterface)) {
            throw new MessageNotObject();
        }

        if ($offset === null) {
            $this->messages[] = $value;
        } else {
            /** @var array-key $offset */
            $this->messages[$offset] = $value;
        }
    }

    /**
     * Removes a message from the list
     *
     *```php
     * unset($message["database"]);
     *```
     */
    public function offsetUnset(mixed $offset): void
    {
        /** @var int|string $offset */
        if (isset($this->messages[$offset])) {
            unset($this->messages[$offset]);

            /**
             * The number keys start again from 0, the text keys stay
             */
            $this->messages = array_merge($this->messages);
        }
    }

    /**
     * Rewinds the internal iterator
     */
    public function rewind(): void
    {
        $this->position = 0;
    }

    /**
     * Check if the current message in the iterator is valid
     */
    public function valid(): bool
    {
        return isset($this->messages[$this->position]);
    }
}
