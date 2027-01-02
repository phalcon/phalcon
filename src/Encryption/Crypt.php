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

namespace Phalcon\Encryption;

use Phalcon\Contracts\Encryption\EncryptionTypes;
use Phalcon\Encryption\Crypt\CryptInterface;
use Phalcon\Encryption\Crypt\Exception\DecryptionFailed;
use Phalcon\Encryption\Crypt\Exception\EmptyDecryptionKey;
use Phalcon\Encryption\Crypt\Exception\EmptyEncryptionKey;
use Phalcon\Encryption\Crypt\Exception\EncryptionFailed;
use Phalcon\Encryption\Crypt\Exception\Exception;
use Phalcon\Encryption\Crypt\Exception\InvalidAuthTagLength;
use Phalcon\Encryption\Crypt\Exception\InvalidDecryptLength;
use Phalcon\Encryption\Crypt\Exception\InvalidPaddingSize;
use Phalcon\Encryption\Crypt\Exception\IvLengthCalculationFailed;
use Phalcon\Encryption\Crypt\Exception\Mismatch;
use Phalcon\Encryption\Crypt\Exception\MissingAuthData;
use Phalcon\Encryption\Crypt\Exception\MissingOpensslExtension;
use Phalcon\Encryption\Crypt\Exception\RandomBytesGenerationFailed;
use Phalcon\Encryption\Crypt\Exception\UnsupportedAlgorithm;
use Phalcon\Encryption\Crypt\PadFactory;
use Phalcon\Traits\Php\Base64Trait;
use Phalcon\Traits\Php\HashTrait;
use Phalcon\Traits\Php\InfoTrait;
use Phalcon\Traits\Php\OpensslTrait;
use Throwable;

/**
 * Provides encryption capabilities to Phalcon applications.
 *
 * ```php
 * use Phalcon\Crypt;
 *
 * $crypt = new Crypt();
 *
 * $crypt->setCipher("aes-256-ctr");
 *
 * $key  =
 * "T4\xb1\x8d\xa9\x98\x05\\\x8c\xbe\x1d\x07&[\x99\x18\xa4~Lc1\xbeW\xb3";
 * $input = "The message to be encrypted";
 *
 * $encrypted = $crypt->encrypt($input, $key);
 *
 * echo $crypt->decrypt($encrypted, $key);
 * ```
 *
 * @phpstan-import-type encryption_cipher_list from EncryptionTypes
 * @phpstan-import-type encryption_hash_algorithms from EncryptionTypes
 * @phpstan-import-type encryption_hash_length_cache from EncryptionTypes
 */
class Crypt implements CryptInterface
{
    use Base64Trait;
    use HashTrait;
    use InfoTrait;
    use OpensslTrait;

    public const DEFAULT_ALGORITHM = "sha256";

    public const DEFAULT_CIPHER    = "aes-256-cfb";

    /**
     * Padding
     */
    public const PADDING_ANSI_X_923     = 1;

    public const PADDING_DEFAULT        = 0;

    public const PADDING_ISO_10126      = 3;

    public const PADDING_ISO_IEC_7816_4 = 4;

    public const PADDING_PKCS7          = 2;

    public const PADDING_SPACE          = 6;

    public const PADDING_ZERO           = 5;

    protected string $authData = "";

    protected string $authTag = "";

    protected int $authTagLength = 16;

    /**
     * Available cipher methods.
     *
     * @phpstan-var encryption_cipher_list
     */
    protected array $availableCiphers = [];

    protected string $cipher = self::DEFAULT_CIPHER;

    /**
     * The name of hashing algorithm.
     */
    protected string $hashAlgorithm = self::DEFAULT_ALGORITHM;

    /**
     * Memoized `strlen(hash($algo, "", true))` results, keyed by
     * algorithm name. The hash output length is deterministic for a
     * given algorithm, so this collapses the per-decrypt strlen+hash
     * call to a single hash lookup after warm-up.
     *
     * @phpstan-var encryption_hash_length_cache
     */
    protected array $hashLengthCache = [];

    /**
     * The cipher iv length.
     */
    protected int $ivLength = 16;

    protected string $key = "";

    protected int $padding = 0;

    protected PadFactory $padFactory;

    /**
     * Whether calculating message digest enabled or not.
     */
    protected bool $useSigning = true;

