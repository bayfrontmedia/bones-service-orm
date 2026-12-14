<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\BonesService\Orm\Traits;

use Bayfront\Bones\Application\Utilities\App;
use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\Encryptor\DecryptException;
use Bayfront\Encryptor\EncryptException;
use Bayfront\Encryptor\Encryptor;
use Bayfront\Encryptor\InvalidCipherException;
use Bayfront\Sanitize\Sanitize;
use Bayfront\StringHelpers\Str;
use Stringable;

/**
 * Cast fields to another type.
 */
trait Castable
{

    /**
     * Cast scalar, null and Stringable values to string.
     * Other values are cast to an empty string.
     *
     * @param mixed $value
     * @return string
     */
    private function castableToString(mixed $value): string
    {

        if (is_scalar($value) || $value === null || $value instanceof Stringable) {
            return (string)$value;
        }

        return '';

    }

    /**
     * Cast array to JSON-encoded string.
     *
     * @param mixed $value
     * @return string
     */
    protected function jsonEncode(mixed $value): string
    {
        if (is_array($value)) {
            return (string)json_encode($value);
        }

        return $this->castableToString($value);
    }

    /**
     * Cast JSON-encoded string to array.
     *
     * @param mixed $value
     * @return array<mixed>
     */
    protected function jsonDecode(mixed $value): array
    {
        if (is_string($value)) {

            $decoded = json_decode($value, true);

            if (is_array($decoded)) { // Valid JSON array or object
                ksort($decoded);
                return $decoded;
            }

        }

        return (array)$value;
    }

    /**
     * Escape strings and arrays using UTF-8 character encoding.
     *
     * @param mixed $value
     * @return string
     */
    protected function escapeString(mixed $value): string
    {
        if (is_string($value)) {
            $escaped = Sanitize::escape($value);
            return is_string($escaped) ? $escaped : $value;
        }

        return $this->castableToString($value);
    }

    /**
     * Cast to boolean.
     *
     * @param mixed $value
     * @return bool
     */
    protected function boolean(mixed $value): bool
    {
        return Sanitize::cast($value, Sanitize::CAST_BOOL) === true;
    }

    /**
     * Cast to integer.
     *
     * @param mixed $value
     * @return int
     */
    protected function integer(mixed $value): int
    {
        $int = Sanitize::cast($value, Sanitize::CAST_INT);
        return is_int($int) ? $int : 0;
    }

    /**
     * Cast empty string to NULL.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function nullify(mixed $value): mixed
    {
        if (is_string($value) && $value == '') {
            return null;
        }

        return $value;
    }

    /**
     * Cast to lowercase + kebab case (URL-friendly slug).
     *
     * @param mixed $value
     * @return string
     */
    protected function slug(mixed $value): string
    {
        if (is_string($value)) {
            return Str::kebabCase($value, true);
        }

        return $this->castableToString($value);
    }

    /**
     * Convert 16 byte binary string to UUID.
     *
     * @param string $binary
     * @return string
     */
    protected function binToUuid(string $binary): string
    {
        return Str::binToUuid($binary);
    }

    /**
     * Convert UUID to 16 byte binary string.
     *
     * @param string $uuid
     * @return string
     */
    protected function uuidToBin(string $uuid): string
    {
        return Str::uuidToBin($uuid);
    }

    /**
     * Cast non-null and non-empty values to censored string.
     *
     * @param mixed $value
     * @return string|null
     */
    protected function censor(mixed $value): ?string
    {
        if ($value !== null && $value !== '') {
            return '********';
        }

        return $value;
    }

    /**
     * Cast integer timestamp to date string.
     *
     * @param mixed $value
     * @return string (Date in Y-m-d format)
     */
    protected function date(mixed $value): string
    {
        if (is_int($value)) {
            return date('Y-m-d', $value);
        }

        return $this->castableToString($value);
    }

    /**
     * Cast integer timestamp to datetime string.
     *
     * @param mixed $value
     * @return string (Date in Y-m-d H:i:s format)
     */
    protected function datetime(mixed $value): string
    {
        if (is_int($value)) {
            return date('Y-m-d H:i:s', $value);
        }

        return $this->castableToString($value);
    }

    /**
     * Cast date/time string to timestamp.
     *
     * @param mixed $value
     * @return int
     */
    protected function timestamp(mixed $value): int
    {
        if (is_string($value)) {
            $timestamp = strtotime($value);
            if ($timestamp) {
                return $timestamp;
            }
        }

        if (is_scalar($value) || $value === null) {
            return (int)$value;
        }

        return 0;
    }

    /**
     * Cast to encrypted string using the Bones app key.
     *
     * @param mixed $value
     * @return string
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    protected function encrypt(mixed $value): string
    {
        try {
            $encryptor = new Encryptor($this->castableToString(App::getConfig('app.key', '')));
            return $encryptor->encrypt($value);
        } catch (EncryptException) {
            throw new InvalidFieldException('Unable to encrypt field');
        } catch (InvalidCipherException) {
            throw new UnexpectedException('Unable to encrypt field: Invalid cipher');
        }
    }

    /**
     * Cast to decrypted value using the Bones app key.
     *
     * @param mixed $value
     * @return mixed
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    protected function decrypt(mixed $value): mixed
    {
        try {
            $encryptor = new Encryptor($this->castableToString(App::getConfig('app.key', '')));
            return $encryptor->decrypt($this->castableToString($value));
        } catch (DecryptException) {
            throw new InvalidFieldException('Unable to decrypt field');
        } catch (InvalidCipherException) {
            throw new UnexpectedException('Unable to decrypt field: Invalid cipher');
        }

    }

}