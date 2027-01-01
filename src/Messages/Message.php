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

namespace Phalcon\Messages;

use JsonSerializable;
use Phalcon\Contracts\Messages\MessagesTypes;

use function get_debug_type;
use function is_array;
use function is_object;

/**
 * Class Message
 *
 * Stores a message from various components
 *
 * @phpstan-import-type messages_message from MessagesTypes
 * @phpstan-import-type messages_metadata from MessagesTypes
 */
class Message implements MessageInterface, JsonSerializable
{
    /**
     * Phalcon\Messages\Message constructor
     *
     * @param messages_metadata $metaData
     */
    public function __construct(
        protected string $message,
        protected string $field = "",
        protected string $type = "",
        protected int $code = 0,
        protected array $metaData = []
    ) {
    }

    /**
     * Magic __toString method returns verbose message
     */
    public function __toString(): string
    {
        return $this->message;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * @return messages_metadata
     */
    public function getMetaData(): array
    {
        return $this->metaData;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Serializes the object for json_encode. An object in the metadata, such
     * as a model, gives only the name of its class.
     *
     * @return messages_message
     */
    public function jsonSerialize(): array
    {
        return [
            "field"    => $this->field,
            "message"  => $this->message,
            "type"     => $this->type,
            "code"     => $this->code,
            "metaData" => $this->replaceObjects($this->metaData),
        ];
    }

    /**
     * Sets code for the message
     */
    public function setCode(int $code): MessageInterface
    {
        $this->code = $code;

        return $this;
    }

    /**
     * Sets field name related to message
     */
    public function setField(string $field): MessageInterface
    {
        $this->field = $field;

        return $this;
    }

    /**
     * Sets verbose message
     */
    public function setMessage(string $message): MessageInterface
    {
        $this->message = $message;

        return $this;
    }

    /**
     * Sets message metadata
     *
     * @param messages_metadata $metaData
     */
    public function setMetaData(array $metaData): MessageInterface
    {
        $this->metaData = $metaData;

        return $this;
    }

    /**
     * Sets message type
     */
    public function setType(string $type): MessageInterface
    {
        $this->type = $type;

        return $this;
    }

    /**
     * Replaces each object with the name of its class
     *
     * @param messages_metadata $metaData
     *
     * @return messages_metadata
     */
    private function replaceObjects(array $metaData): array
    {
        // The metadata can have values of each type.
        // @mago-expect analysis:mixed-assignment
        foreach ($metaData as $key => $value) {
            if (is_object($value)) {
                $metaData[$key] = get_debug_type($value);
            } elseif (is_array($value)) {
                $metaData[$key] = $this->replaceObjects($value);
            }
        }

        return $metaData;
    }
}
