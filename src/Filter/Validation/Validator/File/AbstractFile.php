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

namespace Phalcon\Filter\Validation\Validator\File;

use Phalcon\Contracts\Filter\FilterTypes;
use Phalcon\Filter\Validation;
use Phalcon\Filter\Validation\AbstractValidator;
use Phalcon\Messages\Message;
use Phalcon\Support\Traits\WeakTypesTrait;

use function array_keys;
use function explode;
use function floatval;
use function get_class;
use function getimagesize;
use function implode;
use function is_array;
use function is_uploaded_file;
use function pow;
use function preg_match;

use const UPLOAD_ERR_INI_SIZE;
use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

/**
 * Checks if a value has a correct file
 *
 * ```php
 * use Phalcon\Filter\Validation;
 * use Phalcon\Filter\Validation\Validator\File\Size;
 *
 * $validator = new Validation();
 *
 * $validator->add(
 *     "file",
 *     new Size(
 *         [
 *             "maxSize"              => "2M",
 *             "messageSize"          => ":field exceeds the max file size (:size)",
 *         ]
 *     )
 * );
 *
 * $validator->add(
 *     [
 *         "file",
 *         "anotherFile",
 *     ],
 *     new FileValidator(
 *         [
 *             "maxSize" => [
 *                 "file"        => "2M",
 *                 "anotherFile" => "4M",
 *             ],
 *             "messageSize" => [
 *                 "file"        => "file exceeds the max file size 2M",
 *                 "anotherFile" => "anotherFile exceeds the max file size 4M",
 *             ],
 *         ]
 *     )
 * );
 * ```
 *
 * @phpstan-import-type filter_uploaded_file from FilterTypes
 */
abstract class AbstractFile extends AbstractValidator
{
    use WeakTypesTrait;

    /**
     * Empty is empty
     */
    protected string $messageFileEmpty = "Field :field must not be empty";

    /**
     * File exceeds the file size set in PHP configuration
     */
    protected string $messageIniSize = "File :field exceeds the maximum file size";

    /**
     * File is not valid
     */
    protected string $messageValid = "Field :field is not valid";

    /**
     * Check upload
     *
     * @throws Validation\Exception
     */
    public function checkUpload(Validation $validation, string $field): bool
    {
        return $this->checkUploadMaxSize($validation, $field) &&
            $this->checkUploadIsEmpty($validation, $field) &&
            $this->checkUploadIsValid($validation, $field);
    }

    /**
     * Check if upload is empty
     *
     * @throws Validation\Exception
     */
    public function checkUploadIsEmpty(
        Validation $validation,
        string $field
    ): bool {
        /** @phpstan-var array{error?: int, tmp_name?: string}|null $value */
        $value = $validation->getValue($field);

        if (
            !is_array($value) ||
            !isset($value["error"]) ||
            !isset($value["tmp_name"]) ||
            $value["error"] !== UPLOAD_ERR_OK ||
            true !== $this->checkIsUploadedFile($value["tmp_name"])
        ) {
            $label        = $this->prepareLabel($validation, $field);
            $replacePairs = [
                ":field" => $label,
            ];

            $validation->appendMessage(
                new Message(
                    strtr($this->getMessageFileEmpty(), $replacePairs),
                    $field,
                    get_class($this),
                    $this->prepareCode($field)
                )
            );

            return false;
        }

        return true;
    }

    /**
     * Check if upload is valid
     *
     * @throws Validation\Exception
     */
    public function checkUploadIsValid(
        Validation $validation,
        string $field
    ): bool {
        $value = $validation->getValue($field);

        if (
            !is_array($value) ||
            !isset($value["name"]) ||
            !isset($value["type"]) ||
            !isset($value["size"])
        ) {
            $this->appendMessageValid($validation, $field);

            return false;
        }

        return true;
    }

    /**
     * Check if uploaded file is larger than PHP allowed size
     *
     * @throws Validation\Exception
     */
    public function checkUploadMaxSize(
        Validation $validation,
        string $field
    ): bool {
        $value  = $validation->getValue($field);
        $server = $_SERVER;
        $post   = $_POST;
        $files  = $_FILES;
        $method = $server["REQUEST_METHOD"] ?? "GET";
        /**
         * PHP fills `CONTENT_LENGTH` from the request header, so it is a
         * numeric string when it is present.
         *
         * @phpstan-var int|string $length
         */
        $length = $server["CONTENT_LENGTH"] ?? 0;

        // Upload is larger than PHP allowed size (post_max_size or upload_max_filesize)
        if (
            "POST" === $method &&
            empty($post) &&
            empty($files) &&
            (int)$length > 0 ||
            is_array($value) &&
            isset($value["error"]) &&
            $value["error"] === UPLOAD_ERR_INI_SIZE
        ) {
            $label        = $this->prepareLabel($validation, $field);
            $replacePairs = [
                ":field" => $label,
            ];

            $validation->appendMessage(
                new Message(
                    strtr($this->getMessageIniSize(), $replacePairs),
                    $field,
                    get_class($this),
                    $this->prepareCode($field)
                )
            );

            return false;
        }

        return true;
    }