    /**
     * Crypt constructor.
     *
     * @throws Exception
     */
    public function __construct(
        string $cipher = self::DEFAULT_CIPHER,
        bool $useSigning = true,
        PadFactory | null $padFactory = null
    ) {
        if (null === $padFactory) {
            $padFactory = new PadFactory();
        }

        $this->padFactory    = $padFactory;
        $this->hashAlgorithm = self::DEFAULT_ALGORITHM;

        $this
            ->initializeAvailableCiphers()
            ->setCipher($cipher)
            ->useSigning($useSigning)
        ;
    }

    /**
     * Decrypts an encrypted text.
     *
     * ```php
     * $encrypted = $crypt->decrypt(
     *     $encrypted,
     *     "T4\xb1\x8d\xa9\x98\x05\\\x8c\xbe\x1d\x07&[\x99\x18\xa4~Lc1\xbeW\xb3"
     * );
     * ```
     *
     * @throws Exception
     * @throws InvalidDecryptLength
     * @throws Mismatch
     */
    public function decrypt(string $input, string | null $key = null): string
    {
        $decryptKey = $this->key;
        if (true !== empty($key)) {
            $decryptKey = $key;
        }

        if (true === empty($decryptKey)) {
            throw new EmptyDecryptionKey();
        }

        $cipher   = $this->cipher;
        $ivLength = $this->ivLength;

        $this->checkCipherHashIsAvailable($cipher, "cipher");

        if (true !== $this->isValidDecryptLength($input)) {
            throw new InvalidDecryptLength();
        }

        $mode      = $this->getMode();
        $blockSize = $this->getBlockSize($mode);
        $iv        = mb_substr($input, 0, $ivLength, "8bit");

        /**
         * Check if we have chosen signing and use the hash
         */
        $digest        = "";
        $hashAlgorithm = $this->getHashAlgorithm();
        if (true === $this->useSigning) {
            $hashLength = $this->hashLengthCache[$hashAlgorithm] ?? null;
            if (!$hashLength) {
                $hashLength                            = strlen($this->phpHash($hashAlgorithm, "", true));
                $this->hashLengthCache[$hashAlgorithm] = $hashLength;
            }

            $digest     = mb_substr($input, $ivLength, $hashLength, "8bit");
            $cipherText = mb_substr($input, $ivLength + $hashLength, null, "8bit");
        } else {
            $cipherText = mb_substr($input, $ivLength, null, "8bit");
        }

        if (true === $this->useSigning) {
            /**
             * Blind the CBC padding oracle (CWE-649): an OpenSSL padding
             * failure and an HMAC mismatch must be indistinguishable. Tolerate
             * a decrypt failure, always compute the HMAC (over the padded
             * plaintext, before unpadding) so the timing does not leak which
             * one happened, and report a single generic error. On a failure
             * the HMAC runs over a dummy of the ciphertext length, so the
             * amount of work is the same on both paths. hash_equals() keeps
             * the comparison constant-time.
             */
            try {
                $decrypted = $this->decryptGcmCcmAuth(
                    $mode,
                    $cipherText,
                    $decryptKey,
                    $iv
                );
            } catch (DecryptionFailed $e) {
                $decrypted = false;
            }

            if (
                true !== $this->phpHashEquals(
                    $this->phpHashHmac(
                        $hashAlgorithm,
                        false === $decrypted ? str_repeat(chr(0), strlen($cipherText)) : $decrypted,
                        $decryptKey,
                        true
                    ),
                    $digest
                ) || false === $decrypted
            ) {
                throw new Mismatch("Hash does not match.");
            }

            return $this->decryptGetUnpadded(
                $mode,
                $blockSize,
                $decrypted
            );
        }

        $decrypted = $this->decryptGcmCcmAuth(
            $mode,
            $cipherText,
            $decryptKey,
            $iv
        );

        return $this->decryptGetUnpadded(
            $mode,
            $blockSize,
            $decrypted
        );
    }

    /**
     * Decrypt a text that is coded as a base64 string.
     *
     * @throws Exception
     * @throws Mismatch
     */
    public function decryptBase64(
        string $input,
        ?string $key = null,
        bool $safe = false
    ): string {
        if ($safe) {
            return $this->decrypt($this->doDecodeUrl($input), $key);
        }

        return $this->decrypt(base64_decode($input), $key);
    }

