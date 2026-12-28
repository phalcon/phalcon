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

namespace Phalcon\Storage\Serializer;

use Phalcon\Traits\Php\IgbinaryTrait;

use function restore_error_handler;
use function set_error_handler;

use const E_WARNING;

class Igbinary extends AbstractSerializer
{
    use IgbinaryTrait;

    /**
     * Serializes data
     */
    public function serialize(): mixed
    {
        if (true !== $this->isSerializable($this->data)) {
            return $this->data;
        }

        $result = $this->doSerialize($this->data);

        if (null === $result) {
            $this->isSuccess = false;
            $result          = "";
        } else {
            $this->isSuccess = true;
        }

        return $result;
    }

    /**
     * Unserializes data
     */
    public function unserialize(mixed $data): void
    {
        if (true !== $this->isSerializable($data)) {
            $this->data = $data;
        } else {
            $warning = false;
            set_error_handler(
                function () use (&$warning): bool {
                    $warning = true;

                    return true;
                },
                E_WARNING
            );

            try {
                /** @var string $data */
                $result = $this->doUnserialize($data);
            } finally {
                restore_error_handler();
            }

            if (true === $warning || false === $result) {
                $this->isSuccess = false;
                $result          = "";
            } else {
                $this->isSuccess = true;
            }

            $this->data = $result;
        }
    }

    /**
     * Serialize
     */
    protected function doSerialize(mixed $value): string | null
    {
        return $this->phpIgbinarySerialize($value);
    }

    /**
     * Unserialize
     *
     * @param string $value
     *
     * @return false|mixed
     */
    protected function doUnserialize($value)
    {
        return $this->phpIgbinaryUnserialize($value);
    }
}
