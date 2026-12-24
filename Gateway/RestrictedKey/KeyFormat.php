<?php

namespace Pstk\Paystack\Gateway\RestrictedKey;

class KeyFormat
{
    // Refuses a body of one repeated character, and masks containing a run of * or .
    private const WEBHOOK_SECRET_PATTERN = '/\Awhsec_(?!(.)\1*\z)(?!.*(?:\*{3}|\.{3}))[\x21-\x7e]{16,}\z/';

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