    /**
     * Encrypts a text.
     *
     * ```php
     * $encrypted = $crypt->encrypt(
     *     "Top secret",
     *     "T4\xb1\x8d\xa9\x98\x05\\\x8c\xbe\x1d\x07&[\x99\x18\xa4~Lc1\xbeW\xb3"
     * );
     * ```
     *
     * @throws Exception
     */
    public function encrypt(string $input, ?string $key = null): string
    {
        $encryptKey = $this->key;
        if (true !== empty($key)) {
            $encryptKey = $key;
        }

        if (true === empty($encryptKey)) {
            throw new EmptyEncryptionKey();
        }

        $cipher   = $this->cipher;
        $ivLength = $this->ivLength;

        $this->checkCipherHashIsAvailable($cipher, "cipher");

        $mode      = $this->getMode();
        $blockSize = $this->getBlockSize($mode);

        try {
            $iv = $this->phpOpensslRandomPseudoBytes($ivLength);
        } catch (Throwable) {
            throw new RandomBytesGenerationFailed();
        }

        $padded = $this->encryptGetPadded($mode, $input, $blockSize);

        /**
         * If the mode is "gcm" or "ccm" and auth data has been passed call it
         * with that data
         */
        $encrypted = $this->encryptGcmCcm($mode, $padded, $encryptKey, $iv);

        if (true === $this->useSigning) {
            $digest = $this->phpHashHmac(
                $this->getHashAlgorithm(),
                $padded,
                $encryptKey,
                true
            );

            return $iv . $digest . $encrypted;
        }

        return $iv . $encrypted;
    }

    /**
     * Encrypts a text returning the result as a base64 string.
     *
     * @throws Exception
     */
    public function encryptBase64(
        string $input,
        ?string $key = null,
        bool $safe = false
    ): string {
        if ($safe) {
            return rtrim(
                strtr(
                    base64_encode(
                        $this->encrypt($input, $key)
                    ),
                    "+/",
                    "-_"
                ),
                "="
            );
        }

        return base64_encode($this->encrypt($input, $key));
    }

    /**
     * Returns the auth data
     */
    public function getAuthData(): string
    {
        return $this->authData;
    }

    /**
     * Returns the auth tag
     */
    public function getAuthTag(): string
    {
        return $this->authTag;
    }

    /**
     * Returns the auth tag length
     */
    public function getAuthTagLength(): int
    {
        return $this->authTagLength;
    }

    /**
     * Returns a list of available ciphers.
     *
     * @phpstan-return encryption_cipher_list
     */
    public function getAvailableCiphers(): array
    {
        return $this->availableCiphers;
    }

    /**
     * Return a list of registered hashing algorithms suitable for hash_hmac.
     *
     * @phpstan-return encryption_hash_algorithms
     */
    public function getAvailableHashAlgorithms(): array
    {
        if (true === $this->phpFunctionExists("hash_hmac_algos")) {
            return hash_hmac_algos();
        }

        return hash_algos();
    }

    /**
     * Returns the current cipher
     */
    public function getCipher(): string
    {
        return $this->cipher;
    }

    /**
     * Get the name of hashing algorithm.
     */
    public function getHashAlgorithm(): string
    {
        return $this->hashAlgorithm;
    }

    /**
     * Returns the encryption key
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * Returns if the input length for decryption is valid or not
     * (number of bytes required by the cipher).
     */
    public function isValidDecryptLength(string $input): bool
    {
        $length = $this->phpOpensslCipherIvLength($this->cipher);

        if ($length === false) {
            return false;
        }

        return $length <= strlen($input);
    }

    public function setAuthData(string $data): CryptInterface
    {
        $this->authData = $data;

        return $this;
    }

    public function setAuthTag(string $tag): CryptInterface
    {
        $this->authTag = $tag;

        return $this;
    }

    /**
     * @throws InvalidAuthTagLength
     */
    public function setAuthTagLength(int $length): CryptInterface
    {
        if ($length < 4 || $length > 16) {
            throw new InvalidAuthTagLength();
        }

        $this->authTagLength = $length;

        return $this;
    }

    /**
     * Sets the cipher algorithm for data encryption and decryption.
     *
     * @throws Exception
     */
    public function setCipher(string $cipher): CryptInterface
    {
        $this->checkCipherHashIsAvailable($cipher, "cipher");

        $this->ivLength = $this->getIvLength($cipher);
        $this->cipher   = $cipher;

        return $this;
    }