    /**
     * Convert a string like "2.5MB" in bytes. The unit is case-insensitive.
     */
    public function getFileSizeInBytes(string $size): float
    {
        $byteUnits = [
            "B"  => 0,
            "K"  => 10,
            "M"  => 20,
            "G"  => 30,
            "T"  => 40,
            "KB" => 10,
            "MB" => 20,
            "GB" => 30,
            "TB" => 40,
        ];
        $unit      = "B";
        $matches   = [];

        preg_match(
            "/^([0-9]+(?:\\.[0-9]+)?)("
            . implode("|", array_keys($byteUnits))
            . ")?/Di",
            $size,
            $matches
        );

        if (isset($matches[2])) {
            $unit = strtoupper($matches[2]);
        }

        return floatval($matches[1] ?? 0) * pow(2, $byteUnits[$unit]);
    }

    /**
     * Empty is empty
     */
    public function getMessageFileEmpty(): string
    {
        return $this->messageFileEmpty;
    }

    /**
     * File exceeds the file size set in PHP configuration
     */
    public function getMessageIniSize(): string
    {
        return $this->messageIniSize;
    }

    /**
     * File is not valid
     */
    public function getMessageValid(): string
    {
        return $this->messageValid;
    }

    /**
     * Check on empty
     *
     * @throws Validation\Exception
     */
    public function isAllowEmpty(Validation $validation, string $field): bool
    {
        $value = $validation->getValue($field);

        return empty($value) ||
            is_array($value) &&
            isset($value["error"]) &&
            $value["error"] === UPLOAD_ERR_NO_FILE;
    }

    /**
     * Empty is empty
     */
    public function setMessageFileEmpty(string $message): void
    {
        $this->messageFileEmpty = $message;
    }

    /**
     * File exceeds the file size set in PHP configuration
     */
    public function setMessageIniSize(string $message): void
    {
        $this->messageIniSize = $message;
    }

    /**
     * File is not valid
     */
    public function setMessageValid(string $message): void
    {
        $this->messageValid = $message;
    }

    /**
     * Appends the "file is not valid" message for the field
     */
    protected function appendMessageValid(
        Validation $validation,
        string $field
    ): void {
        $label        = $this->prepareLabel($validation, $field);
        $replacePairs = [
            ":field" => $label,
        ];

        $validation->appendMessage(
            new Message(
                strtr($this->getMessageValid(), $replacePairs),
                $field,
                get_class($this),
                $this->prepareCode($field)
            )
        );
    }

    /**
     * Checks if a file has been uploaded; Internal check that can be
     * overridden in a subclass if you do not want to check uploaded files
     */
    protected function checkIsUploadedFile(string $name): bool
    {
        return is_uploaded_file($name);
    }

    /**
     * Returns the option value ("WIDTHxHEIGHT") of the field, the width and
     * the height
     *
     * @param int|string $field
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function getDimensionsOption(mixed $field, string $name): array
    {
        $option = $this->getOption($name);

        if (is_array($option)) {
            $option = $option[$field];
        }

        /** @phpstan-var string $option */
        $parts = explode("x", $option);

        return [$option, $parts[0], $parts[1]];
    }

    /**
     * Returns the size of the uploaded image, or false if the upload is not
     * valid or the file is not an image. If the file is not an image, appends
     * the "file is not valid" message.
     *
     * @return array{0: int, 1: int}|false
     */
    protected function getUploadedImageSize(
        Validation $validation,
        mixed $field
    ): array | false {
        if (false === self::weakCallMethod($this, 'checkUpload', [$validation, $field])) {
            return false;
        }

        /**
         * `checkUpload()` rejects anything that is not a usable uploaded
         * file, so the value is a $_FILES entry from here on.
         *
         * @var filter_uploaded_file $value
         */
        $value = self::weakCallMethod($validation, 'getValue', [$field]);
        $size  = getimagesize($value["tmp_name"]);

        // The file cannot be read as an image
        if (false === $size) {
            self::weakCallMethod($this, 'appendMessageValid', [$validation, $field]);
        }

        return $size;
    }
}
