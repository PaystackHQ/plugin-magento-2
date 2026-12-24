<?php

namespace Pstk\Paystack\Gateway\RestrictedKey;

class KeyFormat
{
    // Only here are masks refused: Paystack checks a new key on save; nothing checks a secret until a webhook fails.
    private const WEBHOOK_SECRET_PATTERN = '/\Awhsec_(?!(.)\1*\z)(?!.*(?:\*{3}|\.{3}))[\x21-\x7e]{16,}\z/';

    // Shape only, as a genuine key may contain *** or ...; no key contains quotes, backslash, < or >.
    private const RESTRICTED_KEY_PATTERN =
        '/\Ark_(?:test|live)_(?!.*["\'<>\\\\])[\x21-\x7e]{16,256}\z/';

    private const PUBLIC_KEY_PATTERN = '/\Apk_(?:test|live)_[A-Za-z0-9]+\z/';

    // A full prefix counts anywhere, as a secret may be glued onto a public key; "task_" must not count.
    private const CONTAINED_SECRET_PATTERN = '/whsec_|(?:sk|rk)_(?:test|live)_|(?<![A-Za-z0-9])(?:sk|rk)_/';

    /**
     * @param string $value
     * @return bool
     */
    public static function isRestrictedKey(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return preg_match(self::RESTRICTED_KEY_PATTERN, $value) === 1;
    }

    /**
     * Whether the value is meant as a restricted key, well formed or not.
     *
     * @param string $value
     * @return bool
     */
    public static function hasRestrictedPrefix(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return strpos($value, 'rk_') === 0;
    }

    /**
     * @param string $value
     * @return string|null 'test' or 'live', from the key prefix
     */
    public static function mode(
        #[\SensitiveParameter]
        string $value
    ): ?string {
        return preg_match('/\A(?:sk|rk|pk)_(test|live)_/', $value, $match) === 1 ? $match[1] : null;
    }

    /**
     * @param string $value
     * @return bool
     */
    public static function isPublicKey(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return strpos($value, 'pk_') === 0;
    }

    /**
     * The whole value is one public key, so it is safe to hand to a browser.
     *
     * @param string $value
     * @return bool
     */
    public static function isPublicKeyShape(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return preg_match(self::PUBLIC_KEY_PATTERN, $value) === 1;
    }

    /**
     * Whether the value holds a secret key or signing secret.
     *
     * @param string $value
     * @return bool
     */
    public static function containsSecret(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return preg_match(self::CONTAINED_SECRET_PATTERN, $value) === 1;
    }

    /**
     * @param string $value
     * @return bool
     */
    public static function isWebhookSecret(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return preg_match(self::WEBHOOK_SECRET_PATTERN, $value) === 1;
    }

    /**
     * @param string $value
     * @return bool
     */
    public static function isSecretKey(
        #[\SensitiveParameter]
        string $value
    ): bool {
        return strpos($value, 'sk_') === 0;
    }
}