    /**
     * Set the name of hashing algorithm.
     *
     * @throws Exception
     */
    public function setHashAlgorithm(string $hashAlgorithm): static
    {
        $this->checkCipherHashIsAvailable($hashAlgorithm, "hash");

        $this->hashAlgorithm = $hashAlgorithm;

        return $this;
    }

    /**
     * Sets the encryption key.
     *
     * The `$key` should have been previously generated in a cryptographically
     * safe way.
     *
     * Bad key:
     * "le password"
     *
     * Better (but still unsafe) ->
     * "#1dj8$=dp?.ak//j1V$~%*0X"
     *
     * Good key:
     * "T4\xb1\x8d\xa9\x98\x05\\\x8c\xbe\x1d\x07&[\x99\x18\xa4~Lc1\xbeW\xb3"
     */
    public function setKey(string $key): CryptInterface
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Changes the padding scheme used.
     */
    public function setPadding(int $scheme): CryptInterface
    {
        $this->padding = $scheme;

        return $this;
    }

    /**
     * Sets if the calculating message digest must used.
     */
    public function useSigning(bool $useSigning): CryptInterface
    {
        $this->useSigning = $useSigning;

        return $this;
    }

    /**
     * Checks if a cipher or a hash algorithm is available
     *
     * @throws Exception
     */
    protected function checkCipherHashIsAvailable(string $cipher, string $type): void
    {
        if ("hash" === $type) {
            $method = "getAvailableHashAlgorithms";
        } else {
            $method = "getAvailableCiphers";
        }

        $available = $this->{$method}();
        $lower     = mb_strtolower($cipher);
        if (true !== in_array($lower, $available)) {
            throw new UnsupportedAlgorithm($type, $cipher);
        }
    }

    /**
     * Pads texts before encryption. See
     * [cryptopad](https://www.di-mgt.com.au/cryptopad.html)
     *
     * @throws Exception
     */
    protected function cryptPadText(
        string $input,
        string $mode,
        int $blockSize,
        int $paddingType
    ): string {
        $padding     = "";
        $paddingSize = 0;

        if (true === $this->checkIsMode(["cbc"], $mode)) {
            $paddingSize = $blockSize - (strlen($input) % $blockSize);

            if ($paddingSize >= 256 || $paddingSize < 0) {
                throw new InvalidPaddingSize();
            }

            $service = $this->padFactory->padNumberToService($paddingType);
            $padding = $this->padFactory->newInstance($service)
                    ->pad($paddingSize);
        }

        if (0 === $paddingSize) {
            return $input;
        }

        return $input . substr($padding, 0, $paddingSize);
    }

    /**
     * Removes a padding from a text.
     *
     * If the function detects that the text was not padded, it will return it
     * unmodified.
     *
     * @throws Exception
     */
    protected function cryptUnpadText(
        string $input,
        string $mode,
        int $blockSize,
        int $paddingType
    ): string {
        $length      = strlen($input);
        $paddingSize = 0;

        if (
            $length > 0 &&
            ($length % $blockSize === 0) &&
            true === $this->checkIsMode(["cbc"], $mode)
        ) {
            $service     = $this->padFactory->padNumberToService($paddingType);
            $paddingSize = $this->padFactory->newInstance($service)
                    ->unpad($input, $blockSize);

            if ($paddingSize > 0) {
                if ($paddingSize <= $blockSize) {
                    if ($paddingSize < $length) {
                        return substr($input, 0, $length - $paddingSize);
                    }

                    return "";
                }

                $paddingSize = 0;
            }
        }

        if (0 === $paddingSize) {
            return $input;
        }

        return "";
    }

    /**
     * @throws Exception
     */
    protected function decryptGcmCcmAuth(
        string $mode,
        string $cipherText,
        string $decryptKey,
        string $iv
    ): string {
        $cipher = $this->cipher;

        if (true === $this->checkIsMode(["ccm", "gcm"], $mode)) {
            $authData      = $this->authData;
            $authTagLength = $this->authTagLength;
            $cipherLength  = strlen($cipherText);

            /**
             * OpenSSL also accepts a tag that is too short
             */
            if ($cipherLength < $authTagLength) {
                throw new DecryptionFailed();
            }

            $authTag       = substr($cipherText, $cipherLength - $authTagLength);
            $encrypted     = substr($cipherText, 0, $cipherLength - $authTagLength);

            $decrypted = openssl_decrypt(
                $encrypted,
                $cipher,
                $decryptKey,
                OPENSSL_RAW_DATA,
                $iv,
                $authTag,
                $authData
            );
        } else {
            $decrypted = openssl_decrypt(
                $cipherText,
                $cipher,
                $decryptKey,
                OPENSSL_RAW_DATA,
                $iv
            );
        }

        if (false === $decrypted) {
            throw new DecryptionFailed();
        }

        return $decrypted;
    }

