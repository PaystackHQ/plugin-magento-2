<?php

namespace Pstk\Paystack\Gateway\RestrictedKey;

class KeyFormat
{
    // Only here are masks refused: Paystack checks a new key on save; nothing checks a secret until a webhook fails.
    private const WEBHOOK_SECRET_PATTERN = '/\Awhsec_(?!(.)\1*\z)(?!.*(?:\*{3}|\.{3}))[\x21-\x7e]{16,}\z/';

    // Shape only, as a genuine key may contain *** or ...; no key contains quotes, backslash, < or >.
    private const RESTRICTED_KEY_PATTERN =
        '/\Ark_(?:test|live)_(?!.*["\'<>\\\\])[\x21-\x7e]{16,256}\z/';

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