    protected function decryptGetUnpadded(
        string $mode,
        int $blockSize,
        string $decrypted
    ): string {
        $localDecrypted = $decrypted;
        if (true === $this->checkIsMode(["cbc"], $mode)) {
            $padding        = $this->padding;
            $localDecrypted = $this->cryptUnpadText(
                $decrypted,
                $mode,
                $blockSize,
                $padding
            );
        }

        return $localDecrypted;
    }

    /**
     * @throws Exception
     */
    protected function encryptGcmCcm(
        string $mode,
        string $padded,
        string $encryptKey,
        string $iv
    ): string {
        $cipher  = $this->cipher;
        $authTag = "";

        /**
         * If the mode is "gcm" or "ccm" and auth data has been passed call it
         * with that data
         */
        if (true === $this->checkIsMode(["ccm", "gcm"], $mode)) {
            $authData = $this->authData;

            if (true === empty($authData)) {
                throw new MissingAuthData();
            }

            $authTag       = $this->authTag;
            $authTagLength = $this->authTagLength;

            $encrypted = openssl_encrypt(
                $padded,
                $cipher,
                $encryptKey,
                OPENSSL_RAW_DATA,
                $iv,
                $authTag,
                $authData,
                $authTagLength
            );

            /** @phpstan-var non-empty-string $authTag */
            $this->authTag = $authTag;
        } else {
            $encrypted = openssl_encrypt(
                $padded,
                $cipher,
                $encryptKey,
                OPENSSL_RAW_DATA,
                $iv
            );
        }

        if (false === $encrypted) {
            throw new EncryptionFailed();
        }

        /**
         * Store the tag with encrypted data and return it. In the non AEAD
         * mode this is an empty string
         */
        return $encrypted . $authTag;
    }

    /**
     * @throws Exception
     */
    protected function encryptGetPadded(
        string $mode,
        string $input,
        int $blockSize
    ): string {
        if (
            0 !== $this->padding &&
            true === $this->checkIsMode(["cbc"], $mode)
        ) {
            return $this->cryptPadText($input, $mode, $blockSize, $this->padding);
        }

        return $input;
    }

    /**
     * Initialize available cipher algorithms.
     *
     * @throws Exception
     */
    protected function initializeAvailableCiphers(): static
    {
        if (true !== $this->phpFunctionExists("openssl_get_cipher_methods")) {
            throw new MissingOpensslExtension();
        }

        $available = openssl_get_cipher_methods(true);
        $allowed   = [];

        foreach ($available as $cipher) {
            if (
                true !== str_starts_with($cipher, "des") &&
                true !== str_starts_with($cipher, "rc2") &&
                true !== str_starts_with($cipher, "rc4") &&
                true !== str_ends_with($cipher, "ecb")
            ) {
                $allowed[$cipher] = $cipher;
            }
        }

        $this->availableCiphers = $allowed;

        return $this;
    }

    /**
     * Checks if a mode (string) is in the values to compare (modes array)
     *
     * @phpstan-param encryption_cipher_list $modes
     */
    private function checkIsMode(array $modes, string $mode): bool
    {
        return in_array($mode, $modes);
    }

    /**
     * Returns the block size
     *
     * @throws Exception
     */
    private function getBlockSize(string $mode): int
    {
        if ($this->ivLength > 0) {
            return $this->ivLength;
        }

        return $this->getIvLength(
            str_ireplace("-" . $mode, "", $this->cipher)
        );
    }

    /**
     * Initialize available cipher algorithms.
     *
     * @throws Exception
     */
    private function getIvLength(string $cipher): int
    {
        $length = openssl_cipher_iv_length($cipher);
        if (false === $length) {
            throw new IvLengthCalculationFailed();
        }

        return $length;
    }

    /**
     * Returns the mode (last few characters of the cipher)
     */
    private function getMode(): string
    {
        $position = intval(strrpos($this->cipher, "-"));

        return mb_strtolower(
            substr($this->cipher, $position - strlen($this->cipher) + 1)
        );
    }
}
